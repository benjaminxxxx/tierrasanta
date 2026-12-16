<?php

namespace App\Services\Almacen\Distribucion;

use App\Exceptions\ErrorControlado;
use App\Models\AlmacenProductoSalida;
use App\Models\DistribucionCombustible;
use App\Services\Almacen\Salida\AlmacenSalidaConciliacionReglas;
use App\Services\Reporte\AuditoriaServicio;
use Illuminate\Support\Facades\DB;

/**
 * Único lugar que cambia la salida a la que cuelga una distribución de combustible.
 *
 * Regla: una distribución nunca se borra ni se deja de ver porque su salida cambió. Antes de eliminar una salida se
 * llama a liberar(): sus distribuciones pasan a la salida equivalente (misma identidad física, p. ej. la misma salida
 * que ahora está en el kardex negro) o quedan pendientes, con los datos de la salida que tenían, para enlazarlas
 * después (solas si es seguro, o a mano). La base de datos además impide borrar una salida con distribuciones.
 */
final class AlmacenDistribucionVinculoProceso
{
    public const MOTIVO_MINIMO = 5;

    /**
     * Se llama ANTES de eliminar salidas (o cuando una importación no sabe cuál de varias salidas iguales sigue).
     * Devuelve cuántas distribuciones quedaron pendientes.
     * $dudosa: la importación no sabe cuál de varias salidas iguales era la suya; quedan pendientes aunque haya una
     * equivalente y nunca se enlazan solas (alguien elige).
     *
     * @param  int[]  $salidaIds
     */
    public static function liberar(array $salidaIds, string $origen, bool $dudosa = false): int
    {
        $salidaIds = array_values(array_unique(array_map('intval', $salidaIds)));
        if (!$salidaIds) {
            return 0;
        }

        $distribuciones = DistribucionCombustible::whereIn('almacen_producto_salida_id', $salidaIds)->get();
        if ($distribuciones->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($distribuciones, $salidaIds, $origen, $dudosa) {
            $salidas = AlmacenProductoSalida::with('producto:id,nombre_comercial')->whereIn('id', $salidaIds)->get()->keyBy('id');
            $pendientes = 0;

            foreach ($distribuciones->groupBy('almacen_producto_salida_id') as $salidaId => $grupo) {
                $salida = $salidas[$salidaId];
                $equivalente = $dudosa ? null : self::equivalente($salida, $salidaIds);
                $datos = AlmacenDistribucionVinculoReglas::datosSalida($salida, $origen) + ($dudosa ? ['dudosa' => true] : []);

                foreach ($grupo as $d) {
                    $antes = $d->only(['almacen_producto_salida_id', 'salida_anterior']);
                    if ($equivalente) {
                        $d->update(['almacen_producto_salida_id' => $equivalente->id, 'salida_anterior' => null]);
                        $obs = "{$origen}: pasa a la salida equivalente #{$equivalente->id} ({$equivalente->tipo_kardex})";
                    } else {
                        $d->update(['almacen_producto_salida_id' => null, 'salida_anterior' => $datos]);
                        $pendientes++;
                        $obs = "{$origen}: queda pendiente de enlazar (su salida #{$salida->id} se elimina)";
                    }
                    self::auditar($d, $antes, $obs);
                }
            }

            return $pendientes;
        });
    }

    /**
     * Enlaza las pendientes SEGURAS (ver AlmacenDistribucionVinculoReglas). Las dudosas o posibles duplicados quedan
     * para decidir en Distribución de combustible. Devuelve cuántas enlazó.
     */
    public static function vincularSeguras(?int $anio = null, ?int $mes = null, string $origen = 'Enlace automático'): int
    {
        $pendientes = DistribucionCombustible::whereNull('almacen_producto_salida_id')
            ->when($anio, fn($q) => $q->whereYear('fecha', $anio))
            ->when($mes, fn($q) => $q->whereMonth('fecha', $mes))
            ->get();

        $seguras = collect(AlmacenDistribucionPendienteConsulta::analizar($pendientes))
            ->where('estado', AlmacenDistribucionVinculoReglas::SEGURA);

        if ($seguras->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($seguras, $pendientes, $origen) {
            $porId = $pendientes->keyBy('id');
            foreach ($seguras as $fila) {
                self::enlazar($porId[$fila['id']], (int) $fila['sugerida'], "{$origen}: " . mb_strtolower($fila['nota']));
            }
        });

        return $seguras->count();
    }

    /** Enlace elegido por el usuario (pendientes). */
    public static function asignar(array $distribucionIds, int $salidaId): int
    {
        $salida = AlmacenDistribucionVinculoReglas::salidasCombustible()->find($salidaId);
        if (!$salida) {
            throw new ErrorControlado('La salida elegida no existe o no es una salida de combustible a una máquina.');
        }

        $distribuciones = DistribucionCombustible::whereIn('id', $distribucionIds)->get();

        return DB::transaction(function () use ($distribuciones, $salida) {
            foreach ($distribuciones as $d) {
                if ((int) $d->maquinaria_id !== (int) $salida->maquinaria_id) {
                    throw new ErrorControlado("La distribución del {$d->fecha} es de otra máquina que la salida elegida.");
                }
                self::enlazar($d, $salida->id, 'Enlazada a mano');
            }
            return $distribuciones->count();
        });
    }

    /** Elimina distribuciones (p. ej. pendientes que ya se reingresaron a mano). Con motivo y auditoría. */
    public static function eliminar(array $distribucionIds, ?string $motivo): int
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < self::MOTIVO_MINIMO) {
            throw new ErrorControlado('Indica el motivo para eliminar (mínimo ' . self::MOTIVO_MINIMO . ' letras): queda en la auditoría.');
        }

        $distribuciones = DistribucionCombustible::whereIn('id', $distribucionIds)->get();

        DB::transaction(function () use ($distribuciones, $motivo) {
            foreach ($distribuciones as $d) {
                AuditoriaServicio::registrar(
                    modelo: DistribucionCombustible::class,
                    modeloId: $d->id,
                    accion: 'eliminar',
                    antes: $d->getAttributes(),
                    observacion: $motivo,
                    camposIgnorados: ['created_at', 'updated_at'],
                );
                $d->delete();
            }
        });

        return $distribuciones->count();
    }

    /**
     * Antes de guardar salidas editadas: si alguna cambia de máquina y tiene distribuciones, pide confirmación
     * (SalidaCambiaMaquinaConDistribuciones). Con $confirmado no pregunta (las distribuciones se mueven al guardar).
     */
    public static function exigirConfirmacionCambioMaquina(array $filas, bool $confirmado): void
    {
        if ($confirmado) {
            return;
        }
        $nuevas = collect($filas)->filter(fn($f) => !empty($f['id']) && !empty($f['maquinaria_id']))
            ->mapWithKeys(fn($f) => [(int) $f['id'] => (int) $f['maquinaria_id']]);
        if ($nuevas->isEmpty()) {
            return;
        }

        $cambian = AlmacenProductoSalida::with('maquinaria:id,nombre')->whereIn('id', $nuevas->keys())->get()
            ->filter(fn($s) => $s->maquinaria_id && (int) $s->maquinaria_id !== $nuevas[$s->id]);
        $conteo = DistribucionCombustible::whereIn('almacen_producto_salida_id', $cambian->pluck('id'))
            ->selectRaw('almacen_producto_salida_id, COUNT(*) as n')->groupBy('almacen_producto_salida_id')
            ->pluck('n', 'almacen_producto_salida_id');
        $nombres = \App\Models\Maquinaria::whereIn('id', $nuevas->values())->pluck('nombre', 'id');

        $cambios = $cambian->filter(fn($s) => ($conteo[$s->id] ?? 0) > 0)->map(fn($s) => [
            'salida_id' => $s->id,
            'fecha' => \Carbon\Carbon::parse($s->fecha_reporte)->format('d/m/Y'),
            'de' => $s->maquinaria?->nombre ?? '—',
            'a' => $nombres[$nuevas[$s->id]] ?? '—',
            'distribuciones' => (int) $conteo[$s->id],
        ])->values()->all();

        if ($cambios) {
            throw new \App\Exceptions\SalidaCambiaMaquinaConDistribuciones($cambios);
        }
    }

    /** La salida cambió de máquina (confirmado): sus distribuciones pasan a la misma máquina. Devuelve cuántas. */
    public static function moverAMaquinaDeSalida(AlmacenProductoSalida $salida, string $origen): int
    {
        $distribuciones = DistribucionCombustible::where('almacen_producto_salida_id', $salida->id)
            ->where('maquinaria_id', '!=', $salida->maquinaria_id)->get();

        foreach ($distribuciones as $d) {
            $antes = $d->maquinaria_id;
            $d->update(['maquinaria_id' => $salida->maquinaria_id]);
            AuditoriaServicio::registrar(
                modelo: DistribucionCombustible::class,
                modeloId: $d->id,
                accion: 'editar',
                antes: ['maquinaria_id' => $antes],
                despues: ['maquinaria_id' => $d->maquinaria_id],
                observacion: mb_substr("{$origen}: la salida #{$salida->id} cambió de máquina", 0, 255),
            );
        }

        return $distribuciones->count();
    }

    /** Otra salida (no eliminada) con la misma identidad física; solo si hay exactamente una. */
    private static function equivalente(AlmacenProductoSalida $salida, array $excluir): ?AlmacenProductoSalida
    {
        $clave = AlmacenSalidaConciliacionReglas::claveDe($salida);
        $iguales = AlmacenDistribucionVinculoReglas::salidasCombustible()
            ->where('producto_id', $salida->producto_id)
            ->where('maquinaria_id', $salida->maquinaria_id)
            ->whereDate('fecha_reporte', $salida->fecha_reporte)
            ->whereNotIn('id', $excluir)
            ->get()
            ->filter(fn($s) => AlmacenSalidaConciliacionReglas::claveDe($s) === $clave);

        return $iguales->count() === 1 ? $iguales->first() : null;
    }

    private static function enlazar(DistribucionCombustible $d, int $salidaId, string $observacion): void
    {
        $antes = $d->only(['almacen_producto_salida_id', 'salida_anterior']);
        $d->update(['almacen_producto_salida_id' => $salidaId, 'salida_anterior' => null]);
        self::auditar($d, $antes, $observacion);
    }

    private static function auditar(DistribucionCombustible $d, array $antes, string $observacion): void
    {
        AuditoriaServicio::registrar(
            modelo: DistribucionCombustible::class,
            modeloId: $d->id,
            accion: 'editar',
            antes: ['almacen_producto_salida_id' => $antes['almacen_producto_salida_id'], 'salida_anterior' => $antes['salida_anterior']],
            despues: $d->only(['almacen_producto_salida_id', 'salida_anterior']),
            observacion: mb_substr($observacion, 0, 255),
        );
    }
}
