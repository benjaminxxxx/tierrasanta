<?php

namespace App\Services\Campania\SectorConflicto;

use App\Exceptions\ErrorControlado;
use App\Models\CampoCampania;
use App\Services\Campania\Sector\CampaniaSectorConsulta;
use App\Services\Campania\Sector\CampaniaSectorProceso;
use App\Services\Campania\Sector\CampaniaSectorReglas;
use Illuminate\Support\Carbon;

/**
 * Resuelve un conflicto de etapa al registrar horas (CampaniaSectorRevision::revisar) corrigiendo el mapa:
 *
 *  - "pasa": la siembra entra a la etapa desde ese día; las etapas que se salta se completan con su fecha (o se dejan
 *    sin registrar, a propósito);
 *  - "parte": la labor es de unas hileras sembradas en otra fecha: se separan como otra siembra con su propia etapa y
 *    las demás siguen como estaban.
 *
 * Se guarda con las mismas protecciones y auditoría que el mapa de etapas (CampaniaSectorProceso::guardar).
 */
class CampaniaSectorConflictoProceso
{
    public function __construct(private CampaniaSectorConsulta $consulta, private CampaniaSectorProceso $proceso)
    {
    }

    /**
     * Cómo quedaría el mapa (no guarda).
     *
     * @param array $r ['opcion' => 'pasa'|'parte', 'sector_id', 'fechas' => [etapa => fecha],
     *                  y para "parte": 'hileras' => cantidad, 'extremo' => 'primeras'|'ultimas', 'siembra_parte', 'siembra_resto']
     * @throws ErrorControlado si falta un dato o no es válido
     */
    public function proponer(CampoCampania $c, array $conflicto, array $r): array
    {
        $sectores = $this->consulta->sectores($c);
        $i = collect($sectores)->search(fn($s) => (int) $s['id'] === (int) ($r['sector_id'] ?? 0));
        if ($i === false) {
            throw new ErrorControlado('Elige la siembra.');
        }
        $propuesta = match ($r['opcion'] ?? '') {
            'pasa' => $this->pasa($c, $conflicto, $sectores, $i, $r),
            'parte' => $this->parte($c, $conflicto, $sectores, $i, $r),
            default => throw new ErrorControlado('Elige qué está pasando en el campo.'),
        };

        // Ninguna labor de ese día que ya estaba en su etapa puede quedar fuera
        foreach ($conflicto['del_dia'] as $familia => $labores) {
            if (CampaniaSectorConsulta::cubre($sectores, $conflicto['fecha'], $familia) && !CampaniaSectorConsulta::cubre($propuesta, $conflicto['fecha'], $familia)) {
                throw new ErrorControlado("Ese día también hay {$labores} (" . CampaniaSectorReglas::FAMILIAS[$familia] . '): una misma siembra no puede estar en dos etapas. '
                    . 'Si solo algunas hileras cambian de etapa, elige «Son hileras sembradas en otra fecha»; si no, corrige el código.');
            }
        }
        return $propuesta;
    }

    /**
     * @param bool $unirRegistro la persona confirmó que la plantación ya registrada en esa fecha es esta siembra
     * @throws \App\Exceptions\SiembraYaRegistrada si falta confirmarlo
     */
    public function aplicar(CampoCampania $c, array $conflicto, array $r, bool $unirRegistro = false): void
    {
        $sectores = $this->proponer($c, $conflicto, $r);
        $que = $r['opcion'] === 'pasa' ? 'pasa a' : 'hileras sembradas en otra fecha, en';
        $this->proceso->guardar($c, CampaniaSectorConsulta::hilerasDelCampo($c->campo), $sectores,
            "Al registrar horas del {$this->f($conflicto['fecha'])} (" . implode(', ', $conflicto['labores']) . "): {$que} "
            . CampaniaSectorReglas::FAMILIAS[$conflicto['familia']], 'etapas', [], $unirRegistro);
    }

    private function pasa(CampoCampania $c, array $conflicto, array $sectores, int $i, array $r): array
    {
        $s = $sectores[$i];
        $actual = CampaniaSectorConsulta::etapaEn($s['etapas'], $conflicto['fecha']);
        $desde = max(CampaniaSectorConsulta::fechaMinimaEtapas($c), CampaniaSectorConflictoConsulta::inicioEtapa($s['etapas'], $conflicto['fecha']) ?? '');
        $sectores[$i]['etapas'] = $this->conEtapas($s['etapas'], CampaniaSectorReglas::familiasFaltantes($actual, $conflicto['familia']), $conflicto, $r, $desde);
        return $sectores;
    }

    private function parte(CampoCampania $c, array $conflicto, array $sectores, int $i, array $r): array
    {
        if ($conflicto['familia'] === 'preparacion') {
            throw new ErrorControlado('Las hileras en preparación de terreno todavía no tienen siembra: corrígelo en el mapa de etapas.');
        }
        $s = $sectores[$i];
        $total = $s['hilera_hasta'] - $s['hilera_desde'] + 1;
        $n = (int) ($r['hileras'] ?? 0);
        if ($total < 2) {
            throw new ErrorControlado("{$s['nombre']} tiene una sola hilera: aumenta las hileras del campo en el mapa de etapas para poder separarla.");
        }
        if ($n < 1 || $n >= $total) {
            throw new ErrorControlado("Indica cuántas hileras son, entre 1 y " . ($total - 1) . ": {$s['nombre']} tiene {$total} y debe quedar al menos una.");
        }
        $siembra = $this->fecha($r['siembra_parte'] ?? null, 'la fecha de siembra de esas hileras');
        $resto = $this->fecha($r['siembra_resto'] ?? null, 'la fecha de siembra de las demás hileras');
        if ($siembra >= $conflicto['fecha']) {
            throw new ErrorControlado("Esas hileras se sembraron antes del {$this->f($conflicto['fecha'])}, el día de la labor: revisa su fecha de siembra.");
        }
        if ($siembra === $resto) {
            throw new ErrorControlado('Las dos partes tienen la misma fecha de siembra: si se sembraron el mismo día son una sola siembra.');
        }

        $primeras = ($r['extremo'] ?? 'ultimas') === 'primeras';
        $nueva = [
            'id' => null,
            'nombre' => CampaniaSectorReglas::nombreSiembra(count($sectores) + 1),
            'fecha_siembra' => $siembra,
            'hilera_desde' => $primeras ? $s['hilera_desde'] : $s['hilera_hasta'] - $n + 1,
            'hilera_hasta' => $primeras ? $s['hilera_desde'] + $n - 1 : $s['hilera_hasta'],
        ];
        // Si se sembró dentro de la campaña, empieza en siembra; si no, llegó plantada
        $inicio = Carbon::parse($c->fecha_inicio)->toDateString();
        $nueva['etapas'] = $this->conEtapas($siembra >= $inicio ? [['etapa' => 'siembra', 'fecha_desde' => $siembra]] : [],
            CampaniaSectorReglas::familiasFaltantes('siembra', $conflicto['familia']), $conflicto, $r,
            max(CampaniaSectorConsulta::fechaMinimaEtapas($c), $siembra));

        $sectores[$i]['fecha_siembra'] = $resto;
        $sectores[$i][$primeras ? 'hilera_desde' : 'hilera_hasta'] += $primeras ? $n : -$n;
        $sectores[] = $nueva;

        // "1ª siembra", "2ª siembra"… según su fecha (los nombres puestos a mano no se tocan)
        $orden = collect($sectores)->sortBy('fecha_siembra')->keys()->flip();
        foreach ($sectores as $k => $sector) {
            if (preg_match('/^\d+ª siembra$/u', $sector['nombre'])) {
                $sectores[$k]['nombre'] = CampaniaSectorReglas::nombreSiembra($orden[$k] + 1);
            }
        }
        return collect($sectores)->sortBy('hilera_desde')->values()->all();
    }

    /** Agrega las etapas que faltan (solo las que tienen fecha, en orden y después de $desde) y la del conflicto. */
    private function conEtapas(array $etapas, array $faltantes, array $conflicto, array $r, string $desde): array
    {
        foreach ($faltantes as $etapa) {
            if (trim((string) ($r['fechas'][$etapa] ?? '')) === '') {
                continue;
            }
            $fecha = $this->fecha($r['fechas'][$etapa], 'la fecha de ' . CampaniaSectorReglas::FAMILIAS[$etapa]);
            if ($fecha < $desde || $fecha >= $conflicto['fecha']) {
                throw new ErrorControlado(ucfirst(CampaniaSectorReglas::FAMILIAS[$etapa]) . " debe empezar desde el {$this->f($desde)} y antes del {$this->f($conflicto['fecha'])}.");
            }
            $etapas = CampaniaSectorReglas::conEtapa($etapas, $etapa, $fecha);
            $desde = $fecha;
        }
        return CampaniaSectorReglas::conEtapa($etapas, $conflicto['familia'], $conflicto['fecha']);
    }

    private function fecha($valor, string $que): string
    {
        // Vacía no es "hoy" (Carbon::parse('') daría hoy)
        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', trim((string) $valor))) {
            throw new ErrorControlado("Falta {$que}.");
        }
        try {
            return Carbon::parse($valor)->toDateString();
        } catch (\Throwable) {
            throw new ErrorControlado("No es válida {$que}.");
        }
    }

    private function f(string $fecha): string
    {
        return Carbon::parse($fecha)->format('d/m/Y');
    }
}
