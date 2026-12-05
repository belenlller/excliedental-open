<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LO QUE EL RESIDENTE MANDA AL PROVEEDOR DE IA ES SOLO LO QUE QUIEN PREGUNTA PUEDE VER.
 *
 * Antes, el contexto llevaba los 20 procedimientos más recientes del paciente sin ninguna regla de acceso y,
 * de cada uno, la interpretación vigente aunque fuera borrador o práctica de residente: un técnico con un
 * procedimiento de su unidad recibía en la respuesta del modelo hallazgos de otra unidad, y un médico, los de
 * procedimientos asignados a otro médico; quien no escribe interpretaciones recibía borradores que todavía no
 * son resultado. Ahora cada procedimiento previo pasa por StudyPolicy::view y de cada uno entra solo una
 * interpretación que InterpretationPolicy::view le deja ver. El proveedor está simulado: se revisa lo que se
 * le mandó. Datos ficticios, sin PHI.
 */
class ResidenteContextoTest extends TestCase
{
    use RefreshDatabase;

    private Branch $main;

    private Branch $other;

    private Patient $paciente;

    private StudyType $tipo;

    private Payer $payer;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('residente_ia_enabled', true);
        $this->seed(AiModelsSeeder::class);
        config([
            'services.gemini.api_key' => 'clave-de-prueba',
            'services.gemini.base_url' => 'https://gemini.invalid/v1beta',
        ]);
        $this->mock(AiCreditService::class, function ($m) {
            $m->shouldReceive('hasBalance')->andReturnTrue();
            $m->shouldReceive('chargeUsage')->andReturn(new AiUsageLog);
            $m->shouldReceive('balance')->andReturn(100.0);
        });
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Resumen ficticio.']]]]],
            'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
        ])]);

        $this->main = Branch::create(['name' => 'Sucursal Centro']);
        $this->other = Branch::create(['name' => 'Sucursal Norte']);
        $this->payer = Payer::create(['name' => 'Particular Demo']);
        $this->tipo = StudyType::create(['modality_id' => Modality::create(['name' => 'Dental'])->id, 'name' => 'Radiografía periapical']);
        $this->paciente = Patient::create([
            'first_name' => 'Demo', 'paternal_last_name' => 'Ficticio', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'MUNICIPIO DEMO', 'state' => 'ESTADO DEMO', 'phone_primary' => '5550000000',
        ]);
    }

    private function user(UserRole $role, Branch $branch): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branch->id]);
    }

    private function estudio(Branch $branch, string $fecha, ?User $medico = null): Study
    {
        $study = Study::create([
            'patient_id' => $this->paciente->id, 'branch_id' => $branch->id, 'payer_id' => $this->payer->id,
            'study_date' => $fecha, 'radiologist_id' => $medico?->id,
        ]);
        $study->studyTypes()->attach($this->tipo->id);

        return $study;
    }

    private function interpretacion(Study $study, string $texto, int $status = 11, bool $vigente = true, int $version = 1, string $kind = 'oficial'): Interpretation
    {
        return Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $this->tipo->id, 'text' => $texto,
            // Como la aplicación: la versión no vigente y las prácticas llevan is_current = null.
            'is_current' => $vigente ? true : null, 'version' => $version, 'status' => $status, 'kind' => $kind,
        ]);
    }

    /** Lo que recibió el modelo simulado en la única petición. */
    private function contexto(User $user, Study $abierto): string
    {
        $this->actingAs($user)->postJson('/interpretations/resident-chat', [
            'study_id' => $abierto->id, 'message' => '¿Qué procedimientos previos tiene?',
        ])->assertOk();

        Http::assertSentCount(1);

        return json_encode(Http::recorded()->first()[0]->data(), JSON_UNESCAPED_UNICODE);
    }

    public function test_al_tecnico_no_le_llegan_procedimientos_de_otra_unidad(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        $this->interpretacion($this->estudio($this->main, '2026-10-01 10:00:00'), 'HALLAZGO PROPIO FICTICIO');
        $this->interpretacion($this->estudio($this->other, '2026-11-01 10:00:00'), 'HALLAZGO DE OTRA UNIDAD FICTICIO');

        $contexto = $this->contexto($this->user(UserRole::TECNICO, $this->main), $abierto);

        $this->assertStringContainsString('HALLAZGO PROPIO FICTICIO', $contexto);
        $this->assertStringNotContainsString('HALLAZGO DE OTRA UNIDAD FICTICIO', $contexto);
        $this->assertStringNotContainsString('01/11/2026', $contexto, 'Ni la fecha del procedimiento ajeno.');
    }

    public function test_al_medico_no_le_llegan_procedimientos_asignados_a_otro_medico(): void
    {
        $medico = $this->user(UserRole::MEDICO, $this->main);
        $otro = $this->user(UserRole::MEDICO, $this->main);
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00', $medico);
        $this->interpretacion($this->estudio($this->main, '2026-10-01 10:00:00', $medico), 'HALLAZGO MIO FICTICIO');
        $this->interpretacion($this->estudio($this->main, '2026-10-15 10:00:00', $otro), 'HALLAZGO DE OTRO MEDICO FICTICIO');

        $contexto = $this->contexto($medico, $abierto);

        $this->assertStringContainsString('HALLAZGO MIO FICTICIO', $contexto);
        $this->assertStringNotContainsString('HALLAZGO DE OTRO MEDICO FICTICIO', $contexto);
    }

    public function test_el_tope_se_llena_con_los_que_puede_ver(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        // Veinte recientes de otra unidad y dos más antiguos de la suya: el tope se cuenta solo con los visibles.
        for ($i = 1; $i <= 20; $i++) {
            $this->interpretacion($this->estudio($this->other, sprintf('2026-11-%02d 09:00:00', $i + 5)), "AJENO {$i} FICTICIO");
        }
        $this->interpretacion($this->estudio($this->main, '2026-03-01 10:00:00'), 'PROPIO ANTIGUO UNO');
        $this->interpretacion($this->estudio($this->main, '2026-02-01 10:00:00'), 'PROPIO ANTIGUO DOS');

        $contexto = $this->contexto($this->user(UserRole::TECNICO, $this->main), $abierto);

        $this->assertStringContainsString('PROPIO ANTIGUO UNO', $contexto);
        $this->assertStringContainsString('PROPIO ANTIGUO DOS', $contexto);
        $this->assertStringNotContainsString('AJENO', $contexto);
    }

    public function test_para_quien_ve_todo_el_contexto_no_cambia(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        // 21 previos de las dos unidades: entran el abierto y los 19 más recientes; los 2 más antiguos no.
        for ($i = 1; $i <= 21; $i++) {
            $this->interpretacion($this->estudio($i % 2 ? $this->other : $this->main, sprintf('2026-10-%02d 10:00:00', $i + 5)), "PREVIO {$i}X FICTICIO");
        }

        $contexto = $this->contexto($this->user(UserRole::ADMIN, $this->main), $abierto);

        for ($i = 3; $i <= 21; $i++) {
            $this->assertStringContainsString("PREVIO {$i}X FICTICIO", $contexto);
        }
        $this->assertStringNotContainsString('PREVIO 1X FICTICIO', $contexto);
        $this->assertStringNotContainsString('PREVIO 2X FICTICIO', $contexto);
    }

    public function test_al_tecnico_no_le_llega_un_borrador_ni_del_previo_ni_del_abierto(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        $this->interpretacion($abierto, 'BORRADOR DEL ABIERTO FICTICIO', status: 1);
        $this->interpretacion($this->estudio($this->main, '2026-10-01 10:00:00'), 'BORRADOR PREVIO FICTICIO', status: 1);

        $contexto = $this->contexto($this->user(UserRole::TECNICO, $this->main), $abierto);

        $this->assertStringNotContainsString('BORRADOR', $contexto);
        $this->assertStringContainsString('sin interpretación aprobada', $contexto);
    }

    public function test_si_la_vigente_es_borrador_entra_la_ultima_aprobada(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        $previo = $this->estudio($this->main, '2026-10-01 10:00:00');
        $this->interpretacion($previo, 'APROBADA V1 FICTICIA', status: 11, vigente: false, version: 1);
        $this->interpretacion($previo, 'BORRADOR V2 FICTICIO', status: 1, vigente: true, version: 2);

        $contexto = $this->contexto($this->user(UserRole::DEPENDENCIA, $this->main), $abierto);

        $this->assertStringContainsString('APROBADA V1 FICTICIA', $contexto);
        $this->assertStringNotContainsString('BORRADOR V2 FICTICIO', $contexto);
    }

    public function test_quien_escribe_interpretaciones_sigue_viendo_el_borrador_pero_nunca_una_practica(): void
    {
        $medico = $this->user(UserRole::MEDICO, $this->main);
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00', $medico);
        $previo = $this->estudio($this->main, '2026-10-01 10:00:00', $medico);
        $this->interpretacion($previo, 'BORRADOR VISIBLE FICTICIO', status: 1);
        // Un previo que solo tiene la práctica de un residente: no es parte del expediente.
        $soloPractica = $this->estudio($this->main, '2026-09-01 10:00:00', $medico);
        $this->interpretacion($soloPractica, 'PRACTICA DE RESIDENTE FICTICIA', status: 9, vigente: false, kind: 'practica');

        $contexto = $this->contexto($medico, $abierto);

        $this->assertStringContainsString('BORRADOR VISIBLE FICTICIO', $contexto);
        $this->assertStringNotContainsString('PRACTICA DE RESIDENTE FICTICIA', $contexto);
    }
}
