<?php

namespace App\Services\Cochinilla\Lote;

use App\Models\CochinillaIngreso;
use Illuminate\Support\Carbon;

/**
 * Lotes de un campo en un mes, para elegir a cuál se registra el venteado o el filtrado sin recordar su número
 * (Flavia, 11/12/2026: al registrar directo en el sistema, sin el Excel, no se sabe qué n° de lote corresponde).
 */
class CochinillaLoteConsulta
{
    /**
     * @param string $mes 'Y-m'
     * @return array<int, array{id:int, lote:int, fecha:string, kilos:float, observacion:string, venteados:int, filtrados:int}>
     */
    public function delCampoEnMes(string $campo, string $mes): array
    {
        $inicio = Carbon::createFromFormat('Y-m-d', "{$mes}-01")->startOfMonth();
        return CochinillaIngreso::where('campo', $campo)
            ->whereBetween('fecha', [$inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString()])
            ->with('observacionRelacionada:codigo,descripcion')
            ->withCount(['venteados', 'filtrados'])
            ->orderByDesc('fecha')->orderByDesc('lote')
            ->get()
            ->map(fn($i) => [
                'id' => $i->id,
                'lote' => (int) $i->lote,
                'fecha' => Carbon::parse($i->fecha)->toDateString(),
                'kilos' => (float) $i->total_kilos,
                'observacion' => (string) ($i->observacionRelacionada?->descripcion ?? $i->observacion),
                'venteados' => (int) $i->venteados_count,
                'filtrados' => (int) $i->filtrados_count,
            ])->all();
    }
}
