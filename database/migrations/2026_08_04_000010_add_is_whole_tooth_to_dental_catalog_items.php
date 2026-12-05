<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de "pieza completa" por ítem del catálogo dental.
 *
 * Regla de dominio ya declarada en {@see \App\Enums\ToothSurface}: "un evento sobre TODA la pieza
 * (p. ej. extracción, ausencia, implante) NO lleva superficie (null)". Una pieza extraída/ausente
 * no tiene caras M/D/V/L/O/I sobre las que chartear un hallazgo: aceptar una superficie ahí produce
 * un charteo anatómicamente incoherente. La marca vive en el CATÁLOGO —no en el cliente ni en
 * códigos hardcodeados— igual que el precio, la tasa de IVA y el CDT (white label):
 * cada clínica reclasifica en BD sin tocar código.
 *
 * Default false (= comportamiento previo: cualquier ítem admite superficie) → ADITIVO y reversible.
 * El seeder marca solo los ítems ANATÓMICAMENTE inequívocos (ausente/extracción/implante). La
 * clasificación fina de casos discutibles (¿una corona o una endodoncia se chartean por pieza o por
 * superficie?) es input clínico del responsable del producto, igual que la clasificación fiscal del IVA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dental_catalog_items', function (Blueprint $table) {
            $table->boolean('is_whole_tooth')->default(false)->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('dental_catalog_items', function (Blueprint $table) {
            $table->dropColumn('is_whole_tooth');
        });
    }
};
