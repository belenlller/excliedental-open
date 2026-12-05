<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientAntecedent;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Minimización (LFPDPPP 2025 + NOM-024 confidencialidad): el chat «El Residente»
 * manda al proveedor de IA solo sexo, edad y datos clínicos del paciente. Se usa el GeminiClient
 * real con Http::fake(), así lo que se revisa es el cuerpo HTTP que saldría al proveedor (prompt de
 * usuario + system prompt), no una llamada intermedia. Paciente demo ficticio, sin PHI real.
 */
class ResidentChatPhiMinimizationTest extends TestCase
{
    use RefreshDatabase;

    private const CURP = 'FIZU900101MCHCNL09';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AiModelsSeeder::class);
        // El Residente solo responde con su interruptor encendido (Configuración del sistema).
        \App\Models\Setting::set('residente_ia_enabled', true);
        config([
            'services.gemini.api_key' => 'clave-de-prueba',
            'services.gemini.base_url' => 'https://gemini.invalid/v1beta',
        ]);
        $this->mock(AiCreditService::class, function ($m) {
            $m->shouldReceive('hasBalance')->andReturnTrue();
            $m->shouldReceive('chargeUsage');
            $m->shouldReceive('balance')->andReturn(100.0);
        });
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Resumen clínico demo.']]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ])]);
    }

    /** Paciente demo con TODOS los identificadores directos llenos, para que su ausencia pruebe algo. */
    private function studyOfIdentifiedPatient(User $medico, Branch $branch): Study
    {
        $patient = Patient::create([
            'first_name' => 'Zuleima',
            'paternal_last_name' => 'Ficticio',
            'maternal_last_name' => 'Inventada',
            'curp' => self::CURP,
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'civil_status' => 'Casada',
            'occupation' => 'Docente',
            'phone_primary' => '5550001234',
            'phone_secondary' => '5550005678',
            'email' => 'zuleima.ficticio@correo.invalid',
            'address' => 'Calle Imaginaria 742',
            'municipality' => 'MUNICIPIO DEMO',
            'state' => 'ESTADO DEMO',
        ]);
        PatientAllergy::create(['patient_id' => $patient->id, 'substance' => 'Penicilina', 'severity' => 'grave']);
        PatientAntecedent::create(['patient_id' => $patient->id, 'type' => 'patologico', 'description' => 'Diabetes tipo 2']);

        $type = StudyType::create([
            'modality_id' => Modality::create(['name' => 'Dental'])->id,
            'name' => 'Radiografía periapical',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => Payer::create(['name' => 'Particular Demo'])->id,
            'radiologist_id' => $medico->id,
            'study_date' => now(),
            'status' => StudyStatus::AGENDADO,
        ]);
        $study->studyTypes()->attach($type->id);

        return $study;
    }

    /** Texto completo (prompt de usuario + system prompt) de la única petición enviada a Gemini. */
    private function textSentToAi(): string
    {
        Http::assertSentCount(1);
        $sent = Http::recorded()->first()[0];
        $this->assertInstanceOf(Request::class, $sent);

        return json_encode($sent->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function test_el_prompt_del_residente_no_lleva_identificadores_directos_del_paciente(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true, 'branch_id' => $branch->id]);
        $study = $this->studyOfIdentifiedPatient($medico, $branch);

        $this->actingAs($medico)->postJson('/interpretations/resident-chat', [
            'study_id' => $study->id, 'message' => '¿Qué alergias tiene el paciente?',
        ])->assertOk()->assertJson(['reply' => 'Resumen clínico demo.']);

        $sent = $this->textSentToAi();

        foreach ([
            'nombre' => 'Zuleima',
            'apellido paterno' => 'Ficticio',
            'apellido materno' => 'Inventada',
            'CURP' => self::CURP,
            'etiqueta CURP' => 'CURP',
            'estado civil' => 'Casada',
            'ocupación' => 'Docente',
            'teléfono' => '5550001234',
            'teléfono 2' => '5550005678',
            'correo' => 'zuleima.ficticio@correo.invalid',
            'domicilio' => 'Calle Imaginaria',
        ] as $campo => $valor) {
            $this->assertStringNotContainsStringIgnoringCase($valor, $sent, "El prompt a la IA filtra el {$campo} del paciente.");
        }

        // El contexto clínico sí llega: sin esto, un prompt vacío pasaría el test.
        $age = Carbon::parse('1990-01-01')->age;
        $this->assertStringContainsString("Paciente: F, {$age} años", $sent);
        $this->assertStringContainsString('Penicilina (grave)', $sent);
        $this->assertStringContainsString('Diabetes tipo 2', $sent);
        $this->assertStringContainsString("Folio #{$study->id} [ESTE ES EL PROCEDIMIENTO ABIERTO AHORA]", $sent);
        $this->assertStringContainsString('¿Qué alergias tiene el paciente?', $sent);
    }
}
