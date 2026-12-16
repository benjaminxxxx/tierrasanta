<?php

namespace App\Livewire\Cuadrilla;

use App\Constants\Permisos;
use App\Models\CuadRegistroDiario;
use App\Models\Cuadrillero;
use App\Models\CuadTramoLaboralCuadrillero;
use App\Models\CuadTramoLaboralGrupo;
use App\Services\Cuadrilla\CuadrilleroServicio;
use App\Services\Cuadrilla\RegistroDiarioServicio;
use App\Services\Cuadrilla\TramoLaboralServicio;
use App\Services\Cuadrilla\Handsontable\HSTCuadrillaReporteSemanalHoras;
use App\Support\DateHelper;
use App\Traits\HandlesAlerts;
use Carbon\CarbonPeriod;
use DB;
use Exception;
use Illuminate\Support\Carbon;
use Livewire\Component;
use Jantinnerezo\LivewireAlert\LivewireAlert;

class GestionCuadrillaReporteSemanalTramoComponent extends Component
{
    use LivewireAlert;
    use HandlesAlerts;
    public $tramoLaboral;
    public $totalDias = 0;
    public $handsontableData = [];
    //percios personalizados por cuadrillero
    public $diasSemana = [];
    public $mostrarFormularioCostoHora = false;
    public $cuadrillerosCostosPersonalizados = [];
    #region ordenar grupos

    public $mostrarReordenarGrupoForm = false;
    public $listaGrupos = [];
    #endregion
    public $mostrarReemplazarCuadrilleroForm = false;
    public array $cuadrilleros = [];
    public $cuadrilleroARemplazarSeleccionado;
    public $cuadrilleroPorReemplazar;
    /** Lo que se moverá al reemplazar (registros, horas, producción, riego…) y si el riego va con él. */
    public array $resumenReemplazo = [];
    public bool $moverRiego = true;
    /** Modal "Ver detalle de las horas": días (tabs) con los cuadrilleros elegidos y leyenda de labores. */
    public bool $mostrarDetalleHoras = false;
    public array $detalleHoras = ['dias' => [], 'leyenda' => []];
    protected $listeners = [
        'cuadrillerosAgregadosEnTramo' => 'renovarListaYResumir',
        'costosSemanalesModificados' => 'renovarListaYResumir'
    ];
    public function mount($tramoId)
    {
        $this->tramoLaboral = app(TramoLaboralServicio::class)->encontrarTramoPorId($tramoId);
        $this->totalDias = DateHelper::calcularTotalDias($this->tramoLaboral->fecha_inicio, $this->tramoLaboral->fecha_fin);
        $this->obtenerReporteTramo(false);
    }
    // Solo devuelve opciones al <x-searchable-select>: sin re-render (re-renderizar el modal le quitaba el foco al buscador)
    #[\Livewire\Attributes\Renderless]
    public function getCuadrillero($search)
    {
        $query = Cuadrillero::orderBy('nombres');

        // Si hay búsqueda, filtrar
        if ($search) {
            $query->where('nombres', 'like', "%{$search}%");
        }

        return $query
            ->limit(10)
            ->get(['id', 'nombres'])
            ->map(fn($c) => [
                'id' => $c->id,
                'name' => $c->nombres
            ])
            ->toArray();
    }
    /**
     * Detalle de horas (campo, labor, horario) y bonos de los cuadrilleros y días seleccionados en la tabla.
     * Sin días seleccionados (p. ej. solo la columna de nombres) muestra toda la semana.
     */
    public function verDetalleHoras(array $cuadrilleroIds, array $fechas = []): void
    {
        try {
            if (!$fechas) {
                $fechas = collect(CarbonPeriod::create($this->tramoLaboral->fecha_inicio, $this->tramoLaboral->fecha_fin))
                    ->map(fn($d) => $d->toDateString())->all();
            }
            $this->detalleHoras = app(\App\Services\Cuadrilla\RegistroDiario\CuadrillaRegistroDiarioConsulta::class)
                ->detalleHoras($this->tramoLaboral, $cuadrilleroIds, $fechas);
            $this->mostrarDetalleHoras = true;
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }
    public function reemplazarCuadrillero($cuadrilleroId)
    {
        $this->cuadrilleroARemplazarSeleccionado = null;
        $this->moverRiego = true;
        $this->cuadrilleroPorReemplazar = Cuadrillero::withTrashed()->find($cuadrilleroId);
        $this->resumenReemplazo = app(\App\Services\Cuadrilla\Reemplazo\CuadrillaReemplazoProceso::class)
            ->resumen($this->tramoLaboral, (int) $cuadrilleroId);
        $this->mostrarReemplazarCuadrilleroForm = true;
    }
    public function confirmarReemplazo()
    {
        try {
            app(\App\Services\Cuadrilla\Reemplazo\CuadrillaReemplazoProceso::class)->ejecutar(
                $this->tramoLaboral,
                $this->cuadrilleroPorReemplazar->id,
                (int) $this->cuadrilleroARemplazarSeleccionado,
                $this->moverRiego,
            );
            $this->obtenerReporteTramo();
            $this->mostrarReemplazarCuadrilleroForm = false;
            $this->alert('success', 'Reemplazo de cuadrillero exitoso');
        } catch (\Throwable $th) {
            $this->errorAlert($th);
        }
    }
    /** Al agregar cuadrilleros o cambiar costos del tramo se recarga la tabla. */
    public function renovarListaYResumir()
    {
        $this->obtenerReporteTramo();
    }
    public function abrirPrecioPersonalizado($cuadrilleros)
    {
        try {
            // Buscar al menos un registro con cuadrillero_id siendo null
            $existeRegistroNuevo = collect($cuadrilleros)->some('cuadrillero_id', null);
            if ($existeRegistroNuevo) {
                throw new Exception("Solo seleccione cuadrilleros válidos");
            }

            $inicio = $this->tramoLaboral->fecha_inicio;
            $fin = $this->tramoLaboral->fecha_fin;
            $tramoLaboralId = $this->tramoLaboral->id;

            // 1. Incluir 'codigo_grupo' en la consulta SQL y acotar por 'tramo_laboral_id'
            $registros = CuadRegistroDiario::where('tramo_laboral_id', $tramoLaboralId)
                ->whereBetween('fecha', [$inicio, $fin])
                ->whereNotNull('costo_personalizado_dia')
                ->get(['cuadrillero_id', 'codigo_grupo', 'fecha', 'costo_personalizado_dia']);

            $jornalesGrupo = \App\Models\CuadCostoDiarioGrupo::whereBetween('fecha', [$inicio, $fin])->get()
                ->mapWithKeys(fn($c) => [trim($c->codigo_grupo) . '|' . \Illuminate\Support\Carbon::parse($c->fecha)->toDateString() => (float) $c->jornal])->all();

            $diasSemana = [];

            // Inicializar las fechas de la semana vacías
            $periodo = CarbonPeriod::create($inicio, $fin);
            foreach ($periodo as $date) {
                $diasSemana[] = $date->toDateString();
            }

            $registroCuadrilla = [];

            foreach ($cuadrilleros as $cuadrilla) {

                $cuadrilleroId = $cuadrilla['cuadrillero_id'];
                $codigoGrupo = trim($cuadrilla['codigo_grupo'] ?? '');

                // 2. Usar una clave compuesta (grupo + cuadrillero) para evitar sobreescribir el arreglo
                $indiceCuadrilla = $codigoGrupo . '_' . $cuadrilleroId;

                $registroCuadrilla[$indiceCuadrilla] = [
                    'cuadrillero_id' => $cuadrilleroId,
                    'cuadrillero_nombres' => $cuadrilla['nombres'],
                    'grupo_codigo' => $codigoGrupo,
                    'costos' => []
                ];

                foreach ($periodo as $key => $date) {
                    $fechaStr = $date->toDateString();

                    // 3. Evaluar coincidencia exacta por cuadrillero_id, codigo_grupo y fecha
                    $costoPersonalizado = $registros->first(function ($registro) use ($cuadrilleroId, $codigoGrupo, $fechaStr) {
                        return $registro->cuadrillero_id === $cuadrilleroId
                            && $registro->codigo_grupo === $codigoGrupo
                            && $registro->fecha->toDateString() === $fechaStr;
                    });

                    $registroCuadrilla[$indiceCuadrilla]['costos'][$key] = $costoPersonalizado?->costo_personalizado_dia;
                    // Jornal del grupo ese día: lo que se cobra si la celda queda vacía (se muestra como ayuda)
                    $registroCuadrilla[$indiceCuadrilla]['jornal_grupo'][$key] = $jornalesGrupo[$codigoGrupo . '|' . $fechaStr] ?? null;
                }
            }
            $this->diasSemana = $diasSemana;
            $this->cuadrillerosCostosPersonalizados = $registroCuadrilla;
            $this->mostrarFormularioCostoHora = true;

        } catch (\Throwable $th) {
            $this->errorAlert($th);
        }
    }
    /**
     * Vacía los costos personalizados en el modal (una persona o todas). No guarda: se guarda con "Registrar costo".
     * Vacío = se cobra el jornal del grupo de ese día.
     */
    public function vaciarCostosPersonalizados(?string $clave = null): void
    {
        foreach ($this->cuadrillerosCostosPersonalizados as $k => $fila) {
            if ($clave === null || $k === $clave) {
                $this->cuadrillerosCostosPersonalizados[$k]['costos'] = array_fill_keys(array_keys($fila['costos']), null);
            }
        }
    }

    /** Cambio de jornal que cambia bonos "respeta el jornal": se confirma antes de guardar */
    public bool $mostrarConfirmacionBonos = false;
    public array $bonosAfectados = [];

    public function registrarCostoPersonalizado(RegistroDiarioServicio $servicio)
    {
        try {
            // Si el nuevo costo cambia bonos "respeta el jornal", primero se muestran para confirmar
            [$desde, $hasta] = $this->rangoCostos();
            $afectados = \App\Services\Cuadrilla\Bono\CuadrillaBonoProceso::simular(fn() => $this->guardarCostosPersonalizados($servicio), $desde, $hasta);
            if ($afectados) {
                $this->bonosAfectados = $afectados;
                $this->mostrarConfirmacionBonos = true;
                return;
            }
            $this->guardarCostosPersonalizados($servicio);
            $this->obtenerReporteTramo();
            $this->mostrarFormularioCostoHora = false;
            $this->alert('success', 'Costos actualizados correctamente');
        } catch (\Throwable $th) {
            $this->errorAlert($th);
        }
    }

    /** Confirmado: guarda los costos y actualiza los bonos que dependen del jornal (los pagados no se tocan). */
    public function confirmarCambioJornal(RegistroDiarioServicio $servicio): void
    {
        try {
            [$desde, $hasta] = $this->rangoCostos();
            $n = DB::transaction(function () use ($servicio, $desde, $hasta) {
                $this->guardarCostosPersonalizados($servicio);
                return \App\Services\Cuadrilla\Bono\CuadrillaBonoProceso::aplicar($desde, $hasta);
            });
            $this->cancelarCambioJornal();
            $this->obtenerReporteTramo();
            $this->mostrarFormularioCostoHora = false;
            $this->alert('success', "Costos actualizados. Se actualizaron {$n} bono(s).");
        } catch (\Throwable $th) {
            $this->errorAlert($th);
        }
    }

    public function cancelarCambioJornal(): void
    {
        $this->reset(['mostrarConfirmacionBonos', 'bonosAfectados']);
    }

    private function rangoCostos(): array
    {
        $dias = array_values(array_filter($this->diasSemana));
        return $dias ? [min($dias), max($dias)] : [(string) $this->tramoLaboral->fecha_inicio, (string) $this->tramoLaboral->fecha_fin];
    }

    private function guardarCostosPersonalizados(RegistroDiarioServicio $servicio): void
    {
        $tramoLaboralId = $this->tramoLaboral->id;
        DB::transaction(function () use ($servicio, $tramoLaboralId) {
                foreach ($this->cuadrillerosCostosPersonalizados as $cuadrilla) {

                    $cuadrilleroId = $cuadrilla['cuadrillero_id'];
                    $codigoGrupo = $cuadrilla['grupo_codigo']; // 👈 Extraer el grupo específico

                    foreach ($cuadrilla['costos'] as $index => $costo) {
                        $fecha = $this->diasSemana[$index] ?? null;

                        if (!$fecha) {
                            continue;
                        }

                        $servicio->asignarCostoPersonalizado(
                            $cuadrilleroId,
                            $codigoGrupo, // 👈 Se envía el grupo correcto
                            $fecha,
                            $costo,
                            $tramoLaboralId
                        );
                    }
                }
            });
    }

    public function obtenerReporteTramo($dispatched = true)
    {
        if (!$this->tramoLaboral)
            return;

        $generator = new HSTCuadrillaReporteSemanalHoras($this->tramoLaboral);

        $this->handsontableData = $generator->generate();
        $this->listaGrupos = $generator->getGroupList();

        if ($dispatched) {
            $this->dispatch('recargarTablaTramos', $this->handsontableData);
        }
    }

    public function storeTableDataGuardarHoras($datos)
    {
        try {
            if (!$this->tramoLaboral) {
                throw new Exception("Recargar la página");
            }
            $fechaInicio = $this->tramoLaboral->fecha_inicio;
            $fechaFin = $this->tramoLaboral->fecha_fin;
            $tramoLaboralId = $this->tramoLaboral->id;

            $this->guardarReporteSemanal($fechaInicio, $fechaFin, $datos, $tramoLaboralId);
            CuadrilleroServicio::registrarTotalesEnResumenDiarioPlanilla($fechaInicio, $fechaFin);
            // Días de la semana con riego: se vuelven a verificar solos
            try {
                app(\App\Services\Riego\VerificacionSincronizacionRiegoServicio::class)
                    ->verificarRangoYActualizarTareas(\Illuminate\Support\Carbon::parse($fechaInicio)->toDateString(), \Illuminate\Support\Carbon::parse($fechaFin)->toDateString());
            } catch (\Throwable $e) {
                report($e);
            }

            $this->obtenerReporteTramo();
            $this->alert('success', 'Información actualizada');
        } catch (\Throwable $th) {
            $this->errorAlert($th, null, [
                'position' => 'center',
                'toast' => false,
                'timer' => null,
            ]);
        }
    }
    public static function guardarReporteSemanal($inicio, $fin, $rows, $tramoLaboralId)
    {
        DB::beginTransaction();
        try {

            if (!auth()->user()->can(Permisos::CUADRILLA_SEMANAL_GESTIONAR_HORAS)) {
                throw new Exception("No tiene permisos para editar el reporte semanal");
            }

            $inicioDate = Carbon::parse($inicio)->startOfDay();
            $finDate = Carbon::parse($fin)->endOfDay();

            // Rango de fechas día por día
            $dias = collect();
            for ($d = $inicioDate->copy(); $d->lte($finDate); $d->addDay()) {
                $dias->push($d->copy());
            }

            // 🚀 PRECARGAR MAPPING: Obtener los tramo_cuadrillero_id mapeados por (codigo_grupo + '|' + cuadrillero_id)
            $relacionesCuadrilleros = DB::table('cuad_tramo_cuadrilleros as tc')
                ->join('cuad_tramo_grupos as tg', 'tc.cuad_tramo_laboral_grupo_id', '=', 'tg.id')
                ->where('tg.cuad_tramo_laboral_id', $tramoLaboralId)
                ->select('tc.id as tramo_cuadrillero_id', 'tc.cuadrillero_id', 'tg.codigo_grupo')
                ->get()
                ->keyBy(fn($item) => $item->codigo_grupo . '|' . $item->cuadrillero_id);

            // Mapa auxiliar cuadrillero_id -> nombres, para mensajes de error legibles
            // en el diferencial de bajas (ahí no tenemos la fila completa, solo el id)
            $nombresPorCuadrilleroId = collect($rows)
                ->filter(fn($fila) => !empty($fila['cuadrillero_id']))
                ->keyBy('cuadrillero_id')
                ->map(fn($fila) => $fila['nombres'] ?? "ID {$fila['cuadrillero_id']}");

            // 1) Agrupar filas por grupo
            $grupos = collect($rows)->groupBy(function ($fila) {
                return trim($fila['codigo_grupo'] ?? '');
            })->filter(function ($_, $codigoGrupo) {
                return $codigoGrupo !== '';
            });

            foreach ($grupos as $codigoGrupo => $filasGrupo) {
                // 2) Diferencial de cuadrilleros por grupo (altas/bajas)
                $cuadrilleroIdsNuevos = $filasGrupo->pluck('cuadrillero_id')->filter()->unique();

                $cuadrilleroIdsActuales = CuadRegistroDiario::where('codigo_grupo', $codigoGrupo)
                    ->where('tramo_laboral_id', $tramoLaboralId)
                    ->whereBetween('fecha', [$inicioDate, $finDate])
                    ->pluck('cuadrillero_id')
                    ->unique();

                $cuadrillerosAEliminar = $cuadrilleroIdsActuales->diff($cuadrilleroIdsNuevos);
                if ($cuadrillerosAEliminar->isNotEmpty()) {

                    // 🚨 Verificar que ninguno de los registros a borrar en bloque tenga bono calculado
                    $registroConBono = CuadRegistroDiario::where('codigo_grupo', $codigoGrupo)
                        ->where('tramo_laboral_id', $tramoLaboralId)
                        ->whereBetween('fecha', [$inicioDate, $finDate])
                        ->whereIn('cuadrillero_id', $cuadrillerosAEliminar)
                        ->where('total_bono', '>', 0)
                        ->first();

                    // Tampoco si tiene días ya pagados en un desglose
                    $registroPagado = TramoLaboralServicio::registrosPagados(CuadRegistroDiario::where('codigo_grupo', $codigoGrupo)
                        ->where('tramo_laboral_id', $tramoLaboralId)
                        ->whereBetween('fecha', [$inicioDate, $finDate])
                        ->whereIn('cuadrillero_id', $cuadrillerosAEliminar)->get())->first();
                    if ($registroPagado) {
                        $nombre = $nombresPorCuadrilleroId->get($registroPagado->cuadrillero_id) ?? "Cuadrillero ID {$registroPagado->cuadrillero_id}";
                        throw new Exception("No se puede quitar a {$nombre} del grupo {$codigoGrupo}: su día {$registroPagado->fecha->toDateString()} ya está pagado en un desglose.");
                    }

                    if ($registroConBono) {
                        $nombre = $nombresPorCuadrilleroId->get($registroConBono->cuadrillero_id)
                            ?? "Cuadrillero ID {$registroConBono->cuadrillero_id}";

                        throw new Exception(
                            "No se puede quitar a {$nombre} del grupo {$codigoGrupo}: " .
                            "tiene un bono de {$registroConBono->total_bono} calculado el " .
                            "{$registroConBono->fecha->toDateString()}. " .
                            "Retire o ajuste el bono desde el módulo de bonificaciones antes de eliminarlo del grupo."
                        );
                    }

                    CuadRegistroDiario::where('codigo_grupo', $codigoGrupo)
                        ->where('tramo_laboral_id', $tramoLaboralId)
                        ->whereBetween('fecha', [$inicioDate, $finDate])
                        ->whereIn('cuadrillero_id', $cuadrillerosAEliminar)
                        ->delete();
                }

                // 3) Procesar filas del grupo (insert/update/delete por día)
                foreach ($filasGrupo as $fila) {
                    $cuadrilleroId = $fila['cuadrillero_id'] ?? null;
                    if (!$cuadrilleroId) {
                        continue;
                    }

                    // 🚀 BUSCAR EL ID OBLIGATORIO DE LA RELACIÓN
                    $keyRelacion = $codigoGrupo . '|' . $cuadrilleroId;
                    $tramoCuadrillero = $relacionesCuadrilleros->get($keyRelacion);

                    if (!$tramoCuadrillero) {
                        throw new Exception("El cuadrillero ID {$cuadrilleroId} no pertenece al grupo {$codigoGrupo} en este tramo.");
                    }

                    $tramoCuadrilleroId = $tramoCuadrillero->tramo_cuadrillero_id;

                    foreach ($dias as $index => $d) {
                        $fechaStr = $d->toDateString();
                        $keyDia = 'dia_' . ($index + 1);
                        $valorBruto = $fila[$keyDia] ?? null;

                        // Normalizar horas: null/'' => null, numérico => float
                        $total_horas = (is_null($valorBruto) || $valorBruto === '')
                            ? null
                            : floatval($valorBruto);

                        $where = [
                            'cuadrillero_id' => $cuadrilleroId,
                            'fecha' => $fechaStr,
                            'codigo_grupo' => $codigoGrupo,
                            'tramo_laboral_id' => $tramoLaboralId
                        ];

                        if (is_null($total_horas) || $total_horas <= 0) {
                            // No debe existir registro cuando no hay horas...
                            // salvo que ya tenga un bono calculado: en ese caso, no se borra a ciegas
                            $registroExistente = CuadRegistroDiario::where($where)->first();

                            if ($registroExistente && TramoLaboralServicio::registrosPagados(collect([$registroExistente]))->isNotEmpty()) {
                                throw new Exception(
                                    "No se puede quitar la hora de {$fila['nombres']} el {$fechaStr}: ese día ya está pagado en un desglose."
                                );
                            }

                            if ($registroExistente && $registroExistente->total_bono > 0) {
                                throw new Exception(
                                    "No se puede quitar la hora de {$fila['nombres']} el {$fechaStr}: " .
                                    "tiene un bono de {$registroExistente->total_bono} ya calculado en ese día. " .
                                    "Retire o ajuste el bono desde el módulo de bonificaciones antes de eliminar el registro."
                                );
                            }

                            CuadRegistroDiario::where($where)->delete();
                            continue;
                        }

                        // Upsert cuando hay horas > 0 (Incluye el tramo_cuadrillero_id obligatorio)
                        CuadRegistroDiario::updateOrCreate(
                            $where,
                            [
                                'tramo_cuadrillero_id' => $tramoCuadrilleroId, // 👈 Se agrega la FK NOT NULL
                                'tramo_laboral_id' => $tramoLaboralId,
                                'total_horas' => $total_horas,
                            ]
                        );
                    }
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function abrirReordenarGruposForm()
    {
        try {
            $this->mostrarReordenarGrupoForm = true;
        } catch (\Throwable $th) {
            $this->errorAlert($th);
        }
    }
    public function eliminarGrupo($codigo_grupo)
    {
        $grupo = CuadTramoLaboralGrupo::where('cuad_tramo_laboral_id', $this->tramoLaboral->id)
            ->where('codigo_grupo', $codigo_grupo)
            ->first();

        if (!$grupo) {
            $this->errorAlert('El grupo ya no existe o fue eliminado previamente.');
            $this->obtenerReporteTramo(); // por si la tabla quedó desincronizada
            return;
        }

        $tieneCuadrilleros = CuadTramoLaboralCuadrillero::where('cuad_tramo_laboral_grupo_id', $grupo->id)
            ->exists();

        if ($tieneCuadrilleros) {
            $this->errorAlert('No se puede eliminar el grupo porque tiene cuadrilleros asignados. Quítalos primero con "Eliminar cuadrillero" (se borran sus horas de la semana; los que tienen días pagados no se pueden quitar).');
            return;
        }
        // Sin cuadrilleros no quedan registros diarios (cada uno pertenece a un cuadrillero del grupo); los gastos sí quedarían sueltos
        $gastos = \App\Models\GastoAdicionalPorGrupoCuadrilla::where('cuad_tramo_laboral_id', $this->tramoLaboral->id)
            ->where('codigo_grupo', $codigo_grupo)->count();
        if ($gastos > 0) {
            $this->errorAlert("No se puede eliminar el grupo porque tiene {$gastos} gasto(s) adicional(es) en esta semana. Elimínalos o muévelos primero.");
            return;
        }

        $grupo->delete();

        $this->obtenerReporteTramo();
        $this->alert('success', 'Grupo eliminado correctamente');
    }
    public function eliminarCuadrillero($cuadrillero_id, $codigo_grupo)
    {
        try {
            $grupo = CuadTramoLaboralGrupo::where('cuad_tramo_laboral_id', $this->tramoLaboral->id)
                ->where('codigo_grupo', $codigo_grupo)
                ->first();

            if (!$grupo) {
                $this->errorAlert('El grupo no existe o fue eliminado.');
                $this->obtenerReporteTramo();
                return;
            }

            // Sale del grupo con sus registros del tramo; no se puede si tiene días pagados
            $eliminado = app(TramoLaboralServicio::class)->quitarCuadrillerosDelGrupo($grupo, [(int) $cuadrillero_id]);

            if (!$eliminado) {
                $this->errorAlert('El cuadrillero ya no estaba en este grupo.');
            } else {
                $this->alert('success', 'Cuadrillero eliminado del grupo correctamente');
            }

            $this->obtenerReporteTramo();
        } catch (\Throwable $th) {
            $this->errorAlert($th);
        }
    }
    public function registrarOrdenGrupal()
    {
        foreach ($this->listaGrupos as $index => $grupo) {
            CuadTramoLaboralGrupo::updateOrInsert(
                ['codigo_grupo' => $grupo['codigo'], 'cuad_tramo_laboral_id' => $this->tramoLaboral->id],
                ['orden' => $index + 1]
            );
        }

        $this->mostrarReordenarGrupoForm = false;
        $this->obtenerReporteTramo();
        $this->alert('success', 'Orden actualizado correctamente');
    }
    public function render()
    {
        return view('livewire.cuadrilla.gestion-cuadrilla-reporte-semanal-tramo-component', [
            // Días con cuadrilleros y sin costo del grupo: solo cuenta lo personalizado (caso CSJOYA, 23/11–05/12)
            'gruposSinCosto' => $this->tramoLaboral ? \App\Services\Cuadrilla\Grupo\CuadrillaGrupoConsulta::sinCostoEnTramo($this->tramoLaboral->id) : [],
        ]);
    }
}
