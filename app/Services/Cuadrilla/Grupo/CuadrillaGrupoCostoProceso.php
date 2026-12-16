<?php

namespace App\Services\Cuadrilla\Grupo;

use App\Models\CuadCostoDiarioGrupo;
use App\Models\CuaGrupo;
use App\Services\Costos\Consolidacion\BddManoObraServicio;
use App\Services\Reporte\AuditoriaServicio;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Costo del día de un grupo (cuad_costos_diarios_grupos) en las semanas donde ya está.
 *
 * El costo del panel de Grupos se copia a los días al agregar el grupo a una semana. Si después se cambia en el panel
 * (o el grupo tenía 0 al agregarlo), aquí se aplica a los días ya registrados, desde una fecha, SOLO en días sin pagar:
 * un día con algún pago del grupo (esta_pagado o desglose) no se toca. Lo personalizado por cuadrillero se mantiene
 * (costo_personalizado_dia manda sobre el jornal). Los triggers copian el jornal a cuad_registros_diarios.
 */
final class CuadrillaGrupoCostoProceso
{
    /** Fecha por defecto para aplicar: inicio de la semana más reciente del grupo (no reescribe meses anteriores). */
    public static function fechaSugerida(string $codigo): ?string
    {
        $t = DB::table('cuad_tramo_grupos as tg')->join('cuad_tramos_laborales as t', 't.id', '=', 'tg.cuad_tramo_laboral_id')
            ->where('tg.codigo_grupo', $codigo)->orderByDesc('t.fecha_inicio')->value('t.fecha_inicio');
        return $t ? Carbon::parse($t)->toDateString() : null;
    }

    /** Días con cuadrilleros registrados del grupo pero sin costo del grupo (jornal vacío o 0), desde $desde. */
    public static function diasSinCosto(string $codigo, string $desde = '2000-01-01'): array
    {
        $conRegistros = DB::table('cuad_registros_diarios')->where('codigo_grupo', $codigo)
            ->where('fecha', '>=', $desde)->distinct()->pluck('fecha')
            ->map(fn($f) => Carbon::parse($f)->toDateString())->sort()->values()->all();
        $actuales = self::jornales($codigo, $conRegistros);
        return array_values(array_filter($conRegistros, fn($f) => ($actuales[$f] ?? 0) <= 0));
    }

    /**
     * Qué cambiaría al aplicar $jornal desde $desde.
     *
     * @return array{dias:int, cambian:int, sin_costo:int, pagados:int, desde:?string, hasta:?string, semanas:int}
     */
    public static function resumen(string $codigo, float $jornal, string $desde): array
    {
        $dias = self::diasEnSemanas($codigo, $desde);
        $pagados = self::diasPagados($codigo, $dias);
        $actuales = self::jornales($codigo, $dias);

        $libres = array_values(array_filter($dias, fn($f) => !isset($pagados[$f])));
        $cambian = array_values(array_filter($libres, fn($f) => abs(($actuales[$f] ?? 0) - $jornal) > 0.004));

        return [
            'dias' => count($dias),
            'cambian' => count($cambian),
            'sin_costo' => count(array_filter($libres, fn($f) => ($actuales[$f] ?? 0) <= 0)),
            'pagados' => count($pagados),
            'desde' => $cambian[0] ?? null,
            'hasta' => $cambian ? end($cambian) : null,
            'semanas' => self::semanas($codigo, $desde),
        ];
    }

    /** Aplica el jornal a los días sin pagar del grupo desde la fecha. Devuelve cuántos días cambiaron. */
    public static function aplicar(string $codigo, float $jornal, string $desde): int
    {
        if ($jornal <= 0) {
            throw new \App\Exceptions\ErrorControlado('El costo del día debe ser mayor a 0 para aplicarlo a los días registrados.');
        }

        $dias = self::diasEnSemanas($codigo, $desde);
        $pagados = self::diasPagados($codigo, $dias);
        $actuales = self::jornales($codigo, $dias);
        $cambian = array_values(array_filter($dias, fn($f) => !isset($pagados[$f]) && abs(($actuales[$f] ?? 0) - $jornal) > 0.004));

        if (!$cambian) {
            return 0;
        }

        DB::transaction(function () use ($codigo, $jornal, $cambian, $actuales) {
            foreach ($cambian as $fecha) {
                CuadCostoDiarioGrupo::updateOrCreate(['codigo_grupo' => $codigo, 'fecha' => $fecha], ['jornal' => $jornal]);
            }
            BddManoObraServicio::registrarCambio($cambian[0], end($cambian));

            AuditoriaServicio::registrar(
                modelo: CuaGrupo::class,
                modeloId: $codigo,
                accion: 'editar',
                antes: ['jornal_dias' => collect($cambian)->mapWithKeys(fn($f) => [$f => $actuales[$f] ?? null])->all()],
                despues: ['jornal_dias' => collect($cambian)->mapWithKeys(fn($f) => [$f => $jornal])->all()],
                observacion: 'Costo del grupo aplicado a ' . count($cambian) . ' día(s) sin pagar desde el panel de Grupos',
            );
        });

        return count($cambian);
    }

    /** Fechas (Y-m-d, ordenadas) de las semanas donde está el grupo, desde $desde. */
    private static function diasEnSemanas(string $codigo, string $desde): array
    {
        $desde = Carbon::parse($desde)->toDateString();
        $fechas = [];
        foreach (self::tramos($codigo, $desde) as $t) {
            $inicio = max($desde, Carbon::parse($t->fecha_inicio)->toDateString());
            foreach (CarbonPeriod::create($inicio, Carbon::parse($t->fecha_fin)->toDateString()) as $d) {
                $fechas[$d->toDateString()] = true;
            }
        }
        $fechas = array_keys($fechas);
        sort($fechas);
        return $fechas;
    }

    private static function tramos(string $codigo, string $desde)
    {
        return DB::table('cuad_tramo_grupos as tg')
            ->join('cuad_tramos_laborales as t', 't.id', '=', 'tg.cuad_tramo_laboral_id')
            ->where('tg.codigo_grupo', $codigo)
            ->where('t.fecha_fin', '>=', $desde)
            ->orderBy('t.fecha_inicio')
            ->get(['t.id', 't.fecha_inicio', 't.fecha_fin']);
    }

    private static function semanas(string $codigo, string $desde): int
    {
        return self::tramos($codigo, Carbon::parse($desde)->toDateString())->count();
    }

    /** Días con algún registro pagado del grupo: [fecha => true]. */
    private static function diasPagados(string $codigo, array $fechas): array
    {
        if (!$fechas) {
            return [];
        }
        return DB::table('cuad_registros_diarios')
            ->where('codigo_grupo', $codigo)
            ->whereIn('fecha', $fechas)
            ->where(fn($q) => $q->where('esta_pagado', true)->orWhereNotNull('desglose_detalle_id'))
            ->distinct()->pluck('fecha')
            ->mapWithKeys(fn($f) => [Carbon::parse($f)->toDateString() => true])->all();
    }

    /** Jornal actual por fecha: [fecha => jornal]. */
    private static function jornales(string $codigo, array $fechas): array
    {
        if (!$fechas) {
            return [];
        }
        return CuadCostoDiarioGrupo::where('codigo_grupo', $codigo)->whereIn('fecha', $fechas)->get()
            ->mapWithKeys(fn($c) => [Carbon::parse($c->fecha)->toDateString() => (float) $c->jornal])->all();
    }
}
