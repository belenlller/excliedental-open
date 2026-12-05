<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AGENDA QUIRÚRGICA POR UNIDAD.
 *
 * La lista de eventos ya se limitaba a la unidad del usuario (`User::scopedBranch`), pero la bitácora
 * imprimible y los reportes tomaban el `branch_id` que mandara el navegador (o todas las unidades si
 * el usuario no tenía una asignada), y confirmar, estampar tiempos o cambiar el estatus no revisaban
 * de qué unidad era la cirugía. Con eso, recepción de una unidad leía nombres de pacientes de otra y
 * podía mover sus cirugías. Datos ficticios, sin PHI.
 */
class AgendaQxUnidadTest extends TestCase
{
    use RefreshDatabase;

    private Branch $propia;

    private Branch $ajena;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);
        $this->propia = Branch::create(['name' => 'Sucursal Centro']);
        $this->ajena = Branch::create(['name' => 'Sucursal Norte']);
    }

    private function recepcion(Branch $branch): User
    {
        return User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => $branch->id]);
    }

    private function cirugia(Branch $branch, string $nombre): Surgery
    {
        $patient = Patient::create([
            'first_name' => $nombre, 'paternal_last_name' => 'Ficticio', 'maternal_last_name' => 'Demo',
            'birth_date' => '1985-02-02', 'gender' => 'F',
            'municipality' => 'MUNICIPIO DEMO', 'state' => 'ESTADO DEMO', 'phone_primary' => '5550001111',
        ]);

        return Surgery::create([
            'branch_id' => $branch->id,
            'patient_id' => $patient->id,
            'scheduled_start' => now()->setTime(10, 0),
            'status' => 'por_confirmar',
            'procedure_planned' => 'Procedimiento demo',
        ]);
    }

    public function test_otra_unidad_no_confirma_ni_estampa_tiempos_ni_cambia_el_estatus(): void
    {
        $surgery = $this->cirugia($this->ajena, 'Ajena');
        $user = $this->recepcion($this->propia);

        $this->actingAs($user)->post("/agenda-qx/surgeries/{$surgery->id}/confirm", ['fasting_confirmed' => true])->assertForbidden();
        $this->actingAs($user)->post("/agenda-qx/surgeries/{$surgery->id}/times", ['mark' => 'entered_room'])->assertForbidden();
        $this->actingAs($user)->post("/agenda-qx/surgeries/{$surgery->id}/status", ['status' => 'cancelada', 'cancellation_reason' => 'x'])->assertForbidden();

        $surgery->refresh();
        $this->assertNull($surgery->confirmed_at);
        $this->assertNull($surgery->entered_room_at);
        $this->assertSame('por_confirmar', $surgery->status);
    }

    public function test_la_misma_unidad_si_confirma(): void
    {
        $surgery = $this->cirugia($this->propia, 'Propia');

        $this->actingAs($this->recepcion($this->propia))
            ->post("/agenda-qx/surgeries/{$surgery->id}/confirm", ['fasting_confirmed' => true])
            ->assertRedirect();

        $this->assertNotNull($surgery->fresh()->confirmed_at);
    }

    public function test_la_bitacora_no_muestra_otra_unidad_aunque_se_pida_por_parametro(): void
    {
        $this->cirugia($this->propia, 'Propiaxx');
        $this->cirugia($this->ajena, 'Ajenaxx');
        $user = $this->recepcion($this->propia);

        $this->actingAs($user)->get('/agenda-qx/bitacora?branch_id='.$this->ajena->id)
            ->assertOk()
            ->assertDontSee('Ajenaxx')
            ->assertSee('Propiaxx');
    }

    public function test_sin_unidad_asignada_la_bitacora_no_muestra_ninguna(): void
    {
        $this->cirugia($this->propia, 'Propiaxx');
        $this->cirugia($this->ajena, 'Ajenaxx');
        $sinUnidad = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => null]);

        $this->actingAs($sinUnidad)->get('/agenda-qx/bitacora')
            ->assertOk()
            ->assertDontSee('Ajenaxx')
            ->assertDontSee('Propiaxx');
    }
}
