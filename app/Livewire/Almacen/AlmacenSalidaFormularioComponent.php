<?php

namespace App\Livewire\Almacen;

use App\Models\Almacen;
use App\Models\AlmacenProductoSalida;
use App\Models\Campo;
use App\Models\InsKardex;
use App\Models\InsUso;
use App\Models\Maquinaria;
use App\Models\Producto;
use App\Services\Almacen\StockService;
use App\Services\Almacen\AlmacenPrincipalServicio;
use App\Services\Almacen\AlmacenServicio;
use DB;
use Exception;
use Jantinnerezo\LivewireAlert\LivewireAlert;
use Livewire\Component;

class AlmacenSalidaFormularioComponent extends Component
{
    use LivewireAlert, \App\Traits\HandlesAlerts, \App\Livewire\Traits\ConPreguntaRegenerarKardex;

    public bool $mostrar = false;
    public string $tipo = 'productos';
    public $mes;
    public $anio;

    /** IDs recibidos al abrir. Vacío = modo creación. */
    public array $ids = [];

    public array $registros = [];
    public array $listaProductos = [];
    public array $listaMaquinarias = [];
    public array $listaCampos = [];

    /** producto_id => [{id, label}, ...] — opciones de USO permitidas por producto */
    public array $listaUsos = [];

    public array $stocksProductos = [];

    // Filas en espera de confirmar que las salidas que cambian de máquina llevan sus distribuciones a la máquina nueva
    public array $filasPorConfirmar = [];

    protected $listeners = [
        'abrirFormularioSalida' => 'abrir',
    ];
    public function mount()
    {

    }
    public function abrir(string $tipo, $mes, $anio, array $ids = []): void
    {
        $this->tipo = $tipo;
        $this->mes = $mes;
        $this->anio = $anio;
        $this->ids = $ids;
        $this->stocksProductos = [];

        $this->cargarListas();
        $this->cargarRegistros();

        $this->mostrar = true;
        $this->dispatch(
            'formularioSalidaAbierto',
            data: $this->registros,
            esEdicion: !empty($ids),
            listaProductos: $this->listaProductos,
            listaMaquinarias: $this->listaMaquinarias,
            listaCampos: $this->listaCampos,
            listaUsos: $this->listaUsos,
            tipo: $this->tipo
        );
    }

    public function cerrar(): void
    {
        $this->mostrar = false;
        $this->ids = [];
        $this->registros = [];
    }

    private function cargarRegistros(): void
    {
        if (empty($this->ids)) {
            // Modo creación: el grid arranca vacío, minSpareRows se encarga en el frontend.
            $this->registros = [];
            return;
        }

        $this->registros = AlmacenProductoSalida::with(['producto.categoria', 'distribuciones'])
            ->whereIn('id', $this->ids)
            // En el orden del día (indice): al guardar, el grupo vuelve a su lugar con este orden
            ->orderBy('fecha_reporte')
            ->orderByRaw('indice IS NULL, indice')
            ->orderBy('id')
            ->get()
            ->map(function ($salida) {
                $distribuciones = $salida->distribuciones ?? [];
                return array_merge($salida->toArray(), [
                    'campo_nombre' => $this->tipo === 'combustible' ? $salida->maquina_nombre : $salida->campo_nombre,
                    'unidad_medida' => $salida->producto?->codigo_unidad_medida,
                    'categoria' => $salida->producto?->categoria?->descripcion,
                    'distribuciones_count' => count($distribuciones),
                ]);
            })
            ->toArray();
    }

    private function cargarListas(): void
    {
        $this->listaCampos = Campo::get()
            ->map(fn($p) => ['id' => $p->nombre, 'label' => $p->nombre])
            ->toArray();

        // uso_unico: si el producto tiene un solo uso (Productos → Usos), la columna USO se llena sola al elegirlo y se
        // puede cambiar (Flavia, 09/12/2026). Con varios usos se elige a mano.
        $this->listaProductos = Producto::deTipo($this->tipo)->with('usos:id')->get()
            ->map(fn($p) => ['id' => $p->id, 'label' => $p->nombre_comercial,
                'uso_unico' => $p->usos->count() === 1 ? $p->usos->first()->id : null])
            ->toArray();

        if ($this->tipo === 'combustible') {
            $this->listaMaquinarias = Maquinaria::orderBy('nombre')->get()
                ->map(fn($m) => ['id' => $m->id, 'label' => $m->nombre])
                ->toArray();
            $this->listaUsos = [];
            return;
        }


        // Solo el nombre del uso (Flavia, 10/12/2026: con la descripción la celda quedaba muy larga). Los nombres no se
        // repiten, así que identifican al uso; la descripción se ve en Productos → Usos.
        $this->listaUsos = InsUso::orderBy('nombre')->get()
            ->map(fn($u) => ['id' => $u->id, 'label' => $u->nombre])
            ->toArray();
    }
    /*
        public function preguntarStock(int $productoId): void
        {
            if (isset($this->stocksProductos[$productoId]))
                return;

            $kardexBlanco = InsKardex::where('producto_id', $productoId)
                ->where('anio', $this->anio)->where('tipo', 'blanco')
                ->first(['stock_actual']);

            $kardexNegro = InsKardex::where('producto_id', $productoId)
                ->where('anio', $this->anio)->where('tipo', 'negro')
                ->first(['stock_actual']);

            $producto = Producto::find($productoId, ['id', 'nombre_comercial', 'codigo_unidad_medida']);

            $this->stocksProductos[$productoId] = [
                'producto_id' => $productoId,
                'nombre' => $producto?->nombre_comercial ?? "Producto {$productoId}",
                'unidad' => $producto?->codigo_unidad_medida ?? '',
                'blanco' => $kardexBlanco?->stock_actual ?? null,
                'negro' => $kardexNegro?->stock_actual ?? null,
            ];
        }*/
    public function preguntarStock(int $productoId): void
    {
        if (isset($this->stocksProductos[$productoId]))
            return;

        $producto = Producto::find($productoId, ['id', 'nombre_comercial', 'codigo_unidad_medida']);
        $stock = StockService::obtenerStockPorTipo($productoId);

        $this->stocksProductos[$productoId] = [
            'producto_id' => $productoId,
            'nombre' => $producto?->nombre_comercial ?? "Producto {$productoId}",
            'unidad' => $producto?->unidad_medida ?? '',
            'blanco' => $stock['blanco'], // ya no es null-si-no-existe: 0 real es una respuesta válida
            'negro' => $stock['negro'],
        ];
    }

    public function limpiarStocksHuerfanos(array $productoIdsActivos): void
    {
        $this->stocksProductos = collect($this->stocksProductos)
            ->filter(fn($s) => in_array($s['producto_id'], $productoIdsActivos))
            ->toArray();
    }

    /**
     * Guarda todo el grid completo (crear + editar + eliminar-por-vaciado, tal
     * como ya lo resuelve guardarSalidaMasiva leyendo el campo 'id' de cada fila).
     */
    #[\Livewire\Attributes\On('confirmarCambioMaquina')]
    public function confirmarCambioMaquina(): void
    {
        if ($this->filasPorConfirmar) {
            $this->guardarSalida($this->filasPorConfirmar, true);
        }
    }

    public function guardarSalida(array $data, bool $cambioMaquinaConfirmado = false): void
    {
        try {
            $almacen = AlmacenPrincipalServicio::obtenerAlmacenPrincipal();
            
            $resultados = app(AlmacenServicio::class)->guardarSalidaMasiva($data, $this->tipo, $almacen->id, $cambioMaquinaConfirmado);
            $this->filasPorConfirmar = [];

            $partes = [];
            if ($resultados['creados'] > 0)
                $partes[] = "{$resultados['creados']} creados";
            if ($resultados['actualizados'] > 0)
                $partes[] = "{$resultados['actualizados']} actualizados";
            if ($resultados['eliminados'] > 0)
                $partes[] = "{$resultados['eliminados']} eliminados";

            $this->alert('success', count($partes) ? implode(', ', $partes) : 'Sin cambios');

            // Distribuciones de combustible que quedaron sin salida: nunca se pierden, se deciden en su pantalla
            if (!empty($resultados['distribuciones_pendientes'])) {
                $this->alert('warning', "Hay {$resultados['distribuciones_pendientes']} distribución(es) de combustible sin salida: revísalas en Distribución de combustible.", ['timer' => 8000]);
            }

            // Toma la fecha de la primera fila con datos para saber a qué mes/año
            // saltar en la Lista — puede diferir del mes que se estaba viendo
            // (ej. edito en agosto un registro de enero).
            $primeraFecha = \App\Support\DateHelper::normalizarFecha(collect($data)->pluck('fecha_reporte')->filter()->first());
            [$mesDestino, $anioDestino] = $primeraFecha
                ? [(int) date('n', strtotime($primeraFecha)), (int) date('Y', strtotime($primeraFecha))]
                : [$this->mes, $this->anio];

            $this->dispatch('salidaGuardada', mes: $mesDestino, anio: $anioDestino);
            $this->cerrar();
            // Salidas editadas o eliminadas: su kardex cambió (las nuevas quedan en Tareas pendientes, como siempre)
            if ($resultados['actualizados'] > 0 || $resultados['eliminados'] > 0) {
                $this->preguntarRegenerarKardex(collect($data)->filter(fn($f) => !empty($f['id']) && !empty($f['producto_id']))
                    ->map(function ($f) {
                        $fecha = \App\Support\DateHelper::normalizarFecha($f['fecha_reporte'] ?? null);
                        return ['producto_id' => $f['producto_id'], 'anio' => $fecha ? (int) substr($fecha, 0, 4) : $this->anio, 'tipo' => $f['tipo_kardex'] ?? null];
                    })->values()->all());
            }
        } catch (\App\Exceptions\SalidaCambiaMaquinaConDistribuciones $e) {
            $this->filasPorConfirmar = $data;
            $items = collect($e->cambios)->map(fn($c) => '<li>' . e($c['fecha']) . ': <b>' . e($c['de']) . '</b> → <b>' . e($c['a']) . '</b> · '
                . $c['distribuciones'] . ' distribución(es)</li>')->implode('');
            $this->confirm('¿Cambiar la máquina?', [
                'html' => '<div class="text-left text-sm"><p class="text-graphite">Estas salidas ya tienen distribuciones. Si confirmas, '
                    . 'las distribuciones también pasan a la máquina nueva; si no, no se guarda nada.</p>'
                    . '<ul class="mt-2 max-h-48 list-disc space-y-0.5 overflow-y-auto pl-5 text-ink">' . $items . '</ul></div>',
                'icon' => 'question',
                'showCancelButton' => true,
                'confirmButtonText' => 'Sí, cambiar la máquina',
                'cancelButtonText' => 'Cancelar',
                'onConfirmed' => 'confirmarCambioMaquina',
                'timer' => null,
            ]);
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    public function render()
    {
        return view('livewire.almacen.almacen-salida-formulario-component');
    }
}