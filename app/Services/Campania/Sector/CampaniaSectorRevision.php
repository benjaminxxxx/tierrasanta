<?php

namespace App\Services\Campania\Sector;

use App\Exceptions\ErrorControlado;
use App\Models\CampaniaSector;
use App\Models\CampoCampania;
use App\Services\Campo\Actividad\CampoActividadConsulta;
use App\Services\Campo\Actividad\CampoActividadReglas;
use App\Services\Campo\CampoServicio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Al guardar horas (registro diario de planilla, cuadrilla): cada labor de etapa debe caer en la etapa de alguna
 * siembra del campo ese día (mapa de etapas de la campaña).
 *
 *  - Si ninguna siembra está en esa etapa pero una está en la etapa anterior del ciclo (siembra → infestación,
 *    infestación → cosecha…), se pregunta si esa siembra pasa a la nueva etapa desde ese día.
 *  - Labores de siembra cuando el campo ya pasó la siembra: con pocos jornales es replante (se guarda sin cambiar el
 *    mapa); con RELLENO_MIN_JORNALES o más ese día se pregunta si es una nueva siembra (relleno) y se agrega al mapa.
 *  - Si no (ej. infestar en preparación de terreno, podar en siembra), es un conflicto: no se guarda hasta que la
 *    persona lo resuelva en el momento (Campania/SectorConflicto). También si una misma siembra quedaría en dos etapas
 *    el mismo día (si parte del campo se sembró en otra fecha, debe estar en el mapa).
 *
 * Solo se revisan las combinaciones campo + labor que ese día aún no estaban registradas (corregir horas de un día
 * antiguo no se traba por lo que ya había). Labores sin etapa (culturales, riego, sanidad…) y FDM no cuentan; campos
 * sin campaña o campañas sin mapa tampoco.
 */
class CampaniaSectorRevision
{
    public function __construct(
        private CampoActividadConsulta $actividades,
        private CampaniaSectorConsulta $consulta,
        private CampaniaSectorProceso $proceso,
    ) {
    }

    /**
     * @param array $tramos [['campo', 'labor', 'origen' => 'planilla'|'cuadrilla', 'trabajador_id'], …] lo que se guarda
     * @param array $excluirPlan / $excluirCuad trabajadores cuyas horas de ese día se reemplazan
     * @return array{avances: array, conflictos: array}
     *   avances a preguntar: [['campania_id', 'sector_id', 'campo', 'campania', 'grupo', 'hileras', 'actual', 'etapa', 'fecha', 'labores'], …]
     *   conflictos (una labor no cabe en ninguna etapa; se resuelven en CampaniaResolverEtapaComponent antes de guardar):
     *   [['campania_id', 'campo', 'fecha', 'familia', 'labores' => [texto], 'del_dia' => [familia => texto], 'mismo_dia' => bool], …]
     */
    public function revisar(string $fecha, array $tramos, array $excluirPlan = [], array $excluirCuad = []): array
    {
        $fecha = Carbon::parse($fecha)->toDateString();
        $mapa = CampoServicio::obtenerMapaCamposNormalizados();
        $labores = DB::table('labores')->whereNotNull('codigo')->get(['codigo', 'nombre_labor', 'codigo_mano_obra'])->keyBy('codigo');

        $nuevas = [];
        $trabajadoresNuevos = []; // campo => [codigo => [trabajador => true]] (para contar jornales de siembra)
        foreach ($tramos as $t) {
            $campo = $mapa[mb_strtolower(trim((string) ($t['campo'] ?? '')))] ?? null;
            $codigo = trim((string) ($t['labor'] ?? ''));
            if (!$campo || !is_numeric($codigo) || !CampoActividadReglas::seRevisa($campo)) {
                continue;
            }
            $nuevas[$campo][(int) $codigo] = true;
            $trabajadoresNuevos[$campo][(int) $codigo][($t['origen'] ?? 'planilla') . '|' . ($t['trabajador_id'] ?? uniqid())] = true;
        }
        if (!$nuevas) {
            return ['avances' => [], 'conflictos' => []];
        }

        // Lo que ese día ya estaba registrado (todo) y lo que queda tras guardar (sin los trabajadores que se reemplazan)
        $campos = array_keys($nuevas);
        $yaEstaba = $this->actividades->tramos($fecha, $fecha, $campos)->map(fn($t) => "{$t->campo}|{$t->labor}")->flip();
        $quedan = $this->actividades->tramos($fecha, $fecha, $campos, $excluirPlan, $excluirCuad);

        $etapaDe = function (int $codigo) use ($labores) {
            $l = $labores[$codigo] ?? null;
            $etapa = CampaniaSectorReglas::etapaDeManoObra($l?->codigo_mano_obra);
            return $etapa ? ['codigo' => $codigo, 'nombre' => (string) $l->nombre_labor, 'etapa' => $etapa, 'familia' => CampaniaSectorReglas::familia($etapa)] : null;
        };

        $avances = [];
        $conflictos = [];
        foreach ($nuevas as $campo => $codigos) {
            // Labores de etapa del campo ese día: las que quedan registradas + las que se guardan
            $delDia = $quedan->where('campo', $campo)->pluck('labor')->map(fn($c) => (int) $c)->merge(array_keys($codigos))->unique()
                ->map($etapaDe)->filter()->keyBy('codigo');
            $revisar = $delDia->filter(fn($l) => !isset($yaEstaba["{$campo}|{$l['codigo']}"]));
            if ($revisar->isEmpty()) {
                continue;
            }
            $campania = CampoCampania::where('campo', $campo)->whereDate('fecha_inicio', '<=', $fecha)
                ->where(fn($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $fecha))
                ->orderByDesc('fecha_inicio')->first();
            $sectores = $campania ? $this->consulta->sectores($campania) : [];
            if (!$sectores) {
                continue;
            }
            // Un mapa armado por el sistema puede estar atrasado (ej. la infestación se registró después): se pone al día
            $cabe = fn($l) => $l['familia'] === 'siembra' || CampaniaSectorConsulta::cubre($sectores, $fecha, $l['familia'])
                || collect($sectores)->contains(fn($s) => CampaniaSectorReglas::puedeAvanzar(CampaniaSectorConsulta::etapaEn($s['etapas'], $fecha), $l['etapa']));
            if (!$revisar->every($cabe)) {
                try {
                    $this->proceso->detectar($campania); // respeta los mapas corregidos a mano
                    $sectores = $this->consulta->sectores($campania);
                } catch (ErrorControlado) {
                    // Tiene evaluaciones en una siembra que la detección quitaría: se sigue con el mapa que hay
                }
            }
            $texto = fn($l) => "{$l['codigo']} · {$l['nombre']}";
            $conflicto = fn($labores, bool $mismoDia) => [
                'campania_id' => $campania->id,
                'campo' => $campo,
                'fecha' => $fecha,
                'familia' => $labores->first()['familia'],
                'labores' => $labores->map($texto)->values()->all(),
                'del_dia' => $delDia->groupBy('familia')->map(fn($g) => $g->map($texto)->implode(', '))->all(),
                'mismo_dia' => $mismoDia,
            ];
            $noCaben = collect();

            // Las que no caen en ninguna etapa: ¿alguna siembra puede pasar a esa etapa? (cada una avanza una vez)
            $propuestos = [];
            $nuevaSiembra = [];
            $simulados = $sectores;
            foreach ($revisar as $l) {
                if (CampaniaSectorConsulta::cubre($sectores, $fecha, $l['familia']) || collect($propuestos)->contains('etapa', $l['familia'])) {
                    continue;
                }
                $i = collect($simulados)->search(fn($s, $k) => !isset($propuestos[$k])
                    && CampaniaSectorReglas::puedeAvanzar(CampaniaSectorConsulta::etapaEn($s['etapas'], $fecha), $l['etapa']));
                if ($i === false && $l['familia'] === 'siembra') {
                    // Sembrar cuando el campo ya pasó la siembra: con pocos jornales es replante de la misma siembra (se guarda
                    // sin cambiar el mapa); con RELLENO_MIN_JORNALES o más ese día es un relleno: otra siembra con su fecha
                    $descartado = collect((array) ($campania->rellenos_descartados ?? []))
                        ->contains(fn($d) => abs(Carbon::parse($d)->diffInDays(Carbon::parse($fecha), false)) <= CampaniaSectorReglas::DIAS_GRUPO);
                    if (!$nuevaSiembra && !$descartado && $this->jornalesSiembra($campo, $quedan, $trabajadoresNuevos[$campo] ?? [], $etapaDe) >= CampaniaSectorReglas::RELLENO_MIN_JORNALES) {
                        $nuevaSiembra = [$l];
                    }
                    continue;
                }
                if ($i === false) {
                    if ($l['familia'] !== 'siembra') {
                        $noCaben->push($l);
                    }
                    continue;
                }
                $nueva = $l['familia']; // re-infestación o cosecha de madres sin infestación previa → infestación
                $propuestos[$i] = ['actual' => CampaniaSectorConsulta::etapaEn($simulados[$i]['etapas'], $fecha), 'etapa' => $nueva, 'labores' => [$l]];
                $simulados[$i]['etapas'] = CampaniaSectorReglas::conEtapa($simulados[$i]['etapas'], $nueva, $fecha);
            }
            if ($noCaben->isNotEmpty()) {
                // Primero se corrige el mapa (una etapa a la vez); al guardar otra vez se vuelve a revisar todo
                $conflictos[] = $conflicto($noCaben->where('familia', $noCaben->first()['familia']), false);
                continue;
            }
            foreach ($revisar as $l) {
                foreach ($propuestos as $i => $p) {
                    if ($p['etapa'] === $l['familia'] && !in_array($l, $p['labores'], true)) {
                        $propuestos[$i]['labores'][] = $l;
                    }
                }
            }

            // Al pasar una siembra de etapa no puede quedar fuera otra labor de ese mismo día (una siembra no está en dos
            // etapas el mismo día). Si parte del campo sigue en la etapa anterior, es otra siembra: debe estar en el mapa.
            if ($propuestos) {
                $quedarianFuera = $delDia->filter(fn($l) => CampaniaSectorConsulta::cubre($sectores, $fecha, $l['familia']) && !CampaniaSectorConsulta::cubre($simulados, $fecha, $l['familia']));
                if ($quedarianFuera->isNotEmpty()) {
                    $conflictos[] = $conflicto(collect(reset($propuestos)['labores']), true);
                    continue;
                }
            }

            // Relleno: la nueva siembra entra al mapa desde ese día (las hileras se reparten parejo)
            if ($nuevaSiembra) {
                $avances[] = [
                    'tipo' => 'nueva_siembra',
                    'campania_id' => $campania->id,
                    'sector_id' => null,
                    'campo' => $campo,
                    'campania' => $campania->nombre_campania,
                    'grupo' => CampaniaSectorReglas::nombreSiembra(count($sectores) + 1),
                    'hileras' => '',
                    'unico' => false,
                    'actual' => null,
                    'etapa' => 'siembra',
                    'fecha' => $fecha,
                    'labores' => array_map(fn($l) => "{$l['codigo']} · {$l['nombre']}", $revisar->where('familia', 'siembra')->values()->all()),
                    'siembras' => array_map(fn($s) => "{$s['nombre']}: " . mb_strtolower(CampaniaSectorReglas::nombre(CampaniaSectorConsulta::etapaEn($s['etapas'], $fecha))), $sectores),
                ];
            }

            foreach ($propuestos as $i => $p) {
                $s = $sectores[$i];
                $avances[] = [
                    'campania_id' => $campania->id,
                    'sector_id' => $s['id'],
                    'campo' => $campo,
                    'campania' => $campania->nombre_campania,
                    'grupo' => $s['nombre'],
                    'hileras' => "{$s['hilera_desde']}–{$s['hilera_hasta']}",
                    'unico' => count($sectores) === 1,
                    'actual' => $p['actual'],
                    'etapa' => $p['etapa'],
                    'fecha' => $fecha,
                    'tipo' => 'avance',
                    'labores' => array_map(fn($l) => "{$l['codigo']} · {$l['nombre']}", $p['labores']),
                ];
            }
        }

        return [
            'avances' => collect($avances)->sortBy('campo', SORT_NATURAL)->values()->all(),
            'conflictos' => collect($conflictos)->sortBy('campo', SORT_NATURAL)->values()->all(),
        ];
    }

    /**
     * Aplica lo aceptado (con las mismas protecciones que el mapa de etapas):
     *  - avance: la siembra pasa a su nueva etapa desde ese día;
     *  - nueva_siembra: relleno, se agrega la siembra con esa fecha de siembra (las hileras se reparten parejo).
     *
     * @param array $avances lo que devolvió revisar()
     */
    public function avanzar(array $avances): void
    {
        DB::transaction(function () use ($avances) {
            foreach (collect($avances)->groupBy('campania_id') as $campaniaId => $lista) {
                $c = CampoCampania::findOrFail($campaniaId);
                $sectores = $this->consulta->sectores($c);
                $hileras = CampaniaSectorConsulta::hilerasDelCampo($c->campo);
                $textos = [];
                foreach ($lista as $a) {
                    $fecha = Carbon::parse($a['fecha'])->toDateString();
                    if (($a['tipo'] ?? 'avance') === 'nueva_siembra') {
                        $sectores = CampaniaSectorProceso::conSiembraNueva($sectores, $fecha, $hileras, $c);
                        $textos[] = 'nueva siembra (relleno) sembrada el ' . Carbon::parse($fecha)->format('d/m/Y');
                        continue;
                    }
                    $i = collect($sectores)->search(fn($s) => (int) ($s['id'] ?? 0) === (int) $a['sector_id']);
                    if ($i === false || !isset(CampaniaSectorReglas::ETAPAS[$a['etapa']])) {
                        throw new ErrorControlado("El mapa de etapas de {$c->nombre_campania} (campo {$c->campo}) cambió mientras tanto: vuelve a guardar.");
                    }
                    $sectores[$i]['etapas'] = CampaniaSectorReglas::conEtapa($sectores[$i]['etapas'], $a['etapa'], $fecha);
                    $textos[] = "{$sectores[$i]['nombre']} → " . CampaniaSectorReglas::nombre($a['etapa']) . ' desde ' . Carbon::parse($fecha)->format('d/m/Y');
                }
                $this->proceso->guardar($c, $hileras, $sectores, 'Al registrar horas: ' . implode(', ', $textos), 'horas');
            }
        });
    }

    /** Trabajadores (jornales) con labores de siembra en el campo ese día: lo que queda registrado + lo que se guarda. */
    private function jornalesSiembra(string $campo, $quedan, array $nuevos, callable $etapaDe): int
    {
        $esSiembra = fn($codigo) => ($etapaDe((int) $codigo)['familia'] ?? null) === 'siembra';
        $quienes = $quedan->where('campo', $campo)->filter(fn($t) => $esSiembra($t->labor))
            ->mapWithKeys(fn($t) => ["{$t->origen}|{$t->trabajador_id}" => true])->all();
        foreach ($nuevos as $codigo => $trabajadores) {
            if ($esSiembra($codigo)) {
                $quienes += $trabajadores;
            }
        }
        return count($quienes);
    }

    /** Los avances que vienen del navegador (confirm) se vuelven a leer solo con lo necesario. */
    public static function limpiarAvances($avances): array
    {
        return collect((array) $avances)->filter(fn($a) => is_array($a) && isset($a['campania_id'], $a['etapa'], $a['fecha']))
            ->map(fn($a) => ['tipo' => ($a['tipo'] ?? 'avance') === 'nueva_siembra' ? 'nueva_siembra' : 'avance',
                'campania_id' => (int) $a['campania_id'], 'sector_id' => (int) ($a['sector_id'] ?? 0), 'etapa' => (string) $a['etapa'],
                'fecha' => (string) $a['fecha'], 'grupo' => (string) ($a['grupo'] ?? 'Siembra')])
            ->filter(fn($a) => $a['tipo'] === 'nueva_siembra'
                ? CampoCampania::whereKey($a['campania_id'])->exists()
                : CampaniaSector::whereKey($a['sector_id'])->where('campo_campania_id', $a['campania_id'])->exists())
            ->values()->all();
    }
}
