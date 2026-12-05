<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\ResidentChatService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL RESIDENTE RESPETA SU INTERRUPTOR EN EL SERVIDOR.
 *
 * «El Residente» manda el historial clínico del paciente a un proveedor de IA. Configuración del sistema
 * tiene un interruptor (`residente_ia_enabled`, apagado por omisión), pero solo ocultaba la pestaña: la
 * ruta respondía igual a quien la llamara directo. Apagado, la ruta responde 404 sin llamar al servicio.
 * Datos ficticios, sin PHI.
 */
class ResidenteInterruptorTest extends TestCase
{
    use RefreshDatabase;

    private function medicoYEstudio(): array
    {
        $branch = Branch::create(['name' => 'Sucursal Demo']);
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true, 'branch_id' => $branch->id]);
        $patient = Patient::create([
            'first_name' => 'Demo', 'paternal_last_name' => 'Ficticio', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'MUNICIPIO DEMO', 'state' => 'ESTADO DEMO', 'phone_primary' => '5550000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $branch->id,
            'payer_id' => Payer::create(['name' => 'Particular Demo'])->id,
            'study_date' => now(), 'radiologist_id' => $medico->id,
        ]);

        return [$medico, $study];
    }

    public function test_apagado_por_omision_responde_404_sin_llamar_al_proveedor(): void
    {
        [$medico, $study] = $this->medicoYEstudio();
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturnTrue());
        $this->mock(ResidentChatService::class, fn ($m) => $m->shouldNotReceive('reply'));

        $this->assertFalse((bool) Setting::get('residente_ia_enabled', false));
        $this->actingAs($medico)->postJson('/interpretations/resident-chat', [
            'study_id' => $study->id, 'message' => '¿Antecedentes?',
        ])->assertNotFound();
    }

    public function test_encendido_responde(): void
    {
        [$medico, $study] = $this->medicoYEstudio();
        Setting::set('residente_ia_enabled', true);
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturnTrue());
        $this->mock(ResidentChatService::class, fn ($m) => $m->shouldReceive('reply')->once()->andReturn(['reply' => 'Respuesta demo.']));

        $this->actingAs($medico)->postJson('/interpretations/resident-chat', [
            'study_id' => $study->id, 'message' => '¿Antecedentes?',
        ])->assertOk()->assertJson(['reply' => 'Respuesta demo.']);
    }
}
