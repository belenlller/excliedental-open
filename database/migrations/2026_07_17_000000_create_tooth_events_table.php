<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Odontograma append-only ("corazón del producto").
 *
 * `tooth_events` es un LOG inmutable de eventos por pieza: el odontograma vigente NO se
 * almacena, se DERIVA del último evento por (pieza, superficie) — mismo patrón de "estado
 * derivado, nunca cacheado" que rige el cobro. Notación canónica FDI en datos (`tooth_fdi`);
 * el render FDI/Universal/Palmer es cosmético (white label). Soporta dentición mixta
 * (cuadrantes 5-8) y supernumerarios (ligados a la pieza vecina).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tooth_events', function (Blueprint $table) {
            $table->id();
            // Datos clínicos del paciente: cascade clínicamente sensato (como patient_allergies).
            // audit_log sobrevive aparte; este log de odontograma pertenece al expediente vivo.
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();

            // Notación FDI canónica (11-48 permanentes, 51-85 temporales). Rango validado en
            // el modelo (ToothEvent::assertValidFdi) — supernumerarios usan códigos altos.
            $table->unsignedSmallInteger('tooth_fdi');

            // Superficie O/M/D/V/L/I; null = evento sobre toda la pieza (extracción, ausencia).
            $table->string('surface', 1)->nullable();

            // condicion | procedimiento (App\Enums\ToothEventType).
            $table->string('type', 20);

            // Clave del catálogo dental propio (condiciones/procedimientos). La FK al catálogo
            // se añade cuando ese catálogo exista (siguiente rebanada del odontograma); hoy es la clave.
            $table->string('catalog_code', 60);

            // CDT opcional y vacío por defecto (no dependemos de CDT).
            $table->string('cdt_code', 10)->nullable();

            // existente | planificado | completado (App\Enums\ToothEventState).
            $table->string('state', 20);

            // Prestador que registra el evento; nullOnDelete para no romper el histórico clínico.
            $table->foreignId('provider_id')->nullable()->constrained('users')->nullOnDelete();

            // Supernumerario: pieza extra ligada a la vecina.
            $table->boolean('is_supernumerary')->default(false);
            $table->unsignedSmallInteger('neighbor_tooth_fdi')->nullable();

            $table->text('notes')->nullable();

            // Fecha clínica del evento (puede diferir de created_at en captura diferida).
            $table->timestamp('performed_at');

            $table->timestamps();

            // La derivación consulta por paciente y pieza ordenando por fecha del evento.
            $table->index(['patient_id', 'tooth_fdi', 'performed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tooth_events');
    }
};
