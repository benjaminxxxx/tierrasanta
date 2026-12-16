<?php

namespace App\Services\Almacen\Distribucion;

use App\Models\AlmacenProductoSalida;
use App\Models\DistribucionCombustible;
use App\Services\Almacen\Salida\AlmacenSalidaConciliacionReglas;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A qué salida de combustible pertenece una distribución que quedó sin salida (pendiente).
 *
 * Regla del día a día (verificada con las 245 distribuciones enlazadas a mano en TNH, sin excepción): una distribución
 * pertenece a la ÚLTIMA salida de combustible de su misma máquina con fecha igual o anterior al día de uso
 * (se despacha un día y se usa en los días siguientes, hasta el próximo despacho).
 *
 * Es SEGURA (se puede enlazar sola) solo si no hay duda:
 * - si se sabe cuál era su salida (salida_anterior) y hay exactamente una salida con esa misma identidad física, o
 *   no la hay pero hay UNA sola salida del mismo producto a la misma máquina ese mismo día (es su salida corregida:
 *   cambió la cantidad, p. ej. al reimportar el kardex), o
 * - si no se sabe, la regla da una sola salida (no dos despachos a la misma máquina ese día), y
 * - en ambos casos, no hay ya una distribución enlazada de esa máquina ese día (se reingresó a mano: se duplicaría).
 */
final class AlmacenDistribucionVinculoReglas
{
    /** Hasta cuántos días antes del uso se ofrecen salidas candidatas. */
    public const DIAS_CANDIDATAS = 62;

    public const SEGURA = 'segura';
    public const DUDOSA = 'dudosa';
    public const DUPLICADO = 'duplicado';
    public const REINGRESADO = 'reingresado';
    public const SIN_CANDIDATA = 'sin_candidata';

    public static function salidasCombustible(): Builder
    {
        return AlmacenProductoSalida::query()
            ->whereHas('producto', fn($q) => $q->where('categoria_codigo', 'combustible'))
            ->where(fn($q) => $q->whereNull('campo_nombre')->orWhere('campo_nombre', ''))
            ->whereNotNull('maquinaria_id');
    }

    /** Datos que se guardan de la salida al dejar pendiente una distribución (para reconocer su reemplazo). */
    public static function datosSalida(AlmacenProductoSalida $s, string $origen): array
    {
        return [
            'id' => $s->id,
            'producto_id' => (int) $s->producto_id,
            'producto' => $s->producto?->nombre_comercial,
            'fecha_reporte' => Carbon::parse($s->fecha_reporte)->toDateString(),
            'maquinaria_id' => $s->maquinaria_id ? (int) $s->maquinaria_id : null,
            'cantidad' => (float) $s->cantidad,
            'tipo_kardex' => $s->tipo_kardex,
            'origen' => $origen,
            'fecha' => now()->toDateTimeString(),
        ];
    }

    /**
     * Analiza una distribución pendiente.
     *
     * @param  Collection  $salidasMaquina  salidas de combustible de su máquina (cualquier fecha cercana)
     * @param  Collection  $enlazadasDia  distribuciones ENLAZADAS de su máquina en su misma fecha
     * @return array{estado: string, sugerida: ?int, candidatas: Collection, nota: string}
     */
    public static function analizar(DistribucionCombustible $d, Collection $salidasMaquina, Collection $enlazadasDia): array
    {
        $fecha = Carbon::parse($d->fecha)->toDateString();
        $desde = Carbon::parse($fecha)->subDays(self::DIAS_CANDIDATAS)->toDateString();

        $candidatas = $salidasMaquina
            ->filter(fn($s) => ($f = Carbon::parse($s->fecha_reporte)->toDateString()) <= $fecha && $f >= $desde)
            ->sortByDesc(fn($s) => [Carbon::parse($s->fecha_reporte)->toDateString(), $s->id])
            ->values();

        $sugerida = null;
        $nota = '';
        $dudosa = false;
        $igualesVarias = false;

        $anterior = $d->salida_anterior;
        if ($anterior) {
            $clave = AlmacenSalidaConciliacionReglas::clave((int) $anterior['producto_id'], $anterior['fecha_reporte'],
                $anterior['maquinaria_id'] ?? null, '', $anterior['cantidad']);
            $iguales = $salidasMaquina->filter(fn($s) => AlmacenSalidaConciliacionReglas::claveDe($s) === $clave)->values();

            if (!empty($anterior['dudosa'])) {
                $dudosa = true;
                $nota = 'Había varias salidas iguales (mismo día, máquina y cantidad) y no se sabe cuál era la suya: elige';
                $candidatas = $iguales->merge($candidatas)->unique('id')->values();
                $sugerida = $iguales->first()?->id;
                $igualesVarias = true;
            } elseif ($iguales->count() === 1) {
                $sugerida = $iguales->first()->id;
                $nota = 'Es la misma salida física que tenía';
            } elseif ($iguales->count() > 1) {
                $dudosa = $igualesVarias = true;
                $nota = $iguales->count() . ' salidas iguales (mismo día, máquina y cantidad): elige cuál';
                $candidatas = $iguales->merge($candidatas)->unique('id')->values();
            } else {
                // Su salida se corrigió (otra cantidad): si ese día hay una sola salida del producto a la máquina, es ella
                $mismoDia = $salidasMaquina->filter(fn($s) => (int) $s->producto_id === (int) $anterior['producto_id']
                    && Carbon::parse($s->fecha_reporte)->toDateString() === Carbon::parse($anterior['fecha_reporte'])->toDateString())->values();
                if ($mismoDia->count() === 1) {
                    $sugerida = $mismoDia->first()->id;
                    $nota = 'Su salida se corrigió (' . number_format((float) $anterior['cantidad'], 2) . ' → '
                        . number_format((float) $mismoDia->first()->cantidad, 2) . '): es la única de ese día';
                    $candidatas = $mismoDia->merge($candidatas)->unique('id')->values();
                } else {
                    $dudosa = true;
                    $nota = $mismoDia->count() > 1
                        ? $mismoDia->count() . ' salidas ese día a la máquina y la suya ya no existe: elige cuál'
                        : 'Su salida ya no existe; se sugiere la del día de despacho';
                    $candidatas = $mismoDia->merge($candidatas)->unique('id')->values();
                    $igualesVarias = $mismoDia->count() > 1;
                }
            }
        }

        if (!$sugerida && !$igualesVarias && $candidatas->isNotEmpty()) {
            $ultimaFecha = Carbon::parse($candidatas->first()->fecha_reporte)->toDateString();
            $delDia = $candidatas->filter(fn($s) => Carbon::parse($s->fecha_reporte)->toDateString() === $ultimaFecha);
            if ($delDia->count() === 1) {
                $sugerida = $delDia->first()->id;
                $nota = $nota ?: 'Último despacho a la máquina antes del uso';
            } else {
                $dudosa = true;
                $nota = $delDia->count() . ' despachos a la máquina el ' . Carbon::parse($ultimaFecha)->format('d/m/Y') . ': elige cuál';
            }
        }

        $exacta = $enlazadasDia->first(fn($e) => (string) $e->campo === (string) $d->campo
            && substr((string) $e->hora_inicio, 0, 5) === substr((string) $d->hora_inicio, 0, 5)
            && substr((string) $e->hora_salida, 0, 5) === substr((string) $d->hora_salida, 0, 5));

        $estado = match (true) {
            (bool) $exacta => self::DUPLICADO,
            $enlazadasDia->isNotEmpty() => self::REINGRESADO,
            $candidatas->isEmpty() => self::SIN_CANDIDATA,
            $dudosa || !$sugerida => self::DUDOSA,
            default => self::SEGURA,
        };

        if ($estado === self::DUPLICADO) {
            $nota = 'Ya se reingresó igual (mismo campo y horas) en la salida del '
                . Carbon::parse($exacta->salidaCombustible?->fecha_reporte)->format('d/m/Y');
        } elseif ($estado === self::REINGRESADO) {
            $nota = 'Ese día la máquina ya tiene ' . $enlazadasDia->count() . ' distribución(es) enlazada(s): revisa si se reingresó';
        } elseif ($estado === self::SIN_CANDIDATA) {
            $nota = 'No hay despachos a esta máquina en los ' . self::DIAS_CANDIDATAS . ' días anteriores';
        }

        return ['estado' => $estado, 'sugerida' => $sugerida, 'candidatas' => $candidatas, 'nota' => $nota];
    }
}
