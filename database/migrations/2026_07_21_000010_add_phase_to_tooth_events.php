<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase clínica de la partida planificada: el plan de tratamiento se secuencia
 * por prioridad (1-urgencia/2-funcional/3-estética). Es nullable porque solo los eventos
 * PLANIFICADOS tienen fase — una condición existente o un procedimiento ya completado no la lleva.
 * El presupuesto por fase se recalcula server-side desde el catálogo (App\Enums\TreatmentPhase).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tooth_events', function (Blueprint $table) {
            $table->string('phase', 20)->nullable()->after('state');
        });
    }

    public function down(): void
    {
        Schema::table('tooth_events', function (Blueprint $table) {
            $table->dropColumn('phase');
        });
    }
};
