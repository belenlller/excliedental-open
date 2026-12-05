<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lista de trabajo: las claves `nullable` (paciente, doctor, técnico, médico) pueden venir
 * omitidas en el request. `validated()` no las incluye y antes se leían sin respaldo
 * («Undefined array key» → 500). En la edición, omitir la clave conserva la asignación
 * y mandarla en null la limpia. Demo sin PHI.
 */
class WorklistOptionalKeysTest extends TestCase
{
    use RefreshDatabase;

    private StudyType $studyType;

    private Payer $payer;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $modality = Modality::create(['name' => 'Dental']);
        $this->studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Radiografía periapical']);
        $this->payer = Payer::create(['name' => 'Particular Demo']);
        $this->branch = Branch::create(['name' => 'Unidad Demo']);
    }

    private function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Demo', 'paternal_last_name' => 'Ficticio', 'birth_date' => '1990-01-01',
            'gender' => 'F', 'municipality' => 'CHIHUAHUA', 'state' => 'CHIHUAHUA', 'phone_primary' => '5550000000',
        ]);
    }

    private function reception(): User
    {
        return User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => $this->branch->id]);
    }

    public function test_alta_con_paciente_existente_sin_doctor_id(): void
    {
        $patient = $this->patient();

        $this->actingAs($this->reception())->post('/studies', [
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $study = Study::where('patient_id', $patient->id)->sole();
        $this->assertNull($study->doctor_id);
    }

    public function test_alta_de_paciente_nuevo_sin_patient_id_ni_doctor_id(): void
    {
        $this->actingAs($this->reception())->post('/studies', [
            'first_name' => 'Nuevo', 'paternal_last_name' => 'Demo', 'gender' => 'M', 'birth_date' => '1985-05-05',
            'phone_primary' => '5550000001', 'state' => 'CHIHUAHUA', 'municipality' => 'CHIHUAHUA',
            'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $patient = Patient::where('first_name', 'Nuevo')->sole();
        $this->assertSame(1, Study::where('patient_id', $patient->id)->count());
    }

    public function test_alta_de_paciente_nuevo_sin_estado_ni_municipio_da_error_de_validacion_y_no_escribe(): void
    {
        // `patients.state` y `patients.municipality` son NOT NULL: antes la validación los dejaba pasar
        // en null y el INSERT abortaba el alta («Integrity constraint violation»). Ahora es un 422 limpio.
        $this->actingAs($this->reception())->post('/studies', [
            'first_name' => 'SinDomicilio', 'paternal_last_name' => 'Demo', 'gender' => 'M', 'birth_date' => '1985-05-05',
            'phone_primary' => '5550000002', 'state' => null,
            'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasErrors([
            'state' => 'El estado es obligatorio para dar de alta un paciente nuevo.',
            'municipality' => 'El municipio es obligatorio para dar de alta un paciente nuevo.',
        ]);

        $this->assertSame(0, Patient::where('first_name', 'SinDomicilio')->count());
        $this->assertSame(0, Study::count());
    }

    public function test_alta_con_paciente_existente_no_exige_estado_ni_municipio(): void
    {
        $patient = $this->patient();

        $this->actingAs($this->reception())->post('/studies', [
            'patient_id' => $patient->id, 'state' => null, 'municipality' => null,
            'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, Study::where('patient_id', $patient->id)->count());
    }

    public function test_edicion_sin_claves_de_asignacion_las_conserva_y_en_null_las_limpia(): void
    {
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true, 'branch_id' => $this->branch->id]);
        $study = Study::create([
            'patient_id' => $this->patient()->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => now(), 'status' => StudyStatus::AGENDADO, 'radiologist_id' => $medico->id,
        ]);
        $payload = [
            'patient_id' => $study->patient_id, 'payer_id' => $this->payer->id,
            'study_date' => now()->toDateTimeString(), 'study_type_ids' => [$this->studyType->id],
        ];
        $recepcion = $this->reception();

        $this->actingAs($recepcion)->put("/studies/{$study->id}", $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($medico->id, $study->fresh()->radiologist_id);

        $this->actingAs($recepcion)->put("/studies/{$study->id}", $payload + ['radiologist_id' => null])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($study->fresh()->radiologist_id);
    }
}
