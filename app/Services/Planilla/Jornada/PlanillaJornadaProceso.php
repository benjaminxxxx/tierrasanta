<?php

namespace App\Services\Planilla\Jornada;

use App\Models\Configuracion;
use App\Models\ParametroTemporal;
use App\Services\Reporte\AuditoriaServicio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Guarda la jornada de planilla por día de la semana (Sistema → Configuración) o para una fecha (registro diario). */
class PlanillaJornadaProceso
{
    /** @param array $semana día ISO => horas */
    public function guardarSemana(array $semana): void
    {
        $antes = PlanillaJornadaConsulta::semana();
        $nueva = [];
        foreach (PlanillaJornadaReglas::DIAS as $dia => $nombre) {
            $nueva[$dia] = PlanillaJornadaReglas::validarHoras($semana[$dia] ?? null, $nombre);
        }
        DB::transaction(function () use ($antes, $nueva) {
            Configuracion::updateOrCreate(['codigo' => PlanillaJornadaReglas::CONFIG_SEMANA], [
                'valor' => json_encode($nueva),
                'descripcion' => 'Jornada (tope de horas por trabajador) de cada día de la semana en el registro diario de planilla',
            ]);
            AuditoriaServicio::registrar(Configuracion::class, 0, 'editar', ['jornada' => $antes], ['jornada' => $nueva],
                'Jornada de planilla por día de la semana');
        });
    }

    /** @param mixed $horas vacío = vuelve a la jornada de su día de la semana */
    public function guardarDia(string $fecha, $horas): void
    {
        $fecha = Carbon::parse($fecha)->toDateString();
        $antes = PlanillaJornadaConsulta::deFecha($fecha);
        $vacio = trim((string) $horas) === '';
        $nueva = $vacio ? null : PlanillaJornadaReglas::validarHoras($horas, 'Jornada del día');
        DB::transaction(function () use ($fecha, $antes, $nueva) {
            if ($nueva === null || $nueva === $antes['semana']) {
                ParametroTemporal::where('tipo', PlanillaJornadaReglas::PARAMETRO_DIA)->whereDate('fecha', $fecha)->delete();
            } else {
                ParametroTemporal::updateOrCreate(['tipo' => PlanillaJornadaReglas::PARAMETRO_DIA, 'fecha' => $fecha],
                    ['valor' => (string) $nueva, 'creado_por' => auth()->id(), 'actualizado_por' => auth()->id()]);
            }
            AuditoriaServicio::registrar(ParametroTemporal::class, 0, 'editar', ['jornada' => $antes['horas']],
                ['jornada' => $nueva ?? $antes['semana']], 'Jornada de planilla del ' . Carbon::parse($fecha)->format('d/m/Y'));
        });
        Cache::forget('param_' . PlanillaJornadaReglas::PARAMETRO_DIA . "_{$fecha}");
    }
}
