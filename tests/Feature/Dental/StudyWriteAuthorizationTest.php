<?php

namespace Tests\Feature\Dental;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyDiagnosis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * IDOR de escritura sobre el procedimiento troncal: las escrituras clínicas de
 * ProcedureClinicalController consultan StudyPolicy (unidad / médico asignado),
 * no solo el gate de rol de la ruta. El usuario «ajeno» se elige para que SÍ pase
 * el gate de rol de cada ruta (ADMINISTRATIVO: editar + eliminar; CIRUJANO: nota
 * clínica), así el 403 solo puede venir de la policy. Demo sin PHI: paciente ficticio.
 */
class StudyWriteAuthorizationTest extends TestCase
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

    /** [método, ruta, rol que pasa el gate de la ruta]; {s} = estudio, {d} = diagnóstico, {m} = renglón del kárdex. */
    private function routes(): array
    {
        $adm = UserRole::ADMINISTRATIVO;
        $qx = UserRole::CIRUJANO;

        return [
            ['put', '/studies/{s}/anesthesia', $adm],
            ['put', '/studies/{s}/admission', $adm],
            ['put', '/studies/{s}/checklist', $adm],
            ['post', '/studies/{s}/consents', $adm],
            ['post', '/studies/{s}/nursing', $adm],
            ['put', '/studies/{s}/materials', $adm],
            ['put', '/studies/{s}/surgical-note', $qx],
            ['post', '/studies/{s}/diagnoses', $adm],
            ['delete', '/diagnoses/{d}', $adm],
            ['post', '/studies/{s}/bed', $adm],
            ['delete', '/studies/{s}/bed', $adm],
            ['post', '/studies/{s}/clinical-note', $qx],
            ['put', '/studies/{s}/prescription', $qx],
            ['put', '/studies/{s}/kardex', $adm],
            ['post', '/studies/{s}/kardex/med', $adm],
            ['post', '/kardex-meds/{m}/toggle', $adm],
            ['delete', '/kardex-meds/{m}', $adm],
        ];
    }

    public function test_ninguna_escritura_clinica_alcanza_un_estudio_de_otra_unidad(): void
    {
        Setting::set('expediente_qx_enabled', true);
        $study = $this->study();
        $diagnosis = StudyDiagnosis::create(['study_id' => $study->id, 'cie_title' => 'Caries de la dentina']);
        $kardex = NursingKardex::create(['study_id' => $study->id, 'patient_id' => $study->patient_id]);
        $med = NursingKardexMed::create(['nursing_kardex_id' => $kardex->id, 'medication' => 'Paracetamol']);
        $otra = Branch::create(['name' => 'Otra Unidad']);

        foreach ($this->routes() as [$method, $uri, $role]) {
            $uri = strtr($uri, ['{s}' => $study->id, '{d}' => $diagnosis->id, '{m}' => $med->id]);
            $this->actingAs($this->user($role, $otra->id))
                ->{$method}($uri, [])
                ->assertForbidden();
        }

        // Nada se escribió ni se borró en el estudio ajeno.
        $this->assertDatabaseHas('study_diagnoses', ['id' => $diagnosis->id]);
        $this->assertSame(1, StudyDiagnosis::count());
        $this->assertFalse((bool) $med->fresh()->suspended);
        $this->assertSame(0, \App\Models\ConsentForm::count());
        $this->assertSame(0, \App\Models\ClinicalNote::count());
    }

    public function test_la_misma_unidad_sigue_pasando_la_policy(): void
    {
        Setting::set('expediente_qx_enabled', true);
        $study = $this->study();
        $diagnosis = StudyDiagnosis::create(['study_id' => $study->id, 'cie_title' => 'Caries de la dentina']);
        $kardex = NursingKardex::create(['study_id' => $study->id, 'patient_id' => $study->patient_id]);
        $med = NursingKardexMed::create(['nursing_kardex_id' => $kardex->id, 'medication' => 'Paracetamol']);

        foreach ($this->routes() as [$method, $uri, $role]) {
            $uri = strtr($uri, ['{s}' => $study->id, '{d}' => $diagnosis->id, '{m}' => $med->id]);
            $status = $this->actingAs($this->user($role, $study->branch_id))
                ->{$method}($uri, [])
                ->getStatusCode();
            // Payload vacío: validación o éxito (302); nunca 403 por la policy ni 500.
            $this->assertNotSame(403, $status, "{$method} {$uri} ({$role->value})");
            $this->assertLessThan(500, $status, "{$method} {$uri} ({$role->value})");
        }

        // Las escrituras por ID del hijo sí surtieron efecto (toggle antes que destroy).
        $this->assertSame(0, StudyDiagnosis::count());
        $this->assertSame(0, NursingKardexMed::count());
    }
}
