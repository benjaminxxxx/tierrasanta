<?php

namespace App\Services\Planilla\Jornada;

/**
 * Jornada del día en el registro diario de planilla: tope de horas por trabajador (Flavia, 02/12/2026: evitar horas mal
 * digitadas, como en cuadrilla y riego). Sale de una tabla por día de la semana (Sistema → Configuración) y se puede
 * cambiar para una fecha en la misma pantalla. Vale para la asistencia y para las licencias con goce, AM, DM y
 * vacaciones (sus horas se editan, pero sin pasar la jornada). La vigilancia no tiene tope y su total se escribe a mano.
 */
class PlanillaJornadaReglas
{
    public const CONFIG_SEMANA = 'planilla_jornada_semana';

    /** Cambio para una fecha (ParametroTemporal) */
    public const PARAMETRO_DIA = 'planilla_jornada_dia';

    /** Por defecto (lo registrado en 2026): lunes a miércoles 8 h, jueves y viernes 9 h, sábado 7 h, domingo 8 h. */
    public const SEMANA = [1 => 8, 2 => 8, 3 => 8, 4 => 9, 5 => 9, 6 => 7, 7 => 8];

    public const DIAS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    /** Vigilancia: turnos largos, sin tope y total escrito a mano */
    public const LABORES_SIN_LIMITE = [95];

    /**
     * Riego (FDM / labor 81): sus horas vienen del reporte de riego, que ya tiene su propio límite por día y la opción
     * «No acumular horas». No cuentan para la jornada de planilla (Flavia, 17/12/2026: sábado 6 h y los regadores 7 h).
     */
    public const CAMPO_RIEGO = 'FDM';
    public const LABOR_RIEGO = '81';

    public static function esRiego($campo, $labor): bool
    {
        return mb_strtoupper(trim((string) $campo)) === self::CAMPO_RIEGO && trim((string) $labor) === self::LABOR_RIEGO;
    }

    public const MAXIMO = 24;

    /** ¿Alguna de las labores del día no tiene tope? */
    public static function sinLimite(array $labores): bool
    {
        return (bool) array_intersect(array_map('intval', $labores), self::LABORES_SIN_LIMITE);
    }

    /**
     * Horas del total que escribe la tabla: "08.30" o "8:30" son 8 h 30 min (como la tabla las muestra); un número
     * ya es horas.
     */
    public static function horas($valor): float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $texto = trim((string) $valor);
        if (!preg_match('/^(\d+)(?:[.:](\d{1,2}))?$/', $texto, $m)) {
            return 0.0;
        }
        return (int) $m[1] + (isset($m[2]) ? (int) $m[2] / 60 : 0);
    }

    /** "8", "8.5" → horas válidas para una jornada (1 a 24). */
    public static function validarHoras($valor, string $que): float
    {
        $horas = is_numeric($valor) ? round((float) $valor, 2) : null;
        if ($horas === null || $horas < 1 || $horas > self::MAXIMO) {
            throw new \App\Exceptions\ErrorControlado("{$que}: indica las horas, de 1 a " . self::MAXIMO . '.');
        }
        return $horas;
    }

    public static function texto(float $horas): string
    {
        $h = (int) floor($horas);
        $min = (int) round(($horas - $h) * 60);
        return $min ? sprintf('%d h %02d min', $h, $min) : "{$h} h";
    }
}
