<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo dental propio del odontograma (condiciones + procedimientos).
 *
 * Es la FUENTE de los `catalog_code` que referencia cada evento del odontograma
 * (`tooth_events.catalog_code`). White label: la nomenclatura clínica es genérica (estándar
 * dental), la identidad de la clínica NO vive aquí. El catálogo es configurable en BD; cada
 * clínica activa/oculta o extiende sus ítems (is_active) sin tocar código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dental_catalog_items', function (Blueprint $table) {
            $table->id();

            // Clave estable referenciada por tooth_events.catalog_code (FK en la siguiente migración).
            // Unique para poder ser destino de la FK y para impedir duplicados de catálogo.
            $table->string('code', 60)->unique();

            // Nombre para mostrar (genérico, no cliente). El branding/idioma es white label en UI.
            $table->string('name');

            // condicion | procedimiento (App\Enums\ToothEventType) — misma taxonomía que el evento.
            $table->string('type', 20);

            // Estado sugerido al aplicar el ítem (App\Enums\ToothEventState): las condiciones nacen
            // 'existente' (hallazgo presente), los procedimientos 'planificado' (propuesta del plan).
            // Es solo un default de captura; la verdad del estado la deriva el log de eventos.
            $table->string('default_state', 20);

            // CDT opcional (no dependemos de CDT); vacío por defecto.
            $table->string('cdt_code', 10)->nullable();

            // El ítem sigue en uso. No se borra catálogo con historial: se desactiva (is_active=false).
            $table->boolean('is_active')->default(true);

            // Orden de presentación en la paleta del odontograma (menor primero).
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['type', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dental_catalog_items');
    }
};
