<?php

namespace App\Services\Planilla\Jornada;

use App\Models\Configuracion;
use App\Models\ParametroTemporal;
use Illuminate\Support\Carbon;

/** Jornada (tope de horas) de un día del registro diario de planilla: la de su día de la semana o la cambiada para esa fecha. */
class PlanillaJornadaConsulta
{
    /** @return array<int, float> día ISO (1 lunes … 7 domingo) => horas */
    public static function semana(): array
    {
        $guardada = json_decode((string) Configuracion::find(PlanillaJornadaReglas::CONFIG_SEMANA)?->valor, true);
        $semana = PlanillaJornadaReglas::SEMANA;
        foreach (is_array($guardada) ? $guardada : [] as $dia => $horas) {
            if (isset($semana[(int) $dia]) && is_numeric($horas)) {
                $semana[(int) $dia] = (float) $horas;
            }
        }
        return array_map('floatval', $semana);
    }

    /** @return array{horas: float, semana: float, cambiada: bool} */
    public static function deFecha(string $fecha): array
    {
        $semana = self::semana()[Carbon::parse($fecha)->dayOfWeekIso];
        $cambio = ParametroTemporal::where('tipo', PlanillaJornadaReglas::PARAMETRO_DIA)->whereDate('fecha', $fecha)->value('valor');
        return [
            'horas' => is_numeric($cambio) ? (float) $cambio : $semana,
            'semana' => $semana,
            'cambiada' => is_numeric($cambio),
        ];
    }

    public static function horas(string $fecha): float
    {
        return self::deFecha($fecha)['horas'];
    }
}
