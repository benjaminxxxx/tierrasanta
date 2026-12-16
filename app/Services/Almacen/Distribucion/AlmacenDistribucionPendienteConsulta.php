<?php

namespace App\Services\Almacen\Distribucion;

use App\Models\DistribucionCombustible;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Distribuciones de combustible sin salida (pendientes): nunca se esconden; se listan aquí para enlazarlas o, si se
 * reingresaron a mano, eliminarlas con motivo.
 */
final class AlmacenDistribucionPendienteConsulta
{
    /** Pendientes por mes de uso: ['2026-09' => 91, …]. */
    public static function porMes(): array
    {
        return DistribucionCombustible::whereNull('almacen_producto_salida_id')
            ->selectRaw("DATE_FORMAT(fecha, '%Y-%m') as mes, COUNT(*) as total")
            ->groupBy('mes')->orderBy('mes')
            ->pluck('total', 'mes')->map(fn($n) => (int) $n)->all();
    }

    /** Pendientes con fecha de uso en el mes, analizadas (estado, sugerida, candidatas). */
    public static function delMes(int $anio, int $mes): array
    {
        $pendientes = DistribucionCombustible::with('maquinaria')
            ->whereNull('almacen_producto_salida_id')
            ->whereYear('fecha', $anio)->whereMonth('fecha', $mes)
            ->orderBy('fecha')->orderBy('maquinaria_id')->orderBy('hora_inicio')
            ->get();

        return self::analizar($pendientes);
    }

    /** @return array<int, array> una fila por distribución pendiente */
    public static function analizar(Collection $pendientes): array
    {
        if ($pendientes->isEmpty()) {
            return [];
        }

        $maquinas = $pendientes->pluck('maquinaria_id')->unique()->all();
        $desde = Carbon::parse($pendientes->min('fecha'))->subDays(AlmacenDistribucionVinculoReglas::DIAS_CANDIDATAS)->toDateString();
        $hasta = Carbon::parse($pendientes->max('fecha'))->toDateString();

        $salidas = AlmacenDistribucionVinculoReglas::salidasCombustible()
            ->with(['producto:id,nombre_comercial', 'maquinaria:id,nombre'])
            ->whereIn('maquinaria_id', $maquinas)
            ->whereBetween('fecha_reporte', [$desde, $hasta])
            ->get()
            ->groupBy('maquinaria_id');

        // Distribuciones ya enlazadas de esas máquinas en esos días: delatan un reingreso a mano (posible duplicado)
        $enlazadas = DistribucionCombustible::with('salidaCombustible:id,fecha_reporte')
            ->whereNotNull('almacen_producto_salida_id')
            ->whereIn('maquinaria_id', $maquinas)
            ->whereIn('fecha', $pendientes->pluck('fecha')->map(fn($f) => Carbon::parse($f)->toDateString())->unique()->all())
            ->get()
            ->groupBy(fn($e) => $e->maquinaria_id . '|' . Carbon::parse($e->fecha)->toDateString());

        return $pendientes->map(function (DistribucionCombustible $d) use ($salidas, $enlazadas) {
            $fecha = Carbon::parse($d->fecha)->toDateString();
            $analisis = AlmacenDistribucionVinculoReglas::analizar(
                $d,
                $salidas[$d->maquinaria_id] ?? collect(),
                $enlazadas[$d->maquinaria_id . '|' . $fecha] ?? collect()
            );
            $anterior = $d->salida_anterior;

            return [
                'id' => $d->id,
                'fecha' => $fecha,
                'maquinaria_id' => $d->maquinaria_id,
                'maquinaria' => $d->maquinaria?->nombre ?? '—',
                'campo' => $d->campo,
                'hora_inicio' => substr((string) $d->hora_inicio, 0, 5),
                'hora_fin' => substr((string) $d->hora_salida, 0, 5),
                'horas' => $d->horas,
                'actividad' => $d->actividad,
                'salida_anterior' => $anterior
                    ? Carbon::parse($anterior['fecha_reporte'])->format('d/m/Y') . ' · ' . ($anterior['producto'] ?? '')
                        . ' ' . number_format((float) $anterior['cantidad'], 2) . ' (' . ($anterior['tipo_kardex'] ?? '') . ')'
                        . (isset($anterior['origen']) ? ' — ' . $anterior['origen'] : '')
                    : null,
                'estado' => $analisis['estado'],
                'nota' => $analisis['nota'],
                'sugerida' => $analisis['sugerida'],
                'candidatas' => $analisis['candidatas']->take(8)->map(fn($s) => [
                    'id' => $s->id,
                    'label' => Carbon::parse($s->fecha_reporte)->format('d/m/Y') . ' · ' . ($s->producto?->nombre_comercial ?? '')
                        . ' ' . number_format((float) $s->cantidad, 2) . ' · ' . $s->tipo_kardex,
                ])->values()->all(),
            ];
        })->values()->all();
    }
}
