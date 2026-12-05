<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Portal público de resultados por magic-link opaco.
 *
 * Cubre el contrato de aceptación del portal:
 *  - token válido sirve el resultado aprobado (sin sesión),
 *  - `used_at` se escribe al primer consumo (un solo uso),
 *  - token usado / expirado / inexistente / sin reporte devuelven la MISMA respuesta neutra (404),
 *  - el acceso a PHI queda en audit_log.
 */
class ResultPortalTest extends TestCase
{
    use RefreshDatabase;

    /** Crea un estudio con interpretación aprobada vigente y devuelve [study, interpretation]. */
    private function approvedStudy(): array
    {
        $modality = Modality::create(['name' => 'Dental']);
        $studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Radiografía periapical']);
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $payer = Payer::create(['name' => 'Particular '.fake()->unique()->numberBetween(1, 9999)]);
        $patient = Patient::create([
            'first_name' => 'Pía',
            'paternal_last_name' => 'Hernández',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
        $interpretation = Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $studyType->id,
            'text' => 'Sin hallazgos patológicos en la pieza evaluada.',
            'impresion' => 'Estudio dentro de límites normales.',
            'is_current' => true,
            'version' => 1,
            'status' => 11, // Aprobado
            'approved_at' => now(),
        ]);

        return [$study, $interpretation];
    }

    public function test_token_valido_sirve_el_resultado_sin_sesion(): void
    {
        [$study] = $this->approvedStudy();
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/{$token->token}")
            ->assertOk()
            ->assertSee('Sin hallazgos patológicos', false)
            ->assertSee('Pía Hernández', false);
    }

    public function test_primer_consumo_marca_used_at_y_registra_auditoria(): void
    {
        [$study] = $this->approvedStudy();
        $token = ResultToken::issueFor($study);

        $this->assertNull($token->fresh()->used_at);

        $this->get("/resultados/{$token->token}")->assertOk();

        $this->assertNotNull($token->fresh()->used_at, 'used_at debe escribirse al primer consumo');
        $this->assertDatabaseHas('audit_log', [
            'action' => 'RESULT_PORTAL_VIEW',
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'user_id' => null,
        ]);
    }

    public function test_token_ya_usado_es_rechazado_neutralmente(): void
    {
        [$study] = $this->approvedStudy();
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/{$token->token}")->assertOk();

        // Segundo consumo: mismo token, ahora inválido.
        $this->get("/resultados/{$token->token}")
            ->assertNotFound()
            ->assertSee('Enlace no disponible', false)
            ->assertDontSee('Sin hallazgos', false);
    }

    public function test_token_expirado_es_rechazado(): void
    {
        [$study] = $this->approvedStudy();
        $token = ResultToken::create([
            'study_id' => $study->id,
            'token' => \Illuminate\Support\Str::random(40),
            'expires_at' => now()->subHour(),
        ]);

        $this->get("/resultados/{$token->token}")
            ->assertNotFound()
            ->assertSee('Enlace no disponible', false);

        // Un token expirado NO debe quedar marcado como usado.
        $this->assertNull($token->fresh()->used_at);
    }

    public function test_token_inexistente_devuelve_la_misma_respuesta_neutra(): void
    {
        $this->get('/resultados/'.\Illuminate\Support\Str::random(40))
            ->assertNotFound()
            ->assertSee('Enlace no disponible', false);
    }

    public function test_estudio_sin_reporte_aprobado_no_expone_nada(): void
    {
        [$study, $interpretation] = $this->approvedStudy();
        $interpretation->update(['status' => 9]); // En revisión, no aprobado
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/{$token->token}")
            ->assertNotFound()
            ->assertSee('Enlace no disponible', false);
    }
}
