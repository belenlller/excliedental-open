<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FK real `tooth_events.catalog_code` → `dental_catalog_items.code`.
 *
 * Cierra la deuda dejada explícita en la rebanada base ("la FK al catálogo se añade cuando ese
 * catálogo exista"). Verdad de dominio: FKs a catálogo con `restrictOnDelete()`,
 * NUNCA cascade — un ítem de catálogo con eventos que lo referencian no se puede borrar (se
 * desactiva con is_active). Un evento del odontograma queda así atado a una clave de catálogo real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tooth_events', function (Blueprint $table) {
            $table->foreign('catalog_code')
                ->references('code')->on('dental_catalog_items')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tooth_events', function (Blueprint $table) {
            $table->dropForeign(['catalog_code']);
        });
    }
};
