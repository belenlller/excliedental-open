<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Minimización (LFPDPPP 2025 + NOM-024 confidencialidad): el informe de aseguradora y
 * el dictado de formularios ya no mandan al proveedor de IA el nombre, la fecha de nacimiento ni la
 * CURP del paciente. Mismo patrón que ResidentChatPhiMinimizationTest: GeminiClient real con
 * Http::fake(), así se revisa el cuerpo HTTP que saldría al proveedor. Paciente demo ficticio, sin PHI.
 */
class AiDictationPhiMinimizationTest extends TestCase
{
    use RefreshDatabase;

    private const CURP = 'FIZU900101MCHCNL09';

    private const EMAIL = 'zuleima.ficticio@correo.invalid';

    /** Respuesta que devolverá la IA falsa (texto JSON, como pide responseMimeType). */
    private array $aiJson = ['transcript' => 'Dictado demo.', 'fields' => []];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AiModelsSeeder::class);
        config([
            // Plantillas ficticias (el repositorio no trae formatos de aseguradoras).
            'services.insurance_templates.path' => base_path('tests/Fixtures/insurance-templates'),
            'services.gemini.api_key' => 'clave-de-prueba',
            'services.gemini.base_url' => 'https://gemini.invalid/v1beta',
        ]);
        $this->mock(AiCreditService::class, function ($m) {
            $m->shouldReceive('hasBalance')->andReturnTrue();
            $m->shouldReceive('chargeUsage')->andReturn(new AiUsageLog);
            $m->shouldReceive('balance')->andReturn(100.0);
        });
        Http::fake(fn () => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiJson, JSON_UNESCAPED_UNICODE)]]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ]));
    }

    private function medicoAndStudy(string $birthDate = '1990-01-01'): array
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true, 'branch_id' => $branch->id]);
        $patient = Patient::create([
            'first_name' => 'Zuleima',
            'paternal_last_name' => 'Ficticio',
            'maternal_last_name' => 'Inventada',
            'curp' => self::CURP,
            'birth_date' => $birthDate,
            'gender' => 'F',
            'phone_primary' => '5550001234',
            'email' => self::EMAIL,
            'municipality' => 'MUNICIPIO DEMO',
            'state' => 'ESTADO DEMO',
        ]);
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

        return [$medico, $study];
    }

    /** Todo el texto de la única petición a Gemini (prompt + system prompt), con las comillas tal cual. */
    private function textSentToAi(): string
    {
        Http::assertSentCount(1);
        $sent = Http::recorded()->first()[0];
        $this->assertInstanceOf(Request::class, $sent);

        $texts = [];
        $data = $sent->data();
        array_walk_recursive($data, function ($v, $k) use (&$texts) {
            if ($k === 'text' && is_string($v)) {
                $texts[] = $v;
            }
        });

        return implode("\n", $texts);
    }

    private function assertNoDirectIdentifiers(string $sent, string $birthDate = '1990-01-01'): void
    {
        $dob = Carbon::parse($birthDate);
        foreach ([
            'nombre' => 'Zuleima',
            'apellido paterno' => 'Ficticio',
            'apellido materno' => 'Inventada',
            'CURP' => self::CURP,
            'correo' => self::EMAIL,
            'teléfono' => '5550001234',
            'fecha de nacimiento (ISO)' => $dob->toDateString(),
            'fecha de nacimiento (DD/MM/AAAA)' => $dob->format('d/m/Y'),
            'fecha de nacimiento (DDMMAAAA)' => $dob->format('dmY'),
        ] as $campo => $valor) {
            $this->assertStringNotContainsStringIgnoringCase($valor, $sent, "El prompt a la IA filtra el {$campo} del paciente.");
        }
    }

    private function audio(): UploadedFile
    {
        return UploadedFile::fake()->create('dictado.ogg', 4, 'audio/ogg');
    }

    public function test_el_informe_de_aseguradora_no_manda_nombre_ni_fecha_de_nacimiento_y_el_servidor_pone_la_identidad_despues(): void
    {
        [$medico, $study] = $this->medicoAndStudy();
        // La IA «inventa» un nombre: el expediente debe mandar sobre lo que devuelva.
        $this->aiJson = ['transcript' => 'Dictado demo.', 'fields' => [
            'tratamiento' => 'Profilaxis dental',
            'paciente_nombre_completo' => 'Nombre Inventado Por La IA',
            // Pese a la clave, en el formato es el nombre del médico tratante, no del paciente.
            'paciente_apellido_paterno' => 'Tratante Demo Médico',
        ]];

        $response = $this->actingAs($medico)->post("/interpretations/{$study->id}/aseguradoras/dictate", [
            'audio' => $this->audio(),
            'aseguradora_key' => 'Ejemplo-D',
        ])->assertOk();

        $sent = $this->textSentToAi();
        $this->assertNoDirectIdentifiers($sent);
        $this->assertStringNotContainsString('paciente_nombre"', $sent);
        $this->assertStringNotContainsString('paciente_fecha_nacimiento', $sent);

        // Lo permitido sí viaja: sin esto, un prompt vacío pasaría el test.
        $age = Carbon::parse('1990-01-01')->age;
        $this->assertStringContainsString("\"paciente_edad\": {$age}", $sent);
        $this->assertStringContainsString('"paciente_sexo": "F"', $sent);
        $this->assertStringContainsString('"paciente_nombre_completo" (tipo:', $sent);

        // La identidad la pone el servidor DESPUÉS de la IA, desde el expediente, en el orden que
        // declara la plantilla (apellidos y nombre). La casilla del médico conserva lo que dictó la
        // IA: el apellido del paciente no va ahí.
        $response->assertJsonPath('fields.paciente_nombre_completo', 'Ficticio Inventada Zuleima')
            ->assertJsonPath('fields.paciente_apellido_paterno', 'Tratante Demo Médico')
            ->assertJsonPath('fields.tratamiento', 'Profilaxis dental')
            ->assertJsonPath('fields_filled', 3);
    }

    /**
     * Mapa de identidad por plantilla (`{clave}_identity.json`). `expected`:
     * campos del paciente que llena el servidor. `untouched`: campos con nombre parecido que NO son
     * del paciente (médico, ayudantes, fecha de inicio de síntomas) y deben quedar sin dato del paciente.
     */
    public static function plantillasConIdentidad(): array
    {
        return [
            'Ejemplo-A (nombre partido + fecha de nacimiento DDMMAAAA)' => ['Ejemplo-A', [
                'Apellido paterno' => 'Ficticio',
                'Apellido materno' => 'Inventada',
                'Nombres' => 'Zuleima',
                'Fecha de nacimiento' => '14031990',
            ], ['Nombre del médico', 'Domicilio', 'Teléfono']],
            'Ejemplo-B («Día» es fecha de inicio de síntomas; nombre del médico aparte)' => ['Ejemplo-B', [
                'Apellidos del paciente' => 'Ficticio Inventada',
                'Nombre del paciente' => 'Zuleima',
            ], ['Día', 'Apellidos y nombre del médico']],
            'Ejemplo-C («Datos del paciente» = nombre completo)' => ['Ejemplo-C', [
                'Datos del paciente' => 'Zuleima Ficticio Inventada',
            ], ['Nombre completo 2', 'Nombre completo 3']],
        ];
    }

    #[DataProvider('plantillasConIdentidad')]
    public function test_cada_plantilla_recibe_la_identidad_del_expediente_solo_en_los_campos_del_paciente(
        string $aseguradora, array $expected, array $untouched,
    ): void {
        [$medico, $study] = $this->medicoAndStudy('1990-03-14');

        $response = $this->actingAs($medico)->post("/interpretations/{$study->id}/aseguradoras/dictate", [
            'audio' => $this->audio(),
            'aseguradora_key' => $aseguradora,
        ])->assertOk();

        $this->assertNoDirectIdentifiers($this->textSentToAi(), '1990-03-14');

        foreach ($expected as $field => $value) {
            $response->assertJsonPath("fields.{$field}", $value);
        }
        $fields = $response->json('fields');
        foreach ($untouched as $field) {
            $this->assertArrayNotHasKey($field, $fields, "El servidor escribió dato del paciente en «{$field}», que no es del paciente.");
        }
        $this->assertSame(count($expected), $response->json('fields_filled'));
    }

    public function test_el_dictado_de_formulario_quita_nombre_curp_y_correo_del_contexto_cotejando_con_el_estudio(): void
    {
        [$medico, $study] = $this->medicoAndStudy();
        $age = Carbon::parse('1990-01-01')->age;

        $this->actingAs($medico)->post('/ai/dictate-form', [
            'audio' => $this->audio(),
            'fields' => [['key' => 'evolucion', 'label' => 'Nota de evolución', 'type' => 'textarea']],
            // Un cliente viejo o manipulado manda el nombre, la CURP y el correo en el contexto.
            'context' => 'Nota de evolución. Paciente Zuleima Ficticio Inventada, CURP '.self::CURP.", {$age} años, F, ".self::EMAIL,
            'study_id' => $study->id,
        ])->assertOk();

        $sent = $this->textSentToAi();
        $this->assertNoDirectIdentifiers($sent);
        $this->assertStringContainsString("Contexto: Nota de evolución. Paciente, {$age} años, F\n", $sent);
    }

    public function test_el_dictado_de_formulario_quita_la_curp_de_un_tercero_aunque_no_sea_del_paciente(): void
    {
        [$medico, $study] = $this->medicoAndStudy();

        $this->actingAs($medico)->post('/ai/dictate-form', [
            'audio' => $this->audio(),
            'fields' => [['key' => 'evolucion', 'label' => 'Nota de evolución', 'type' => 'textarea']],
            'context' => 'Hoja de enfermería. Responsable: CURP GOMJ850315HDFRRN04',
            'study_id' => $study->id,
        ])->assertOk();

        $sent = $this->textSentToAi();
        $this->assertStringNotContainsString('GOMJ850315HDFRRN04', $sent);
        $this->assertStringContainsString('Contexto: Hoja de enfermería. Responsable', $sent);
    }

    public function test_sin_estudio_el_servidor_descarta_el_contexto_libre(): void
    {
        [$medico] = $this->medicoAndStudy();

        $this->actingAs($medico)->post('/ai/dictate-form', [
            'audio' => $this->audio(),
            'fields' => [['key' => 'evolucion', 'label' => 'Nota de evolución', 'type' => 'textarea']],
            'context' => 'Nota de evolución. Paciente Zuleima Ficticio Inventada, CURP '.self::CURP,
        ])->assertOk();

        $sent = $this->textSentToAi();
        $this->assertNoDirectIdentifiers($sent);
        $this->assertStringNotContainsString('Contexto:', $sent);
        $this->assertStringContainsString('"evolucion" — Nota de evolución (tipo: textarea)', $sent);
    }

    public function test_un_estudio_que_el_usuario_no_puede_ver_no_sirve_de_ancla_403(): void
    {
        [, $study] = $this->medicoAndStudy();
        $otherBranch = Branch::create(['name' => 'Otra Unidad Demo']);
        $ajeno = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true, 'branch_id' => $otherBranch->id]);

        $this->actingAs($ajeno)->post('/ai/dictate-form', [
            'audio' => $this->audio(),
            'fields' => [['key' => 'evolucion', 'label' => 'Nota de evolución', 'type' => 'textarea']],
            'context' => 'Nota de evolución. Paciente, 36 años, F',
            'study_id' => $study->id,
        ])->assertForbidden();

        Http::assertNothingSent();
    }
}
