<?php

namespace Tests\Feature\Security;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClinicalFile;
use App\Models\ClinicalNote;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * IDOR de escritura en el expediente (hijos del procedimiento): crear/editar nota,
 * finalizar nota (sello NOM-004) y subir adjunto consultan PatientPolicy::view (como show y la
 * descarga) y, si ligan un procedimiento, StudyPolicy::view; además el procedimiento ligado
 * debe ser del mismo paciente. Los usuarios elegidos pasan el gate de rol de la ruta, así el
 * 403 solo puede venir de la policy. Demo sin PHI.
 */
class ExpedienteWriteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Payer $payer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->payer = Payer::create(['name' => 'Particular Demo']);
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
    }

    private function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Demo',
            'paternal_last_name' => 'Ficticio',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
    }

    private function study(Patient $patient, Branch $branch, array $extra = []): Study
    {
        return Study::create($extra + [
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => now(),
            'status' => StudyStatus::AGENDADO,
        ]);
    }

    private function user(UserRole $role, int $branchId): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branchId]);
    }

    private function note(Patient $patient, User $author, ?Study $study = null): ClinicalNote
    {
        return $patient->clinicalNotes()->create([
            'study_id' => $study?->id, 'user_id' => $author->id, 'type' => array_key_first(ClinicalNote::TYPES),
            'content' => 'Borrador demo.', 'note_group' => 'demo-group', 'is_current' => true, 'version' => 1,
        ]);
    }

    public function test_medico_no_asignado_no_escribe_ni_finaliza_notas_del_expediente(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $propio = $this->user(UserRole::MEDICO, $branch->id);
        $patient = $this->patient();
        $study = $this->study($patient, $branch, ['radiologist_id' => $propio->id]);
        $draft = $this->note($patient, $propio, $study);
        $ajeno = $this->user(UserRole::MEDICO, $branch->id);

        $this->actingAs($ajeno)->post("/patients/{$patient->id}/notes", [
            'type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Texto ajeno',
        ])->assertForbidden();
        $this->actingAs($ajeno)->post("/patients/{$patient->id}/notes", [
            'type' => $draft->type, 'content' => 'Edición ajena', 'note_id' => $draft->id,
        ])->assertForbidden();
        $this->actingAs($ajeno)->post("/clinical-notes/{$draft->id}/finalize")->assertForbidden();

        $this->assertSame(1, ClinicalNote::count());
        $fresh = $draft->fresh();
        $this->assertSame('Borrador demo.', $fresh->content);
        $this->assertNull($fresh->finalized_at);
        $this->assertSame(0, AuditLog::whereIn('action', ['NOTE_CREATE', 'NOTE_UPDATE_DRAFT', 'NOTE_FINALIZE'])->count());
    }

    public function test_medico_asignado_escribe_y_finaliza_su_nota(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $propio = $this->user(UserRole::MEDICO, $branch->id);
        $patient = $this->patient();
        $study = $this->study($patient, $branch, ['radiologist_id' => $propio->id]);

        $this->actingAs($propio)->post("/patients/{$patient->id}/notes", [
            'type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Sin hallazgos.', 'study_id' => $study->id,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $note = ClinicalNote::sole();
        $this->assertSame($study->id, $note->study_id);

        $this->actingAs($propio)->post("/clinical-notes/{$note->id}/finalize")->assertSessionHasNoErrors();
        $this->assertNotNull($note->fresh()->finalized_at);
        $this->assertSame(1, AuditLog::where('action', 'NOTE_FINALIZE')->count());
    }

    public function test_cirujano_de_otra_unidad_no_finaliza_nota_ligada_a_procedimiento_ajeno(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $propio = $this->user(UserRole::MEDICO, $branch->id);
        $patient = $this->patient();
        $draft = $this->note($patient, $propio, $this->study($patient, $branch, ['radiologist_id' => $propio->id]));
        // CIRUJANO pasa escribir-nota-clinica y PatientPolicy (ver-pacientes); el 403 viene del
        // candado por unidad del procedimiento ligado.
        $cirujano = $this->user(UserRole::CIRUJANO, Branch::create(['name' => 'Otra Unidad'])->id);
        $this->assertFalse($cirujano->seesAllBranches());
        $this->assertTrue($cirujano->can('view', $patient));

        $this->actingAs($cirujano)->post("/clinical-notes/{$draft->id}/finalize")->assertForbidden();
        $this->assertNull($draft->fresh()->finalized_at);
    }

    public function test_nota_no_se_liga_a_procedimiento_de_otro_paciente(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $propio = $this->user(UserRole::MEDICO, $branch->id);
        $patient = $this->patient();
        $this->study($patient, $branch, ['radiologist_id' => $propio->id]);
        $otroPaciente = $this->patient();
        $ajeno = $this->study($otroPaciente, $branch, ['radiologist_id' => $propio->id]);

        $this->actingAs($propio)->post("/patients/{$patient->id}/notes", [
            'type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Cruce', 'study_id' => $ajeno->id,
        ])->assertSessionHasErrors('study_id');
        $this->assertSame(0, ClinicalNote::count());
    }

    public function test_recepcion_no_sube_adjunto_ligado_a_procedimiento_de_otra_unidad(): void
    {
        $patient = $this->patient();
        $otra = Branch::create(['name' => 'Otra Unidad']);
        $ajeno = $this->study($patient, $otra);
        $recepcion = $this->user(UserRole::RECEPCION, Branch::create(['name' => 'Unidad Demo'])->id);

        $this->actingAs($recepcion)->post("/patients/{$patient->id}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Rx demo', 'study_id' => $ajeno->id,
            'file' => UploadedFile::fake()->create('demo.pdf', 10, 'application/pdf'),
        ])->assertForbidden();
        $this->assertSame(0, ClinicalFile::count());
        $this->assertSame(0, AuditLog::where('action', 'CLINICAL_FILE_UPLOAD')->count());

        // Sin procedimiento ligado, recepción sí opera el expediente (PatientPolicy: ver-pacientes).
        $this->actingAs($recepcion)->post("/patients/{$patient->id}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Rx demo',
            'file' => UploadedFile::fake()->create('demo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, ClinicalFile::count());
    }
}
