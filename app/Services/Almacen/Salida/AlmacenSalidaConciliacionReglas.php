<?php

namespace App\Services\Almacen\Salida;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Identidad FÍSICA de una salida de almacén y conciliación de un Excel contra las salidas ya registradas.
 *
 * Una salida es "lo que salió": producto + fecha + destino (máquina en combustible, campo en insumos) + cantidad.
 * El kardex (blanco/negro) y el costo NO son parte de la identidad: son su valorización y pueden cambiar (p. ej. la
 * factura nunca llegó y la salida pasa al kardex negro) sin que la salida deje de ser la misma. Lo que cuelga de una
 * salida (distribuciones de combustible) depende del hecho físico, por eso se conserva al reimportar.
 */
final class AlmacenSalidaConciliacionReglas
{
    public static function clave(int $productoId, $fecha, ?int $maquinariaId, ?string $campo, $cantidad): string
    {
        $destino = $maquinariaId ? 'm' . $maquinariaId : 'c' . mb_strtolower(trim((string) $campo));

        return $productoId . '|' . Carbon::parse($fecha)->toDateString() . '|' . $destino . '|'
            . number_format((float) $cantidad, 3, '.', '');
    }

    /** Clave de una salida guardada (modelo) o de una fila propuesta (array). */
    public static function claveDe($salida): string
    {
        $s = is_array($salida) ? (object) $salida : $salida;

        return self::clave((int) $s->producto_id, $s->fecha_reporte, $s->maquinaria_id ? (int) $s->maquinaria_id : null,
            $s->campo_nombre ?? '', $s->cantidad);
    }

    /**
     * Empareja las filas del Excel ($propuestas, del mismo kardex) con las salidas actuales del kardex.
     *
     * - Misma clave, una y una: es la misma salida → se conserva su id (se actualiza en su lugar).
     * - Varias con la misma clave: las filas del Excel de un mismo kardex son idénticas entre sí, así que da igual cuál
     *   toma cada id… salvo que haya MÁS salidas con distribuciones que filas en el Excel: no se sabe cuál de ellas
     *   sigue y cuál se fue (p. ej. pasó al kardex negro). Esas quedan "dudosas": sus distribuciones pasan a pendientes
     *   para que alguien decida, nunca se reparten al azar.
     * - Salida actual sin fila en el Excel → se elimina (sus distribuciones se mueven o quedan pendientes).
     *
     * @param  Collection  $actuales  AlmacenProductoSalida del kardex
     * @param  array<int,int>  $conDistribuciones  ids de salidas actuales que tienen distribuciones
     * @return array{ids: array<int,int>, eliminar: int[], dudosas: int[]}
     *         ids: índice de la propuesta => id de la salida que conserva
     */
    public static function conciliar(Collection $actuales, array $propuestas, array $conDistribuciones): array
    {
        $conDist = array_flip($conDistribuciones);
        $actualesPorClave = $actuales
            ->sortBy(fn($s) => [isset($conDist[$s->id]) ? 0 : 1, $s->indice ?? PHP_INT_MAX, $s->id])
            ->groupBy(fn($s) => self::claveDe($s));

        $propuestasPorClave = [];
        foreach ($propuestas as $i => $p) {
            $propuestasPorClave[self::claveDe($p)][] = $i;
        }

        $ids = [];
        $eliminar = [];
        $dudosas = [];

        foreach ($actualesPorClave as $clave => $grupo) {
            $indices = $propuestasPorClave[$clave] ?? [];
            $grupo = $grupo->values();
            $nConDist = $grupo->filter(fn($s) => isset($conDist[$s->id]))->count();

            // Más salidas con distribuciones que filas: no se sabe cuál sigue; todas las que tienen distribuciones dudan
            if ($nConDist > count($indices) && $nConDist > 1) {
                $dudosas = array_merge($dudosas, $grupo->filter(fn($s) => isset($conDist[$s->id]))->pluck('id')->all());
            }

            foreach ($grupo as $n => $salida) {
                if (isset($indices[$n])) {
                    $ids[$indices[$n]] = $salida->id;
                } else {
                    $eliminar[] = $salida->id;
                }
            }
        }

        return ['ids' => $ids, 'eliminar' => $eliminar, 'dudosas' => array_values(array_unique($dudosas))];
    }
}
