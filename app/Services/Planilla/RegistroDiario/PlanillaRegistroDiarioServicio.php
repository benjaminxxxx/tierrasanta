<?php

namespace App\Services\Planilla\RegistroDiario;

use App\Services\Planilla\Jornada\PlanillaJornadaReglas;
use App\Exceptions\SplitSuspensionRequeridaException;
use App\Models\CampoCampania;
use App\Models\Labores;
use App\Models\PlanDetalleHora;
use App\Models\PlanMensualDetalle;
use App\Models\PlanRegistroDiario;
use App\Models\PlanResumenDiario;
use App\Models\PlanResumenDiarioTipoAsistencia;
use App\Models\PlanTipoAsistencia;
use App\Services\Campo\CampoServicio;
use App\Services\Planilla\SincronizarSuspensionDesdeAsistenciaServicio;
use App\Services\Planilla\Asistencia\PlanTipoAsistenciaServicio;
use App\Services\Planilla\Asistencia\PlanillaAsistenciaLaborConsulta;
use App\Support\CalculoHelper;
use App\Support\FormatoHelper;
use Carbon\CarbonPeriod;
use Exception;
use Illuminate\Support\Carbon;

class PlanillaRegistroDiarioServicio
{

    public static function obtenerRegistrosMensualesConLicenciasConsiderados($mes, $anio)
    {
        return PlanRegistroDiario::whereMonth('fecha', $mes)
            ->whereYear('fecha', $anio)
            ->where('asistencia', '!=', 'A')
            ->where('total_horas', '>', 0)
            ->with([])
            ->get()
            ->map(function ($rd) {

                // Cuando se tiene licencia es proque falto, y no hay forma de que tenga bonos
                $gastoBonoFdm = 0;

                return [
                    'fecha' => formatear_fecha($rd->fecha),
                    'plan_empleado_id' => $rd->detalleMensual?->plan_empleado_id,
                    'documento' => $rd->detalleMensual?->documento ?? 'S/D',
                    'empleado_nombre' => $rd->detalleMensual?->nombres,
                    'labor' => $rd->asistencia,
                    'campo' => '-',
                    'hora_inicio' => null,
                    'hora_salida' => null,
                    'total_horas' => (float) $rd->total_horas,
                    'gasto_bono' => round($gastoBonoFdm, 2),
                ];
            });
    }
    public static function obtenerRegistrosMensualesPorCampo($campo, $mes, $anio)
    {
        return PlanDetalleHora::whereHas('registroDiario', function ($q) use ($mes, $anio) {
            $q->whereMonth('fecha', $mes)->whereYear('fecha', $anio);
        })
            ->where('campo_nombre', $campo)
            ->with(['registroDiario.actividadesBonos.actividad', 'registroDiario.detalleMensual', 'labores'])
            ->get()
            ->map(function ($detalle) {
                $rd = $detalle->registroDiario;

                // Cálculo de duración del tramo en horas
                $inicio = Carbon::parse($detalle->hora_inicio);
                $fin = Carbon::parse($detalle->hora_fin);
                $horasDetalle = $inicio->diffInMinutes($fin) / 60;

                // Cálculo de Bonos específicos del campo FDM
                $gastoBonoFdm = $rd->actividadesBonos
                    ->where('actividad.campo', 'FDM')
                    ->sum('total_bono');

                return [
                    'fecha' => formatear_fecha($rd->fecha),
                    'plan_empleado_id' => $rd->detalleMensual?->plan_empleado_id,
                    'documento' => $rd->detalleMensual?->documento ?? 'S/D',
                    'empleado_nombre' => $rd->detalleMensual?->nombres,
                    'labor' => $detalle->labores?->nombre_labor ?? $detalle->codigo_labor,
                    'campo' => $detalle->campo_nombre,
                    'hora_inicio' => $detalle->hora_inicio,
                    'hora_salida' => $detalle->hora_fin,
                    'total_horas' => $horasDetalle,
                    //'costo_dia' => $rd->jornal_aplicado,
                    //'gasto' => round($gastoProrrateado, 2),
                    'gasto_bono' => round($gastoBonoFdm, 2),
                ];
            });
    }
    public function obtenerTotalHorasPorMes($mes, $anio)
    {
        // 1. Catálogo: { codigo => acumula_asistencia }
        $tiposAsistencia = PlanTipoAsistencia::get()
            ->pluck('acumula_asistencia', 'codigo')
            ->toArray();

        // 2. Traer TODOS los empleados del mes desde PlanMensualDetalle
        $empleados = PlanMensualDetalle::whereHas('planillaMensual', function ($q) use ($mes, $anio) {
            $q->where('mes', $mes)->where('anio', $anio);
        })
            ->get(['id', 'plan_empleado_id']); // id = plan_det_men_id

        // 3. Traer registros diarios del mes
        $diarios = PlanRegistroDiario::whereHas('detalleMensual.planillaMensual', function ($q) use ($mes, $anio) {
            $q->where('mes', $mes)->where('anio', $anio);
        })
            ->get();

        // Agrupar diarios por detalle mensual
        $diariosAgrupados = $diarios->groupBy('plan_det_men_id');

        // 4. Para cada empleado calcular horas y días
        $resultado = [];

        foreach ($empleados as $emp) {

            $registros = $diariosAgrupados->get($emp->id, collect());

            $totalHoras = 0;
            $totalHorasReales = 0;
            $conteo = 0;
            $faltasInjustificadas = 0;
            $totalBonoProductividad = 0;


            foreach ($registros as $r) {
                // Validar existencia en el catálogo

                if (!array_key_exists($r->asistencia, $tiposAsistencia)) {
                    throw new Exception("El tipo de asistencia '{$r->asistencia}' no está registrado.");
                }

                if ($tiposAsistencia[$r->asistencia] == 1) {
                    if ($r->asistencia == 'A') {
                        $totalHorasReales += $r->total_horas;
                    }
                    $totalHoras += $r->total_horas;
                    $totalBonoProductividad += $r->total_bono;
                    $conteo++;
                }
                $faltasInjustificadas += CalculoHelper::faltasInjustificadas($r->total_horas);
            }

            $resultado[$emp->plan_empleado_id] = [
                'plan_empleado_id' => $emp->plan_empleado_id,
                'horas_trabajadas' => $totalHoras,
                'horas_trabajadas_reales' => $totalHorasReales,
                'dias_trabajados' => $conteo,
                'faltas_injustificadas' => $faltasInjustificadas,
                'total_bono_productividad' => $totalBonoProductividad,
            ];
        }

        return $resultado;
    }

    /**
     * Sincroniza la asistencia diaria basada en un rango de fechas y un empleado.
     */
    public function actualizarAsistenciaPorRango($empleadoId, $fechaInicio, $fechaFin, $codigoAsistencia)
    {
        // BDD de costos: regenerar la mano de obra de estas fechas al terminar la petición
        \App\Services\Costos\Consolidacion\BddManoObraServicio::registrarCambio($fechaInicio, $fechaFin);
        $periodo = CarbonPeriod::create($fechaInicio, $fechaFin);
        $horasConsideradas = PlanTipoAsistenciaServicio::obtenerHorasConsideradas($codigoAsistencia);

        foreach ($periodo as $fecha) {

            if ($fecha->isSunday()) {
                continue;
            }

            $fechaString = $fecha->toDateString();

            // Buscamos el detalle mensual directamente cruzando con la cabecera (PlanMensual)
            // Esto es más eficiente que buscar por separado
            $detalleMensual = PlanMensualDetalle::whereHas('planillaMensual', function ($query) use ($fecha) {
                $query->where('mes', $fecha->month)
                    ->where('anio', $fecha->year);
            })
                ->where('plan_empleado_id', $empleadoId)
                ->first();

            if ($detalleMensual) {
                PlanRegistroDiario::updateOrCreate(
                    [
                        'plan_det_men_id' => $detalleMensual->id,
                        'fecha' => $fechaString,
                    ],
                    [
                        'asistencia' => $codigoAsistencia,
                        'total_horas' => $horasConsideradas
                    ]
                );
            }
        }
    }
    /*
    private function procesarDatos($datos, $totalActividades): array
    {
        $camposNormalizados = CampoServicio::obtenerMapaCamposNormalizados();
        $labores = Labores::pluck('codigo')->toArray();
        $datosProcesados = [];

        foreach ($datos as $i => $informacion) {
            $fila = $i + 1;
            $planillaMensualDetalleId = $informacion['plan_men_detalle_id'] ?? null;
            $asistencia = trim($informacion['asistencia'] ?? '');

            if (!$planillaMensualDetalleId) {
                continue;
            }

            $tramos = [];
            $sumaHorasTramos = 0;

            // Procesamiento de tramos/actividades
            for ($x = 1; $x <= $totalActividades; $x++) {
                $inicio = $informacion["entrada_$x"] ?? null;
                $fin = $informacion["salida_$x"] ?? null;
                $labor = $informacion["labor_$x"] ?? null;
                $campo = $informacion["campo_$x"] ?? null;

                if (!$inicio && !$fin && !$campo && !$labor) {
                    continue;
                }

                if (!$inicio || !$fin || !$campo || !$labor) {
                    throw new Exception("Valores incompletos en fila {$fila}, tramo {$x}");
                }

                $campoKey = mb_strtolower($campo);
                if (!array_key_exists($campoKey, $camposNormalizados)) {
                    throw new Exception("El campo '{$campo}' en fila {$fila} no existe o no tiene alias.");
                }

                if (!in_array($labor, $labores)) {
                    throw new Exception("La labor '{$labor}' en fila {$fila} no existe.");
                }
                $inicio = FormatoHelper::normalizarHora($inicio);
                $fin = FormatoHelper::normalizarHora($fin);
                // Horas en 24 h: 3:20 de la tarde es 15:20. Un tramo invertido daría horas negativas.
                if ($fin <= $inicio) {
                    throw new Exception("Fila {$fila}, tramo {$x}: la hora de salida (" . substr($fin, 0, 5)
                        . ') debe ser posterior a la de entrada (' . substr($inicio, 0, 5) . '). Usa formato 24 h (15:20, no 3:20).');
                }
                $hInicio = Carbon::parse($inicio);
                $hFin = Carbon::parse($fin);

                $horas = $hInicio->floatDiffInHours($hFin);

                $sumaHorasTramos += $horas;
                $tramos[] = [
                    'codigo_labor' => $labor,
                    'campo_nombre' => $camposNormalizados[$campoKey],
                    'hora_inicio' => $hInicio->format('H:i'),
                    'hora_fin' => $hFin->format('H:i'),
                ];
            }

            if (!empty($tramos) && trim($asistencia) != 'A') {
                throw new Exception("Si hay detalle, debe agregar un tipo de asistencia A.");
            }
            // --- Lógica de Negocio para Total Horas ---
            if ($asistencia === 'A') {
                if (empty($tramos)) {
                    throw new Exception("Debe agregar detalle si tiene asistencia en la fila {$fila}");
                }
                // Si es Asistencia, el total es la suma de los tramos
                $totalFinal = $sumaHorasTramos;
            } else {
                // Si NO es 'A', tomamos el total_horas que viene del input (o 0 si no existe)
                $totalFinal = $informacion['total_horas'] ?? 0;
            }

            $datosProcesados[] = [
                'plan_det_men_id' => $planillaMensualDetalleId,
                'asistencia' => $asistencia,
                'total_horas' => $totalFinal,
                'tramos' => $tramos
            ];
        }

        return $datosProcesados;
    }*/
    private function procesarDatos($datos, $totalActividades, $fecha, ?float $jornada = null): array
    {
        $excesos = []; // trabajadores que pasan la jornada del día (se reportan todos juntos)
        $camposNormalizados = CampoServicio::obtenerMapaCamposNormalizados();
        $labores = Labores::pluck('codigo')->toArray();
        $laboresSuspension = app(PlanillaAsistenciaLaborConsulta::class)->asistenciaPorLabor();
        $datosProcesados = [];
        $camposSinCampaniaVigente = []; // <-- acumulador, para reportar todos juntos

        $camposConCampaniaVigente = CampoCampania::where('fecha_inicio', '<=', $fecha)
            ->where(function ($q) use ($fecha) {
                $q->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $fecha);
            })
            ->pluck('campo')
            ->flip();

        foreach ($datos as $i => $informacion) {
            // En los mensajes: el nombre del trabajador (el número de fila no coincide con la tabla)
            $fila = !empty($informacion['nombres']) ? "{$informacion['nombres']}" : (string) ($i + 1);
            $planillaMensualDetalleId = $informacion['plan_men_detalle_id'] ?? null;
            $asistencia = trim($informacion['asistencia'] ?? '');

            if (!$planillaMensualDetalleId) {
                continue;
            }

            $tramos = [];
            $sumaHorasTramos = 0;
            $horasRiego = 0; // FDM/81: las controla el reporte de riego, no la jornada de planilla

            for ($x = 1; $x <= $totalActividades; $x++) {
                $inicio = $informacion["entrada_$x"] ?? null;
                $fin = $informacion["salida_$x"] ?? null;
                $labor = $informacion["labor_$x"] ?? null;
                $campo = $informacion["campo_$x"] ?? null;

                if (!$inicio && !$fin && !$campo && !$labor) {
                    continue;
                }

                if (!$inicio || !$fin || !$campo || !$labor) {
                    throw new Exception("Valores incompletos en fila {$fila}, tramo {$x}");
                }

                $campoKey = mb_strtolower($campo);
                if (!array_key_exists($campoKey, $camposNormalizados)) {
                    throw new Exception("El campo '{$campo}' en fila {$fila} no existe o no tiene alias.");
                }

                if (!in_array($labor, $labores)) {
                    throw new Exception("La labor '{$labor}' en fila {$fila} no existe.");
                }

                $nombreCampoReal = $camposNormalizados[$campoKey];

                // Labor de suspensión (DM, vacaciones, feriado…): no es trabajo en un campo, su costo va a FDM
                $codigoSuspension = $laboresSuspension[(string) $labor] ?? null;
                if ($codigoSuspension && $nombreCampoReal !== 'FDM') {
                    throw new Exception("Fila {$fila}, tramo {$x}: la labor {$labor} es de suspensión ({$codigoSuspension}), su campo debe ser FDM (está en {$nombreCampoReal}).");
                }

                // Campaña vigente en la fecha (ya cargadas arriba). No entra al IF si existe campaña vigente O si el campo es 'FDM'
                if (!isset($camposConCampaniaVigente[$nombreCampoReal]) && $nombreCampoReal !== 'FDM') {
                    $camposSinCampaniaVigente[$nombreCampoReal] = true;
                    continue;
                }

                $inicio = FormatoHelper::normalizarHora($inicio);
                $fin = FormatoHelper::normalizarHora($fin);
                // Horas en 24 h: 3:20 de la tarde es 15:20. Un tramo invertido daría horas negativas.
                if ($fin <= $inicio) {
                    throw new Exception("Fila {$fila}, tramo {$x}: la hora de salida (" . substr($fin, 0, 5)
                        . ') debe ser posterior a la de entrada (' . substr($inicio, 0, 5) . '). Usa formato 24 h (15:20, no 3:20).');
                }
                $hInicio = Carbon::parse($inicio);
                $hFin = Carbon::parse($fin);

                $horas = $hInicio->floatDiffInHours($hFin);

                $sumaHorasTramos += $horas;
                if (PlanillaJornadaReglas::esRiego($nombreCampoReal, $labor)) {
                    $horasRiego += $horas;
                }
                $tramos[] = [
                    'codigo_labor' => $labor,
                    'campo_nombre' => $nombreCampoReal,
                    'hora_inicio' => $hInicio->format('H:i'),
                    'hora_fin' => $hFin->format('H:i'),
                ];
            }

            if (!empty($tramos) && trim($asistencia) != 'A') {
                throw new Exception("Si hay detalle, debe agregar un tipo de asistencia A.");
            }

            if ($asistencia === 'A') {
                if (empty($tramos) && empty($camposSinCampaniaVigente)) {
                    throw new Exception("Debe agregar detalle si tiene asistencia en la fila {$fila}");
                }
                $totalFinal = $sumaHorasTramos;
            } else {
                // Total borrado en la tabla (llegaba '' y la base lo rechazaba: tickets #1–#7): sin asistencia es 0; con
                // un código (V, DM, LCG…) son las horas de ese código
                $totalFinal = $informacion['total_horas'] ?? null;
                if (!is_numeric($totalFinal)) {
                    $horasCodigo ??= PlanTipoAsistencia::pluck('horas_jornal', 'codigo')->all();
                    $totalFinal = $asistencia === '' ? 0 : (float) ($horasCodigo[$asistencia] ?? 0);
                }
            }
            // Vigilancia: turnos largos, el total se escribe a mano y no tiene tope
            $sinLimite = PlanillaJornadaReglas::sinLimite(array_column($tramos, 'codigo_labor'));
            if ($asistencia === 'A' && $sinLimite && PlanillaJornadaReglas::horas($informacion['total_horas'] ?? '') > 0) {
                $totalFinal = round(PlanillaJornadaReglas::horas($informacion['total_horas']), 2);
            }
            $horasDelDia = PlanillaJornadaReglas::horas($totalFinal);
            if ($jornada !== null && !$sinLimite && $horasDelDia - $horasRiego > $jornada + 0.001) {
                $excesos[] = "{$fila} (" . PlanillaJornadaReglas::texto($horasDelDia) . ($asistencia !== 'A' ? " de {$asistencia}" : '') . ')';
            }

            $datosProcesados[] = [
                'plan_det_men_id' => $planillaMensualDetalleId,
                'asistencia' => $asistencia,
                'total_horas' => $totalFinal,
                'tramos' => $tramos
            ];
        }

        if ($excesos) {
            throw new \App\Exceptions\ErrorControlado('No se guardó: la jornada del ' . Carbon::parse($fecha)->format('d/m/Y') . ' es de '
                . PlanillaJornadaReglas::texto($jornada) . ' y pasan: ' . implode(', ', $excesos) . '. Corrige sus horas; si ese día la jornada '
                . 'fue más larga, cámbiala en «Jornada del día», arriba de la tabla. La vigilancia (labor 95) no tiene tope y el riego (FDM/81) '
                . 'no cuenta: lo controla el reporte de riego.');
        }

        // Se lanza al final, con TODOS los campos afectados en un solo mensaje
        if (!empty($camposSinCampaniaVigente)) {
            $campos = implode(', ', array_keys($camposSinCampaniaVigente));
            throw new Exception("Los siguientes campos {$campos} no tienen una campaña vigente dentro de la fecha.");
        }

        return $datosProcesados;
    }
    /**
     * @param float|null $jornada tope de horas por trabajador (PlanillaJornadaConsulta); null = sin tope (riego guarda con
     *                            su propio límite)
     */
    public function guardarRegistrosDiarios($fecha, $datos, $totalActividades, ?float $jornada = null)
    {
        // BDD de costos: regenerar la mano de obra de estas fechas al terminar la petición
        \App\Services\Costos\Consolidacion\BddManoObraServicio::registrarCambio($fecha);
        // Nunca leer menos tramos de los que traen datos: los de más se borraban sin aviso al guardar la fila
        $totalActividades = PlanillaRegistroDiarioReglas::totalActividades((int) $totalActividades, $datos);
        $this->validarContratos($fecha, $datos);
        $datosLimpios = $this->procesarDatos($datos, $totalActividades, $fecha, $jornada);

        // Todo o nada: si falla una fila (p. ej. una suspensión que hay que partir) no queda medio día guardado
        \Illuminate\Support\Facades\DB::transaction(fn() => $this->guardarProcesados($fecha, $datosLimpios));
    }

    private function guardarProcesados($fecha, array $datosLimpios): void
    {
        foreach ($datosLimpios as $item) {

            // Leer el estado ANTERIOR antes de sobrescribirlo, para detectar el cambio
            $registroAnterior = PlanRegistroDiario::where('plan_det_men_id', $item['plan_det_men_id'])
                ->where('fecha', $fecha)
                ->first();

            // Código efectivo: A con todo el detalle en una labor de suspensión (8 h de 97) cuenta como DM
            $laborAsistencia = app(PlanillaAsistenciaLaborConsulta::class);
            $asistenciaAnterior = $registroAnterior ? $laborAsistencia->codigoEfectivo(
                $registroAnterior->asistencia,
                $registroAnterior->detalles()->get()->map(fn($d) => ['codigo_labor' => $d->codigo_labor, 'minutos' => $this->minutosTramo($d->hora_inicio, $d->hora_fin)])
            ) : null;
            $asistenciaNueva = $laborAsistencia->codigoEfectivo(
                $item['asistencia'] ?: null,
                array_map(fn($t) => ['codigo_labor' => $t['codigo_labor'], 'minutos' => $this->minutosTramo($t['hora_inicio'], $t['hora_fin'])], $item['tramos'])
            );

            $registro = PlanRegistroDiario::updateOrCreate(
                ['plan_det_men_id' => $item['plan_det_men_id'], 'fecha' => $fecha],
                ['asistencia' => $item['asistencia'], 'total_horas' => $item['total_horas']]
            );

            if ($asistenciaAnterior !== $asistenciaNueva) {
                $planEmpleadoId = $registro->detalleMensual->plan_empleado_id; // ajustar según tu relación real

                app(SincronizarSuspensionDesdeAsistenciaServicio::class)->sincronizar(
                    $planEmpleadoId,
                    $fecha,
                    $asistenciaAnterior,
                    $asistenciaNueva
                );
            }

            if (empty($item['tramos'])) {
                $registro->detalles()->delete();
                if ($item['asistencia'] === '')
                    $registro->delete();
                continue;
            }

            $this->sincronizarTramos($registro, $item['tramos']);
        }

        $this->actualizarResumenAsistencia($fecha);
    }

    /**
     * La lista es del mes: quien cesó sigue en ella. Un día fuera de su contrato solo admite vacío o el código de
     * renuncia (R); asistencias, faltas o labores ahí no corresponden (se pagarían o contarían sin contrato).
     */
    private function validarContratos(string $fecha, array $datos): void
    {
        $detalleIds = array_filter(array_map(fn($f) => $f['plan_men_detalle_id'] ?? null, $datos));
        if (!$detalleIds) {
            return;
        }
        $empleadoPorDetalle = PlanMensualDetalle::whereIn('id', $detalleIds)->pluck('plan_empleado_id', 'id');
        $conContrato = \App\Models\PlanContrato::whereIn('plan_empleado_id', $empleadoPorDetalle->values())
            ->where('tipo_planilla', 'agraria')
            ->whereDate('fecha_inicio', '<=', $fecha)
            ->where(fn($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $fecha))
            ->pluck('plan_empleado_id')->flip();
        $renuncia = PlanTipoAsistencia::codigosConRol(PlanTipoAsistencia::ROL_RENUNCIA);

        $fuera = [];
        foreach ($datos as $f) {
            $empleado = $empleadoPorDetalle[$f['plan_men_detalle_id'] ?? 0] ?? null;
            if (!$empleado || isset($conContrato[$empleado])) {
                continue;
            }
            $codigo = trim((string) ($f['asistencia'] ?? ''));
            $conTramos = PlanillaRegistroDiarioReglas::tramosUsados([$f]) > 0;
            if (($codigo !== '' && !in_array($codigo, $renuncia, true)) || $conTramos) {
                $fuera[] = $f['nombres'] ?? "trabajador {$empleado}";
            }
        }
        if ($fuera) {
            throw new \App\Exceptions\ErrorControlado('Sin contrato el ' . Carbon::parse($fecha)->format('d/m/Y') . ': '
                . implode(', ', array_slice($fuera, 0, 5)) . (count($fuera) > 5 ? '…' : '')
                . '. Ese día solo se puede dejar vacío o con R. Si sí trabajó, revisa las fechas de su contrato.');
        }
    }

    private function minutosTramo($inicio, $fin): int
    {
        return (int) Carbon::parse($inicio)->diffInMinutes(Carbon::parse($fin), false);
    }

    private function sincronizarTramos($registro, array $tramosNuevos)
    {
        $clave = fn($t) => "{$t['codigo_labor']}|{$t['campo_nombre']}|{$t['hora_inicio']}|{$t['hora_fin']}";

        $existentes = $registro->detalles()->get();
        $existentesMap = $existentes->keyBy(fn($e) => $clave($e->toArray()));
        $nuevosMap = collect($tramosNuevos)->keyBy($clave);

        // Eliminar los que ya no vienen
        foreach ($existentes as $ex) {
            if (!$nuevosMap->has($clave($ex->toArray())))
                $ex->delete();
        }

        // Crear los que no existen y dejar el orden de la tabla (tramo 1, 2, 3…)
        $orden = 0;
        foreach ($nuevosMap as $key => $nuevo) {
            $orden++;
            $existente = $existentesMap->get($key);
            if (!$existente) {
                $registro->detalles()->create(array_merge($nuevo, ['orden' => $orden]));
            } elseif ((int) $existente->orden !== $orden) {
                $existente->update(['orden' => $orden]);
            }
        }
    }

    /** Recalcula los totales por código de asistencia del día (también lo usa la sincronización de suspensiones). */
    public function actualizarResumenAsistencia($fecha)
    {
        $resumen = PlanResumenDiario::firstOrCreate(['fecha' => $fecha]);

        // 1️⃣ Recalcular desde BD (fuente real)
        $totales = PlanRegistroDiario::whereDate('fecha', $fecha)
            ->where('asistencia', '!=', '')
            ->selectRaw('asistencia, COUNT(*) as total')
            ->groupBy('asistencia')
            ->pluck('total', 'asistencia')
            ->toArray();

        $totalPlanilla = array_sum($totales);

        $codigosNuevos = array_keys($totales);

        // 2️⃣ eliminar los que ya no existen
        PlanResumenDiarioTipoAsistencia::where('plan_res_dia_id', $resumen->id)
            ->whereNotIn('codigo', $codigosNuevos)
            ->delete();

        foreach ($totales as $codigo => $cantidad) {

            $registro = PlanResumenDiarioTipoAsistencia::where([
                'plan_res_dia_id' => $resumen->id,
                'codigo' => $codigo,
                'fecha' => $fecha,
            ])->first();

            if (!$registro) {

                $tipo = app(PlanTipoAsistenciaServicio::class)->obtenerPorCodigo($codigo);
                if (!$tipo) {
                    continue;
                }

                PlanResumenDiarioTipoAsistencia::create([
                    'plan_res_dia_id' => $resumen->id,
                    'codigo' => $tipo->codigo,
                    'color' => $tipo->color,
                    'descripcion' => $tipo->descripcion,
                    'horas_jornal' => $tipo->horas_jornal,
                    'tipo' => $tipo->tipo,
                    'afecta_sueldo' => $tipo->afecta_sueldo,
                    'porcentaje_remunerado' => $tipo->porcentaje_remunerado,
                    'requiere_documento' => $tipo->requiere_documento,
                    'acumula_asistencia' => $tipo->acumula_asistencia,
                    'fecha' => $fecha,
                    'total_asistidos' => $cantidad,
                ]);

            } else {

                $registro->update([
                    'total_asistidos' => $cantidad
                ]);
            }
        }

        $resumen->update([
            'total_planilla' => $totalPlanilla
        ]);
    }
}