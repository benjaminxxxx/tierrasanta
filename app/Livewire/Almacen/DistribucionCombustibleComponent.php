<?php

namespace App\Livewire\Almacen;

use App\Models\AlmacenProductoSalida;
use App\Models\DistribucionCombustible;
use App\Models\Maquinaria;
use App\Services\Almacen\DistribucionCombustibleServicio;
use App\Services\Almacen\Distribucion\AlmacenDistribucionPendienteConsulta;
use App\Services\Almacen\Distribucion\AlmacenDistribucionVinculoProceso;
use App\Services\Almacen\Distribucion\AlmacenDistribucionVinculoReglas;
use App\Constants\Permisos;
use Illuminate\Support\Facades\Gate;
use App\Traits\ListasComunes\HstListas;
use App\Traits\Selectores\ConSelectorMes;
use Jantinnerezo\LivewireAlert\LivewireAlert;
use Livewire\Component;

class DistribucionCombustibleComponent extends Component
{
    use HstListas, ConSelectorMes, LivewireAlert, \App\Traits\HandlesAlerts;
    public array  $filas             = [];   // aplanado: salidas + distribuciones

    // Modal
    public bool   $modalDistribucion     = false;
    public ?int   $salidaActivaId        = null;
    public array  $distribucionesActivas = [];
    public array  $filasModificadasModal      = [];

    // Filtros
    public ?string $filtroMaquinariaId = null;
    public ?string $filtroCampo        = null;
    public $respetarSalida = false;

    // Distribuciones sin salida (su salida se eliminó o reemplazó): nunca se esconden, se enlazan o se eliminan con motivo
    public array $pendientes = [];
    public array $pendientesPorMes = [];
    public array $salidaElegida = [];   // id distribución => id salida
    public string $motivoPendientes = '';
    protected $listeners = ['confirmarEliminarDistribucion','distribucionGuardada'=>'generarDistribucion'];

    public function mount(): void
    {
        $this->inicializarMesAnio();
        $this->generarDistribucion();
    }

    // Solo devuelve opciones al <x-searchable-select>: sin re-render (re-renderizar el modal le quitaba el foco al buscador)
    #[\Livewire\Attributes\Renderless]
    public function getMaquinarias($search)
    {
        $query = Maquinaria::orderBy('nombre');
        if ($search) {
            $query->where('nombre', 'like', "%{$search}%");
        }
        return $query->limit(10)->get(['id', 'nombre'])
            ->map(fn($c) => ['id' => $c->id, 'name' => $c->nombre])
            ->toArray();
    }

    protected function despuesMesAnioModificado($anio, $mes): void
    {
        $this->generarDistribucion();
    }

    public function updatedFiltroMaquinariaId(): void { $this->generarDistribucion(); }
    public function updatedFiltroCampo(): void        { $this->generarDistribucion(); }
    public function eliminarDistribucion(int $id): void
    {
        $this->confirm('¿Confirma que desea eliminar esta distribución?', [
            'onConfirmed' => 'confirmarEliminarDistribucion',
            'data' => ['id' => $id],
        ]);
    }
    public function confirmarEliminarDistribucion($data): void
    {
        try {
            $id = $data['id'] ?? null;
            DistribucionCombustible::findOrFail($id)->delete();
            $this->alert('success', 'Distribución eliminada');
            $this->generarDistribucion();
        } catch (\Throwable $e) {
            $this->errorAlert($e, 'Error al eliminar');
        }
    }

    // ─── LISTA PRINCIPAL (salidas + distribuciones aplanadas) ───────────────

    public function generarDistribucion(): void
    {
        $query = AlmacenProductoSalida::with(['distribuciones.maquinaria', 'maquinaria', 'producto'])
            ->whereMonth('fecha_reporte', $this->mes)
            ->whereYear('fecha_reporte', $this->anio)
            ->whereHas('producto', fn($q) => $q->where('categoria_codigo', 'combustible'))
            ->where(fn($q) => $q->whereNull('campo_nombre')->orWhere('campo_nombre', ''));

        if ($this->filtroMaquinariaId) {
            $query->where('maquinaria_id', $this->filtroMaquinariaId);
        }

        $salidas = $query->orderBy('fecha_reporte')->get();

        $todasDistribuciones = DistribucionCombustible::whereIn(
            'almacen_producto_salida_id',
            $salidas->pluck('id')
        )->get()->groupBy('almacen_producto_salida_id');

        $filas = [];

        foreach ($salidas as $salida) {
            $distribuciones   = $todasDistribuciones[$salida->id] ?? collect();
            $totalHorasSalida = $distribuciones->sum(fn($d) => $d->horas);

            // ── Fila cabecera (salida) ──
            $filas[] = [
                'es_salida'         => true,
                'salida_id'         => $salida->id,
                'fecha'             => $salida->fecha_reporte,
                'maquinaria_id'     => $salida->maquinaria_id,
                'maquinaria_nombre' => $salida->maquinaria?->nombre ?? '—',
                'ingreso_salida'    => $salida->cantidad,
                'precio'            => $salida->costo_por_kg,
                'costo'             => $salida->total_costo,
                'n_distribuciones'  => $distribuciones->count(),
                'horas_total'       => $totalHorasSalida,
                // columnas de distribución vacías en cabecera
                'id'                => null,
                'hora_inicio'       => null,
                'hora_fin'          => null,
                'n_horas'           => null,
                'campo_nombre'      => null,
                'cant_combustible'  => null,
                'costo_combustible' => null,
                'labor_diaria'      => null,
                'ratio'             => null,
            ];

            // ── Filas hijas (distribuciones) ──
            foreach ($distribuciones as $dist) {
                if ($this->filtroCampo && $dist->campo !== $this->filtroCampo) continue;

                $ratio           = $totalHorasSalida > 0 ? $dist->horas / $totalHorasSalida : 0;
                $cantCombustible = $salida->cantidad * $ratio;
                $costoMaquinaria = $cantCombustible * ($salida->costo_por_kg ?? 0);
                $valorCosto      = $dist->horas > 0 ? $costoMaquinaria / $dist->horas : 0;

                $filas[] = [
                    'es_salida'         => false,
                    'salida_id'         => $salida->id,
                    'id'                => $dist->id,
                    'fecha'             => $dist->fecha,
                    'hora_inicio'       => $dist->hora_inicio,
                    'hora_fin'          => $dist->hora_salida,
                    'n_horas'           => $dist->horas,
                    'campo_nombre'      => $dist->campo,
                    'cant_combustible'  => $cantCombustible,
                    'costo_combustible' => $costoMaquinaria,
                    'ingreso_salida'    => null,
                    'labor_diaria'      => $dist->actividad,
                    'maquinaria_id'     => $dist->maquinaria_id,
                    'maquinaria_nombre' => $dist->maquinaria?->nombre ?? '—',
                    'precio'            => $salida->costo_por_kg,
                    'ratio'             => $ratio,
                    'costo'             => $valorCosto,
                ];
            }
        }

        $this->filas = $filas;
        $this->cargarPendientes();
    }

    // ─── DISTRIBUCIONES SIN SALIDA ─────────────────────────────────────────

    private function cargarPendientes(): void
    {
        $this->pendientesPorMes = AlmacenDistribucionPendienteConsulta::porMes();
        $this->pendientes = AlmacenDistribucionPendienteConsulta::delMes((int) $this->anio, (int) $this->mes);
        $this->salidaElegida = collect($this->pendientes)->mapWithKeys(fn($p) => [$p['id'] => $p['sugerida']])->all();
    }

    public function irAMesPendiente(string $mes): void
    {
        [$anio, $m] = array_map('intval', explode('-', $mes));
        $this->anio = $anio;
        $this->mes = $m;
        $this->refrescarSessionMesAnio();
    }

    public function asignarPendiente(int $id): void
    {
        try {
            Gate::authorize(Permisos::INSUMO_DISTRIBUCION_GESTIONAR);
            $salidaId = (int) ($this->salidaElegida[$id] ?? 0);
            if (!$salidaId) {
                throw new \App\Exceptions\ErrorControlado('Elige la salida a la que pertenece.');
            }
            AlmacenDistribucionVinculoProceso::asignar([$id], $salidaId);
            $this->alert('success', 'Distribución enlazada');
            $this->generarDistribucion();
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    public function enlazarSeguras(): void
    {
        try {
            Gate::authorize(Permisos::INSUMO_DISTRIBUCION_GESTIONAR);
            $n = AlmacenDistribucionVinculoProceso::vincularSeguras((int) $this->anio, (int) $this->mes, 'Enlazada desde Distribución de combustible');
            $this->alert('success', "{$n} distribución(es) enlazada(s)");
            $this->generarDistribucion();
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    public function eliminarPendiente(int $id): void
    {
        $this->eliminarPendientesIds([$id]);
    }

    public function eliminarDuplicados(): void
    {
        $ids = collect($this->pendientes)->where('estado', AlmacenDistribucionVinculoReglas::DUPLICADO)->pluck('id')->all();
        $this->eliminarPendientesIds($ids);
    }

    private function eliminarPendientesIds(array $ids): void
    {
        try {
            Gate::authorize(Permisos::INSUMO_DISTRIBUCION_GESTIONAR);
            // Solo pendientes: las enlazadas se eliminan desde su salida
            $ids = collect($this->pendientes)->whereIn('id', $ids)->pluck('id')->all();
            $n = AlmacenDistribucionVinculoProceso::eliminar($ids, $this->motivoPendientes);
            $this->alert('success', "{$n} distribución(es) eliminada(s)");
            $this->generarDistribucion();
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    
    public function render()
    {
        return view('livewire.almacen.distribucion-combustible-component');
    }
}