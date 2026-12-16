<?php

namespace App\Exceptions;

/**
 * Se cambia la máquina de salidas de combustible que ya tienen distribuciones: una persona confirma que las
 * distribuciones también pasan a la máquina nueva (si no, quedarían descuadradas en silencio).
 */
class SalidaCambiaMaquinaConDistribuciones extends ErrorControlado
{
    /** @param  array<int, array{salida_id:int, fecha:string, de:string, a:string, distribuciones:int}>  $cambios */
    public function __construct(public array $cambios)
    {
        $lineas = collect($cambios)->map(fn($c) => "{$c['fecha']}: {$c['de']} → {$c['a']} ({$c['distribuciones']} distribución(es))")->implode('; ');
        parent::__construct("Cambias la máquina de salida(s) que ya tienen distribuciones: {$lineas}. "
            . 'Si confirmas, esas distribuciones también pasan a la máquina nueva.');
    }
}
