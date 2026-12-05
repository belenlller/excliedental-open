<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sella en el EVENTO del odontograma su naturaleza de "pieza completa".
 *
 * La marca `is_whole_tooth` vive en el catálogo ({@see database/migrations/…_add_is_whole_tooth_to_dental_catalog_items})
 * — una pieza extraída/ausente/implante actúa sobre TODO el diente y no lleva superficie. Pero el
 * catálogo es MUTABLE (una clínica puede reclasificar un ítem), mientras que el evento del
 * odontograma es un log INMUTABLE (NOM-004): corregir = agregar otro evento, nunca reinterpretar
 * uno pasado. Por eso la naturaleza de pieza completa se SNAPSHOTEA sobre el evento al crearlo,
 * igual que ya se sella el `cdt_code` desde el catálogo (nunca del cliente). Así:
 *   - el significado clínico del evento histórico no cambia si el catálogo se reclasifica luego;
 *   - la API / los impresos / la derivación del odontograma no necesitan unir al catálogo para
 *     saber si el evento es de pieza completa.
 *
 * Default false (= comportamiento previo) → ADITIVO y reversible. El valor real lo sella el
 * controlador desde el ítem del catálogo al alta; el cliente nunca lo aporta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tooth_events', function (Blueprint $table) {
            $table->boolean('is_whole_tooth')->default(false)->after('surface');
        });
    }

    public function down(): void
    {
        Schema::table('tooth_events', function (Blueprint $table) {
            $table->dropColumn('is_whole_tooth');
        });
    }
};
