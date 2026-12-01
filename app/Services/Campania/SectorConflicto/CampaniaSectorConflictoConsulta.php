<?php

namespace App\Services\Campania\SectorConflicto;

use App\Models\CampoCampania;
use App\Services\Campania\Sector\CampaniaSectorConsulta;
use App\Services\Campania\Sector\CampaniaSectorReglas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lo que muestra el panel de un conflicto de etapa (CampaniaSectorRevision::revisar): cómo está cada siembra ese día,
 * qué etapas se saltaría, con qué fecha se puede completar cada una y si la etapa ya tiene labores registradas.
 */
class CampaniaSectorConflictoConsulta
{
    public function __construct(private CampaniaSectorConsulta $sectores)
    {
    }

    /**
     * @param array $conflicto uno de los que devuelve CampaniaSectorRevision::revisar
     * @return array{siembras: array, previas: ?array, minima: string}
     *   siembras: [['id', 'nombre', 'fecha_siembra', 'hileras', 'n', 'actual', 'faltantes' => [['etapa', 'sugerida']], 'regresa'], …]
     *   previas: días anteriores con esa etapa ya registrada (desde, hasta, dias)
     */
    public function datos(CampoCampania $c, array $conflicto): array
    {
        $fecha = $conflicto['fecha'];
        $familia = $conflicto['familia'];
        $minima = CampaniaSectorConsulta::fechaMinimaEtapas($c);
        $hitos = $this->hitos($c, $minima, $fecha);

        $siembras = array_map(function ($s) use ($fecha, $familia, $hitos) {
            $actual = CampaniaSectorConsulta::etapaEn($s['etapas'], $fecha);
            $desde = self::inicioEtapa($s['etapas'], $fecha);
            return [
                'id' => $s['id'],
                'nombre' => $s['nombre'],
                'fecha_siembra' => $s['fecha_siembra'],
                'hileras' => "{$s['hilera_desde']}–{$s['hilera_hasta']}",
                'n' => $s['hilera_hasta'] - $s['hilera_desde'] + 1,
                'actual' => $actual,
                'faltantes' => array_map(fn($f) => [
                    'etapa' => $f,
                    'sugerida' => $hitos->where('familia', $f)->filter(fn($h) => $h['fecha'] < $fecha && (!$desde || $h['fecha'] >= $desde))->min('fecha'),
                ], CampaniaSectorReglas::familiasFaltantes($actual, $familia)),
                'regresa' => $actual !== null && array_search(CampaniaSectorReglas::familia($actual), CampaniaSectorReglas::ORDEN_FAMILIAS, true)
                    > array_search($familia, CampaniaSectorReglas::ORDEN_FAMILIAS, true),
            ];
        }, $this->sectores->sectores($c));

        $dias = $hitos->where('familia', $familia)->pluck('fecha')->unique()->sort()->values();
        return [
            'siembras' => $siembras,
            'previas' => $dias->isEmpty() ? null : ['desde' => $dias->first(), 'hasta' => $dias->last(), 'dias' => $dias->count()],
            'minima' => $minima,
        ];
    }

    /**
     * ¿El conflicto ya no existe? (se corrigió el mapa: la etapa ya cubre el día, o es la siguiente y al guardar
     * solo se preguntará si pasa a ella)
     */
    public function resuelto(CampoCampania $c, array $conflicto): bool
    {
        $sectores = $this->sectores->sectores($c);
        if (CampaniaSectorConsulta::cubre($sectores, $conflicto['fecha'], $conflicto['familia'])) {
            return true;
        }
        return !$conflicto['mismo_dia'] && collect($sectores)->contains(fn($s) => CampaniaSectorReglas::puedeAvanzar(
            CampaniaSectorConsulta::etapaEn($s['etapas'], $conflicto['fecha']), $conflicto['familia']));
    }

    /** Desde cuándo está en la etapa que tiene en $fecha (null = sin etapa). */
    public static function inicioEtapa(array $etapas, string $fecha): ?string
    {
        return collect($etapas)->pluck('fecha_desde')->filter(fn($f) => $f <= $fecha)->max();
    }

    /**
     * Días con cada familia de etapas: labores registradas e hitos de cochinilla. Antes del inicio de la campaña (si se
     * permite) solo el último año: más atrás es otro ciclo.
     */
    private function hitos(CampoCampania $c, string $minima, string $fecha): Collection
    {
        $minima = max($minima, min(Carbon::parse($c->fecha_inicio)->toDateString(), Carbon::parse($fecha)->subYear()->toDateString()));
        return $this->sectores->registros($c)
            ->concat($this->sectores->eventosCochinilla($c, $minima)
                ->map(fn($e) => $e + ['familia' => CampaniaSectorReglas::familia($e['etapa'])]))
            ->filter(fn($h) => Carbon::parse($h['fecha'])->toDateString() < $fecha)
            ->values();
    }
}
