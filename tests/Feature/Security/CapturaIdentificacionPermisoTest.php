<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\PatientIdExtractorService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * LA CAPTURA POR FOTO DE IDENTIFICACIÓN ES SOLO PARA QUIEN DA DE ALTA PACIENTES.
 *
 * `POST /patients/scan-id` manda la imagen de una identificación a un proveedor de IA y cobra créditos.
 * Antes la ruta solo pedía sesión iniciada: un médico, un médico externo, una dependencia o el personal
 * docente podían usarla aunque no dan de alta pacientes. Ahora pide el Gate `capturar-identificacion`
 * (Pacientes con crear, o Lista de trabajo con crear), antes de revisar saldo o llamar al proveedor.
 */
class CapturaIdentificacionPermisoTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => Branch::create(['name' => 'Sucursal Centro'])->id]);
    }

    private function enviar(User $user)
    {
        return $this->actingAs($user)->post('/patients/scan-id', [
            'image' => UploadedFile::fake()->image('identificacion.jpg', 64, 40),
        ], ['Accept' => 'application/json']);
    }

    public function test_quien_no_da_de_alta_pacientes_recibe_403_sin_llamar_al_proveedor_ni_cobrar(): void
    {
        $this->mock(PatientIdExtractorService::class, fn ($m) => $m->shouldNotReceive('extract'));
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldNotReceive('hasBalance'));

        foreach ([UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::DEPENDENCIA,
            UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE] as $role) {
            $this->enviar($this->user($role))->assertForbidden();
        }
    }

    public function test_los_perfiles_que_dan_de_alta_pacientes_siguen_usandola(): void
    {
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturnTrue());
        $this->mock(PatientIdExtractorService::class, fn ($m) => $m->shouldReceive('extract')->andReturn(['fields' => []]));

        foreach ([UserRole::RECEPCION, UserRole::ADMINISTRATIVO, UserRole::ADMIN] as $role) {
            $this->enviar($this->user($role))->assertOk();
        }
    }
}
