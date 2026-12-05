<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Cierre de auditoría: escrituras clínicas gateadas solo con 'can:ver-interpretaciones'
 * (un gate de LECTURA que incluye a DEPENDENCIA y CAPTURISTA) y mutaciones de AgendaQX solo
 * con 'can:ver-agenda-qx'. Toda escritura exige ahora una capacidad de escritura
 * (can:editar / can:entregar-resultados) y patients/quick dejó de estar abierto a todo
 * autenticado.
 */
class ClinicalWriteGatesTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    public function test_dependencia_no_puede_escribir_registros_clinicos(): void
    {
        $dependencia = $this->user(UserRole::DEPENDENCIA);

        // Tenía acceso por ver-interpretaciones; can:editar la bloquea (403 antes de tocar BD).
        $this->actingAs($dependencia)->post('/studies/1/nursing', [])->assertForbidden();
        $this->actingAs($dependencia)->post('/studies/1/diagnoses', [])->assertForbidden();
        $this->actingAs($dependencia)->post('/studies/1/bed', [])->assertForbidden();
        $this->actingAs($dependencia)->post('/studies/1/consents', [])->assertForbidden();
    }

    public function test_capturista_no_puede_mutar_registros_clinicos(): void
    {
        $capturista = $this->user(UserRole::CAPTURISTA);

        $this->actingAs($capturista)->post('/studies/1/diagnoses', [])->assertForbidden();
        $this->actingAs($capturista)->post('/studies/1/nursing', [])->assertForbidden();
    }

    public function test_entregar_resultados_exige_su_gate_propio(): void
    {
        // El cirujano ve la worklist pero NO entrega resultados (gate entregar-resultados).
        $this->actingAs($this->user(UserRole::CIRUJANO))
            ->post('/studies/1/deliver', [])
            ->assertForbidden();
    }

    public function test_alta_rapida_de_paciente_ya_no_es_para_todo_autenticado(): void
    {
        $payload = [
            'first_name' => 'Ana',
            'paternal_last_name' => 'Prueba',
            'phone_primary' => '5551234567',
            // El esquema exige birth_date NOT NULL aunque la validación lo marque nullable.
            'birth_date' => '1990-01-01',
        ];

        // DEPENDENCIA: sin ver-pacientes ni ver-agenda-qx → 403.
        $this->actingAs($this->user(UserRole::DEPENDENCIA))
            ->post('/patients/quick', $payload)->assertForbidden();

        // Recepción (ver-pacientes) sigue pudiendo dar de alta rápida.
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->post('/patients/quick', $payload)->assertSuccessful();

        // Cirujano (ver-agenda-qx, sin ver-pacientes) también: lo usa el modal de AgendaQX.
        $this->actingAs($this->user(UserRole::CIRUJANO))
            ->post('/patients/quick', array_merge($payload, ['phone_primary' => '5557654321']))
            ->assertSuccessful();
    }

    public function test_mutaciones_de_agenda_qx_cargan_can_editar(): void
    {
        // Las rutas {surgery} usan route-model-binding (404 sin datos), así que aquí se
        // verifica el middleware efectivo de la ruta, que es lo que cerró el hallazgo.
        foreach (['agendaqx.confirm', 'agendaqx.times', 'agendaqx.status'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "ruta {$name} no existe");
            $this->assertContains('can:editar', $route->gatherMiddleware(), "{$name} sin can:editar");
        }
    }

    public function test_kardex_y_laboratorio_cargan_can_editar(): void
    {
        foreach ([
            'procedures.kardex.save',
            'procedures.kardex.med',
            'procedures.kardex.toggle',
            'procedures.kardex.destroy',
            'labs.result',
            'procedures.consents.sign',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "ruta {$name} no existe");
            $this->assertContains('can:editar', $route->gatherMiddleware(), "{$name} sin can:editar");
        }
    }

    public function test_personal_clinico_conserva_capacidad_de_escritura(): void
    {
        // El gate editar NO debe bloquear a los roles clínicos que sí escriben.
        foreach ([UserRole::ENFERMERIA, UserRole::CIRUJANO, UserRole::ANESTESIOLOGO, UserRole::MEDICO, UserRole::TECNICO] as $role) {
            $this->assertTrue(
                Gate::forUser($this->user($role))->allows('editar'),
                "el rol {$role->name} perdió la capacidad de escritura"
            );
        }
    }
}
