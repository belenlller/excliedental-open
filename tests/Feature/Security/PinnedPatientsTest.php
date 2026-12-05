<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\User;
use App\Models\UserPinnedPatient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Seguimientos Activos": pines por-usuario del atajo global del header.
 *
 * Cubre el criterio de aceptación §4 de la meta:
 *  - el endpoint responde y lista SOLO los pines del usuario autenticado,
 *  - ownership sin IDOR: un usuario no quita ni edita los pines de otro (403),
 *  - control a nivel de objeto: quien no tiene la pantalla Pacientes no puede fijar.
 */
class PinnedPatientsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        // RECEPCIÓN tiene el gate ver-pacientes (AppServiceProvider) → opera Pacientes.
        return User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true]);
    }

    private function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Pía',
            'paternal_last_name' => 'Hernández',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
    }

    public function test_index_lista_solo_los_pines_propios(): void
    {
        $ana = $this->staff();
        $beto = $this->staff();
        $patient = $this->patient();

        $this->actingAs($ana)
            ->post("/pinned-patients/{$patient->id}", ['status' => 'Crítico', 'reason' => 'post-operatorio'])
            ->assertRedirect();

        $this->assertDatabaseHas('user_pinned_patients', [
            'user_id' => $ana->id, 'patient_id' => $patient->id, 'status' => 'Critico',
        ]);

        // Ana ve su pin, con color resuelto en backend.
        $this->actingAs($ana)->getJson('/pinned-patients')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('patients.0.patient_id', $patient->id)
            ->assertJsonPath('patients.0.level', 'critical');

        // Beto no ve el pin de Ana (scope por user_id).
        $this->actingAs($beto)->getJson('/pinned-patients')
            ->assertOk()
            ->assertJsonPath('count', 0);
    }

    public function test_usuario_no_quita_el_pin_de_otro(): void
    {
        $ana = $this->staff();
        $beto = $this->staff();
        $patient = $this->patient();

        $pin = UserPinnedPatient::create([
            'user_id' => $ana->id, 'patient_id' => $patient->id, 'status' => 'Nuevo',
        ]);

        $this->actingAs($beto)->delete("/pinned-patients/{$pin->id}")->assertForbidden();
        $this->assertDatabaseHas('user_pinned_patients', ['id' => $pin->id]);
    }

    public function test_usuario_no_edita_el_pin_de_otro(): void
    {
        $ana = $this->staff();
        $beto = $this->staff();
        $patient = $this->patient();

        $pin = UserPinnedPatient::create([
            'user_id' => $ana->id, 'patient_id' => $patient->id, 'status' => 'Nuevo',
        ]);

        $this->actingAs($beto)
            ->patch("/pinned-patients/{$pin->id}", ['status' => 'Crítico'])
            ->assertForbidden();

        $this->assertDatabaseHas('user_pinned_patients', ['id' => $pin->id, 'status' => 'Nuevo']);
    }

    public function test_rol_sin_pantalla_pacientes_no_puede_fijar(): void
    {
        // DEPENDENCIA no tiene ver-pacientes → el candado de ruta/objeto lo rechaza.
        $externo = User::factory()->create(['role' => UserRole::DEPENDENCIA, 'active' => true]);
        $patient = $this->patient();

        $this->actingAs($externo)
            ->post("/pinned-patients/{$patient->id}", ['status' => 'Nuevo'])
            ->assertForbidden();

        $this->assertDatabaseMissing('user_pinned_patients', ['patient_id' => $patient->id]);
    }
}
