<?php

namespace Tests\Feature\Dental;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ConsentForm;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Historia clínica bucal: firma del paciente por cita
 * (NOM-013-SSA2-2015 9.2.2.9) como tipo de consentimiento ligado al estudio/cita.
 * Cierra de paso el IDOR de escritura: alta y firma de consentimientos consultan
 * StudyPolicy (unidad / médico asignado), no solo el gate de rol `can:editar`.
 * Demo sin PHI: paciente ficticio.
 */
class VisitSignatureConsentTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, ?int $branchId): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branchId]);
    }

    private function study(): Study
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $payer = Payer::create(['name' => 'Particular '.fake()->unique()->numberBetween(1, 9999)]);
        $patient = Patient::create([
            'first_name' => 'Demo',
            'paternal_last_name' => 'Ficticio',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);

        return Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
    }

    public function test_el_tipo_de_firma_por_cita_existe_y_cabe_en_la_columna(): void
    {
        $this->assertArrayHasKey('conformidad_cita_dental', ConsentForm::TYPES);
        foreach (array_keys(ConsentForm::TYPES) as $key) {
            $this->assertLessThanOrEqual(30, strlen($key), "type string(30): {$key}");
        }
    }

    public function test_misma_unidad_registra_y_firma_la_conformidad_de_la_cita(): void
    {
        $study = $this->study();
        $tecnico = $this->user(UserRole::TECNICO, $study->branch_id);

        $this->actingAs($tecnico)->post("/studies/{$study->id}/consents", [
            'type' => 'conformidad_cita_dental',
            'content' => 'El paciente manifiesta conformidad con la atención recibida en esta cita.',
        ])->assertRedirect();

        $consent = ConsentForm::where('study_id', $study->id)->sole();
        $this->assertSame('conformidad_cita_dental', $consent->type);
        $this->assertSame($study->patient_id, $consent->patient_id);
        $this->assertNull($consent->signed_at);

        $this->actingAs($tecnico)->post("/consents/{$consent->id}/sign", [
            'witness' => 'Testigo Uno',
            'witness2' => 'Testigo Dos',
        ])->assertRedirect();

        $this->assertNotNull($consent->fresh()->signed_at);
        $this->assertDatabaseHas('audit_log', ['action' => 'CONSENT_SIGNED', 'study_id' => $study->id]);
    }

    public function test_otra_unidad_no_puede_registrar_ni_firmar_consentimientos(): void
    {
        $study = $this->study();
        $otra = Branch::create(['name' => 'Otra Unidad']);
        $ajeno = $this->user(UserRole::TECNICO, $otra->id);

        $this->actingAs($ajeno)->post("/studies/{$study->id}/consents", [
            'type' => 'conformidad_cita_dental',
            'content' => 'Intento desde otra unidad.',
        ])->assertForbidden();
        $this->assertSame(0, ConsentForm::count());

        $consent = ConsentForm::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'type' => 'conformidad_cita_dental',
            'content' => 'Pendiente de firma.',
        ]);

        $this->actingAs($ajeno)->post("/consents/{$consent->id}/sign", [])->assertForbidden();
        $this->assertNull($consent->fresh()->signed_at);
    }
}
