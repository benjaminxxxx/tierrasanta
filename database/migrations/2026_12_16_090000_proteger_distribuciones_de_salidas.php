<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una salida de almacén con distribuciones (o consumos de maquinaria) ya no se puede borrar a nivel de base de datos:
 * antes el enlace se vaciaba (SET NULL) o se borraba en cascada y la información "desaparecía" de la pantalla
 * (incidente del 02/12/2026 al importar los kardex de combustible). Ahora el código primero mueve la distribución a la
 * salida equivalente o la deja pendiente, con los datos de la salida que tenía en `salida_anterior`.
 *
 * Se puede volver a correr: MySQL no deshace los ALTER si algo falla a mitad, y la base del servidor antiguo no tenía
 * la llave de detalle_maquinaria_consumos (falló ahí el 16/12/2026 con lo de distribuciones ya aplicado).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('distribucion_combustibles', 'salida_anterior')) {
            Schema::table('distribucion_combustibles', function (Blueprint $table) {
                $table->json('salida_anterior')->nullable()->after('almacen_producto_salida_id');
            });
        }
        $this->llaveRestrict('distribucion_combustibles');
        $this->llaveRestrict('detalle_maquinaria_consumos');
    }

    public function down(): void
    {
        $this->cambiarLlave('detalle_maquinaria_consumos', 'cascade');
        $this->cambiarLlave('distribucion_combustibles', 'set null');
        if (Schema::hasColumn('distribucion_combustibles', 'salida_anterior')) {
            Schema::table('distribucion_combustibles', fn(Blueprint $table) => $table->dropColumn('salida_anterior'));
        }
    }

    private function llaveRestrict(string $tabla): void
    {
        $this->cambiarLlave($tabla, 'restrict');
    }

    /** Deja la llave almacen_producto_salida_id → almacen_producto_salidas con la regla ON DELETE indicada. */
    private function cambiarLlave(string $tabla, string $alBorrar): void
    {
        $nombre = "{$tabla}_almacen_producto_salida_id_foreign";
        $actual = DB::selectOne(
            'SELECT rc.DELETE_RULE AS regla FROM information_schema.REFERENTIAL_CONSTRAINTS rc
             WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = ? AND rc.CONSTRAINT_NAME = ?',
            [$tabla, $nombre]
        );

        if ($actual && strtolower($actual->regla) === $alBorrar) {
            return;
        }

        // Filas que apuntan a salidas que ya no existen impedirían crear la llave: en ese caso no se toca la tabla
        $huerfanas = DB::table($tabla)->whereNotNull('almacen_producto_salida_id')
            ->whereNotIn('almacen_producto_salida_id', DB::table('almacen_producto_salidas')->select('id'))->exists();
        if ($huerfanas) {
            return;
        }

        Schema::table($tabla, function (Blueprint $table) use ($actual) {
            if ($actual) {
                $table->dropForeign(['almacen_producto_salida_id']);
            }
        });
        Schema::table($tabla, function (Blueprint $table) use ($alBorrar) {
            $llave = $table->foreign('almacen_producto_salida_id')->references('id')->on('almacen_producto_salidas');
            match ($alBorrar) {
                'restrict' => $llave->restrictOnDelete(),
                'cascade' => $llave->cascadeOnDelete(),
                default => $llave->nullOnDelete(),
            };
        });
    }
};
