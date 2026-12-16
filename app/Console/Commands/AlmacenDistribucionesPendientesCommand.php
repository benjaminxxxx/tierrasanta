<?php

namespace App\Console\Commands;

use App\Services\Almacen\Distribucion\AlmacenDistribucionPendienteConsulta;
use App\Services\Almacen\Distribucion\AlmacenDistribucionVinculoProceso;
use App\Services\Almacen\Distribucion\AlmacenDistribucionVinculoReglas;
use App\Models\DistribucionCombustible;
use Illuminate\Console\Command;

/**
 * Distribuciones de combustible sin salida (pendientes). Muestra cuántas hay por mes y estado y, con --enlazar, enlaza
 * solo las SEGURAS (ver AlmacenDistribucionVinculoReglas). Las demás se deciden en Almacén → Distribución de combustible.
 *
 * Se corre una vez al desplegar la protección de distribuciones (16/12/2026): recupera las de setiembre y octubre que
 * quedaron sin salida al importar los kardex de combustible el 02/12/2026.
 */
class AlmacenDistribucionesPendientesCommand extends Command
{
    protected $signature = 'almacen:distribuciones-pendientes {--enlazar : enlaza las seguras (sin esta opción solo muestra)}';

    protected $description = 'Muestra las distribuciones de combustible sin salida y enlaza las que no tienen duda';

    public function handle(): int
    {
        $pendientes = DistribucionCombustible::whereNull('almacen_producto_salida_id')->get();
        if ($pendientes->isEmpty()) {
            $this->info('No hay distribuciones de combustible sin salida.');
            return self::SUCCESS;
        }

        $filas = collect(AlmacenDistribucionPendienteConsulta::analizar($pendientes));
        $estados = [
            AlmacenDistribucionVinculoReglas::SEGURA => 'Seguras',
            AlmacenDistribucionVinculoReglas::DUDOSA => 'Dudosas',
            AlmacenDistribucionVinculoReglas::DUPLICADO => 'Duplicado exacto',
            AlmacenDistribucionVinculoReglas::REINGRESADO => 'Día reingresado',
            AlmacenDistribucionVinculoReglas::SIN_CANDIDATA => 'Sin salida candidata',
        ];

        $this->table(array_merge(['Mes'], array_values($estados), ['Total']),
            $filas->groupBy(fn($f) => substr($f['fecha'], 0, 7))->sortKeys()->map(fn($g, $mes) => array_merge(
                [$mes],
                array_map(fn($e) => $g->where('estado', $e)->count(), array_keys($estados)),
                [$g->count()]
            ))->values()->all());

        if (!$this->option('enlazar')) {
            $this->line('Simulación: no se cambió nada. Usa --enlazar para enlazar las seguras.');
            return self::SUCCESS;
        }

        $n = AlmacenDistribucionVinculoProceso::vincularSeguras(origen: 'Recuperación tras la importación de kardex del 02/12/2026');
        $restantes = DistribucionCombustible::whereNull('almacen_producto_salida_id')->count();
        $this->info("Enlazadas: {$n}. Siguen pendientes (decidir en Distribución de combustible): {$restantes}.");

        return self::SUCCESS;
    }
}
