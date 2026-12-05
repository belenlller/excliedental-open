<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Precio unitario del catálogo dental (plan de tratamiento por pieza con
 * presupuesto). Verdad de dominio: el catálogo guarda montos **SIN IVA**; el IVA
 * 16% y el total se recalculan SIEMPRE server-side, nunca se toman del cliente.
 *
 * Nullable a propósito: las CONDICIONES/hallazgos no tienen precio (no se cotizan); solo los
 * PROCEDIMIENTOS lo llevan. Un procedimiento sin precio cargado se trata como no presupuestable
 * (0) y se marca en la respuesta, sin romper el cálculo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dental_catalog_items', function (Blueprint $table) {
            // Monto base SIN IVA. decimal(10,2): hasta 99,999,999.99 por ítem.
            $table->decimal('unit_price', 10, 2)->nullable()->after('cdt_code');
        });
    }

    public function down(): void
    {
        Schema::table('dental_catalog_items', function (Blueprint $table) {
            $table->dropColumn('unit_price');
        });
    }
};
