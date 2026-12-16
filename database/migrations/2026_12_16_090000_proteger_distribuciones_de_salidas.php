<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una salida de almacén con distribuciones (o consumos de maquinaria) ya no se puede borrar a nivel de base de datos:
 * antes el enlace se vaciaba (SET NULL) o se borraba en cascada y la información "desaparecía" de la pantalla
 * (incidente del 02/12/2026 al importar los kardex de combustible). Ahora el código primero mueve la distribución a la
 * salida equivalente o la deja pendiente, con los datos de la salida que tenía en `salida_anterior`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distribucion_combustibles', function (Blueprint $table) {
            $table->json('salida_anterior')->nullable()->after('almacen_producto_salida_id');
            $table->dropForeign(['almacen_producto_salida_id']);
        });
        Schema::table('distribucion_combustibles', function (Blueprint $table) {
            $table->foreign('almacen_producto_salida_id')->references('id')->on('almacen_producto_salidas')->restrictOnDelete();
        });

        Schema::table('detalle_maquinaria_consumos', function (Blueprint $table) {
            $table->dropForeign(['almacen_producto_salida_id']);
        });
        Schema::table('detalle_maquinaria_consumos', function (Blueprint $table) {
            $table->foreign('almacen_producto_salida_id')->references('id')->on('almacen_producto_salidas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('detalle_maquinaria_consumos', function (Blueprint $table) {
            $table->dropForeign(['almacen_producto_salida_id']);
        });
        Schema::table('detalle_maquinaria_consumos', function (Blueprint $table) {
            $table->foreign('almacen_producto_salida_id')->references('id')->on('almacen_producto_salidas')->cascadeOnDelete();
        });

        Schema::table('distribucion_combustibles', function (Blueprint $table) {
            $table->dropForeign(['almacen_producto_salida_id']);
        });
        Schema::table('distribucion_combustibles', function (Blueprint $table) {
            $table->dropColumn('salida_anterior');
            $table->foreign('almacen_producto_salida_id')->references('id')->on('almacen_producto_salidas')->nullOnDelete();
        });
    }
};
