<?php

namespace Tests\Feature\Dental;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * IDOR en CEyE: ligar una carga de esterilización a un procedimiento consulta StudyPolicy
 * (unidad / médico asignado), no solo el gate de inventario. ADMINISTRATIVO pasa
 * gestionar-inventario, así el 403 solo puede venir de la policy. Demo sin PHI.
 */
class CeyeLinkStudyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Study, SterilizationLoad} */
    private function fixture(Branch $branch): array
    {
        $payer = Payer::create(['name' => 'Particular Demo']);
        $patient = Patient::create([
            'first_name' => 'Demo',
            'paternal_last_name' => 'Ficticio',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
        $warehouse = Warehouse::create(['branch_id' => $branch->id, 'name' => 'CEyE Demo', 'type' => 'ceye']);
        $load = SterilizationLoad::create([
            'warehouse_id' => $warehouse->id,
            'load_date' => now(),
            'status' => 'pendiente',
        ]);

        return [$study, $load];
    }

    private function user(int $branchId): User
    {
        return User::factory()->create(['role' => UserRole::ADMINISTRATIVO, 'active' => true, 'branch_id' => $branchId]);
    }

    public function test_otra_unidad_no_liga_la_carga_a_un_procedimiento_ajeno(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        [$study, $load] = $this->fixture($branch);
        $ajeno = $this->user(Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)
            ->post("/ceye/loads/{$load->id}/link-study", ['study_id' => $study->id])
            ->assertForbidden();

        $this->assertSame(0, $load->studies()->count());
        $this->assertFalse(AuditLog::where('action', 'CEYE_LOAD_LINK')->exists());
    }

    public function test_misma_unidad_liga_la_carga(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        [$study, $load] = $this->fixture($branch);

        $this->actingAs($this->user($branch->id))
            ->post("/ceye/loads/{$load->id}/link-study", ['study_id' => $study->id])
            ->assertRedirect();

        $this->assertTrue($load->studies()->whereKey($study->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'CEYE_LOAD_LINK')->where('study_id', $study->id)->exists());
    }
}
