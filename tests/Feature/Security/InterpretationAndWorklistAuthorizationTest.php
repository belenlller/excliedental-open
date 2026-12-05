<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\ResidentChatService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * IDOR de escritura sobre el procedimiento: guardar/aprobar interpretación, abrir y
 * cancelar el estudio consultan StudyPolicy::view; el alta en la lista de trabajo consulta
 * StudyPolicy::create (unidad del request). Los usuarios elegidos pasan el gate de rol de la
 * ruta, así el 403 solo puede venir de la policy. También el chat «El Residente» (manda a la IA
 * el histórico del paciente) y la calificación del maestro (puede escribir la OFICIAL v2). Demo sin PHI.
 */
class InterpretationAndWorklistAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private StudyType $studyType;

    private Payer $payer;

    protected function setUp(): void
    {
        parent::setUp();
        $modality = Modality::create(['name' => 'Dental']);
        $this->studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Radiografía periapical']);
        $this->payer = Payer::create(['name' => 'Particular Demo']);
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

    private function study(Branch $branch, array $extra = []): Study
    {
        return Study::create($extra + [
            'patient_id' => $this->patient()->id,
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

    private function draft(Study $study, User $author): Interpretation
    {
        return Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id,
            'user_id' => $author->id, 'kind' => 'oficial', 'text' => 'Borrador demo.',
            'is_current' => true, 'version' => 1, 'status' => 9,
        ]);
    }

    public function test_medico_de_otra_unidad_no_guarda_ni_aprueba_interpretacion(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $propio = $this->user(UserRole::MEDICO, $branch->id);
        $study = $this->study($branch, ['radiologist_id' => $propio->id]);
        $draft = $this->draft($study, $propio);
        $ajeno = $this->user(UserRole::MEDICO, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)->post('/interpretations', [
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Texto ajeno',
        ])->assertForbidden();
        $this->assertSame(1, Interpretation::count());
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);

        $this->actingAs($ajeno)->post("/interpretations/{$draft->id}/approve")->assertForbidden();
        $fresh = $draft->fresh();
        $this->assertSame(9, (int) $fresh->status);
        $this->assertNull($fresh->approved_by);
    }

    public function test_medico_asignado_guarda_y_aprueba_interpretacion(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $propio = $this->user(UserRole::MEDICO, $branch->id);
        $study = $this->study($branch, ['radiologist_id' => $propio->id]);

        $this->actingAs($propio)->post('/interpretations', [
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Sin hallazgos.',
        ])->assertRedirect();
        $interp = Interpretation::where('study_id', $study->id)->sole();

        $this->actingAs($propio)->post("/interpretations/{$interp->id}/approve")->assertRedirect();
        $this->assertSame(11, (int) $interp->fresh()->status);
        $this->assertSame(StudyStatus::APROBADO, $study->fresh()->status);
    }

    public function test_otra_unidad_no_abre_ni_cancela_el_estudio(): void
    {
        $study = $this->study(Branch::create(['name' => 'Unidad Demo']));
        $otra = Branch::create(['name' => 'Otra Unidad']);

        $this->actingAs($this->user(UserRole::MEDICO, $otra->id))
            ->post("/studies/{$study->id}/open")->assertForbidden();
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);

        $this->actingAs($this->user(UserRole::RECEPCION, $otra->id))
            ->post("/studies/{$study->id}/cancel", ['cancel_reason' => 'Motivo demo'])->assertForbidden();
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);
        $this->assertFalse(AuditLog::where('action', 'STUDY_CANCELLED')->exists());
    }

    public function test_misma_unidad_abre_y_cancela_el_estudio(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $medico = $this->user(UserRole::MEDICO, $branch->id);
        $study = $this->study($branch, ['radiologist_id' => $medico->id]);

        $this->actingAs($medico)->post("/studies/{$study->id}/open")->assertNoContent();
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);

        $this->actingAs($this->user(UserRole::RECEPCION, $branch->id))
            ->post("/studies/{$study->id}/cancel", ['cancel_reason' => 'Motivo demo'])->assertRedirect();
        $this->assertSame(StudyStatus::CANCELADO, $study->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'STUDY_CANCELLED')->where('study_id', $study->id)->exists());
    }

    public function test_recepcion_no_da_de_alta_un_estudio_en_otra_unidad(): void
    {
        $propia = Branch::create(['name' => 'Unidad Demo']);
        $otra = Branch::create(['name' => 'Otra Unidad']);
        $patient = $this->patient();

        $this->actingAs($this->user(UserRole::RECEPCION, $propia->id))->post('/studies', [
            'patient_id' => $patient->id, 'branch_id' => $otra->id, 'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id], 'doctor_id' => null,
        ])->assertForbidden();

        $this->assertSame(0, Study::count());
    }

    public function test_recepcion_da_de_alta_un_estudio_en_su_unidad(): void
    {
        $propia = Branch::create(['name' => 'Unidad Demo']);
        $patient = $this->patient();

        $this->actingAs($this->user(UserRole::RECEPCION, $propia->id))->post('/studies', [
            'patient_id' => $patient->id, 'branch_id' => $propia->id, 'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id], 'doctor_id' => null,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Study::where('branch_id', $propia->id)->where('patient_id', $patient->id)->count());
    }

    private function practice(Study $study, User $author): Interpretation
    {
        return Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id,
            'user_id' => $author->id, 'kind' => 'practica', 'text' => 'Práctica demo.',
            'is_current' => true, 'version' => 1, 'status' => 9,
        ]);
    }

    /** El monedero IA con saldo, para que el 403/200 lo decida el controlador y no el middleware. */
    private function aiWithBalance(): void
    {
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturnTrue());
    }

    public function test_medico_de_otra_unidad_no_consulta_al_residente_ia_sobre_el_estudio(): void
    {
        $study = $this->study(Branch::create(['name' => 'Unidad Demo']));
        $ajeno = $this->user(UserRole::MEDICO, Branch::create(['name' => 'Otra Unidad'])->id);
        $this->aiWithBalance();
        $this->mock(ResidentChatService::class, fn ($m) => $m->shouldNotReceive('reply'));
        \App\Models\Setting::set('residente_ia_enabled', true);

        $this->actingAs($ajeno)->postJson('/interpretations/resident-chat', [
            'study_id' => $study->id, 'message' => '¿Antecedentes?',
        ])->assertForbidden();
    }

    public function test_medico_asignado_consulta_al_residente_ia(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $medico = $this->user(UserRole::MEDICO, $branch->id);
        $study = $this->study($branch, ['radiologist_id' => $medico->id]);
        $this->aiWithBalance();
        \App\Models\Setting::set('residente_ia_enabled', true);
        $this->mock(ResidentChatService::class, fn ($m) => $m->shouldReceive('reply')->once()
            // El último argumento es quien pregunta: el servicio filtra con sus permisos el contexto.
            ->with(Mockery::on(fn ($s) => $s->id === $study->id), Mockery::any(), Mockery::any(), Mockery::any(), Mockery::any(),
                Mockery::on(fn ($u) => $u?->id === $medico->id))
            ->andReturn(['reply' => 'Respuesta demo.']));

        $this->actingAs($medico)->postJson('/interpretations/resident-chat', [
            'study_id' => $study->id, 'message' => '¿Antecedentes?',
        ])->assertOk()->assertJson(['reply' => 'Respuesta demo.']);
    }

    public function test_maestro_de_otra_unidad_no_califica_ni_reescribe_la_oficial(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch, ['status' => StudyStatus::EN_PROCESO]);
        $practice = $this->practice($study, $this->user(UserRole::RADIOLOGO_RESIDENTE, $branch->id));
        $ajeno = $this->user(UserRole::RADIOLOGO_MAESTRO, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)->post("/interpretations/{$practice->id}/grade", [
            'grade' => 40, 'corrected_text' => 'Texto ajeno.',
        ])->assertForbidden();

        $this->assertNull($practice->fresh()->reviewed_by);
        $this->assertSame(0, Interpretation::where('kind', 'oficial')->count());
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);
    }

    public function test_maestro_de_la_misma_unidad_califica(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch, ['status' => StudyStatus::EN_PROCESO]);
        $practice = $this->practice($study, $this->user(UserRole::RADIOLOGO_RESIDENTE, $branch->id));
        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO, $branch->id);

        $this->actingAs($maestro)->post("/interpretations/{$practice->id}/grade", ['grade' => 90])
            ->assertSessionHasNoErrors()->assertStatus(302);

        $this->assertSame($maestro->id, $practice->fresh()->reviewed_by);
    }

    /** Payload de recepción (PUT /studies/{id}); doctor/técnico/médico van explícitos en null. */
    private function receptionPayload(Study $study): array
    {
        return [
            'patient_id' => $study->patient_id, 'payer_id' => $this->payer->id,
            'doctor_id' => null, 'technician_id' => null, 'radiologist_id' => null,
            'study_date' => now()->toDateTimeString(), 'study_type_ids' => [$this->studyType->id],
            'notes' => 'Nota ajena.',
        ];
    }

    public function test_recepcion_de_otra_unidad_no_edita_ni_recibe_el_estudio(): void
    {
        $study = $this->study(Branch::create(['name' => 'Unidad Demo']));
        $ajena = $this->user(UserRole::RECEPCION, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajena)->put("/studies/{$study->id}", $this->receptionPayload($study))->assertForbidden();

        $fresh = $study->fresh();
        $this->assertSame(StudyStatus::AGENDADO, $fresh->status);
        $this->assertNull($fresh->notes);
        $this->assertSame(0, $fresh->studyTypes()->count());
        $this->assertFalse(AuditLog::where('action', 'STUDY_RECEPTION_SAVE')->exists());
    }

    public function test_recepcion_de_la_misma_unidad_recibe_al_paciente(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch);

        $this->actingAs($this->user(UserRole::RECEPCION, $branch->id))
            ->put("/studies/{$study->id}", $this->receptionPayload($study))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'STUDY_RECEPTION_SAVE')->where('study_id', $study->id)->exists());
    }

    public function test_recepcion_de_otra_unidad_no_entrega_resultados(): void
    {
        $study = $this->study(Branch::create(['name' => 'Unidad Demo']), ['status' => StudyStatus::APROBADO]);
        $ajena = $this->user(UserRole::RECEPCION, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajena)->post("/studies/{$study->id}/deliver", [
            'delivered_to' => 'Tercero ajeno', 'channel' => 'persona',
        ])->assertForbidden();

        $fresh = $study->fresh();
        $this->assertSame(StudyStatus::APROBADO, $fresh->status);
        $this->assertNull($fresh->delivered_to);
        $this->assertFalse(AuditLog::where('action', 'STUDY_DELIVER')->exists());
    }

    public function test_recepcion_de_la_misma_unidad_entrega_resultados(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch, ['status' => StudyStatus::APROBADO]);

        $this->actingAs($this->user(UserRole::RECEPCION, $branch->id))->post("/studies/{$study->id}/deliver", [
            'delivered_to' => 'Paciente demo', 'channel' => 'persona',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(StudyStatus::ENTREGADO, $study->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'STUDY_DELIVER')->where('study_id', $study->id)->exists());
    }
}
