<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasa de IVA POR ÍTEM del catálogo dental (IVA configurable por servicio, decisión de producto
 * 2026-07-09: "IVA configurable por servicio — 0% exento terapéutico / 16% estético").
 *
 * Verdad de dominio: el catálogo guarda montos SIN IVA y la tasa fiscal; el IVA y
 * el total se recalculan SIEMPRE server-side POR PARTIDA, nunca se toman del cliente. Antes había
 * una const global 16% que gravaba TODA partida: fabricaba impuesto sobre actos médicos
 * terapéuticos, exentos en México.
 *
 * Default 0.1600 (16%) = comportamiento previo, ADITIVO y reversible. La CLASIFICACIÓN de qué
 * procedimientos son exentos (terapéutico) vs gravados (estético) es input clínico-fiscal de
 * la clínica; la estructura (columna + recálculo por partida) queda lista para ajustarla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dental_catalog_items', function (Blueprint $table) {
            // decimal(5,4): tasa 0.0000–9.9999 (cubre 0% exento, 8% frontera, 16% general).
            $table->decimal('iva_rate', 5, 4)->default(0.1600)->after('unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('dental_catalog_items', function (Blueprint $table) {
            $table->dropColumn('iva_rate');
        });
    }
};
