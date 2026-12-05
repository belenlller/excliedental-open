<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\InsuranceReportService;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyInsuranceReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * IDOR de escritura en solicitudes de laboratorio (NOM-026) e informes para aseguradoras:
 * crear/cargar/eliminar órdenes y dictar/generar informes consultan StudyPolicy (unidad /
 * médico asignado), no solo el gate de rol de la ruta. Los usuarios elegidos pasan el gate
 * de rol, así el 403 solo puede venir de la policy. Demo sin PHI.
 */
class LabOrderAndInsuranceReportAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function study(Branch $branch): Study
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

        return Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
    }

    private function user(UserRole $role, int $branchId): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branchId]);
    }

    private function labOrder(Study $study): LabOrder
    {
        $order = LabOrder::create(['study_id' => $study->id, 'patient_id' => $study->patient_id]);
        $order->items()->create(['test_key' => 'otro', 'test_name' => 'Estudio demo', 'status' => 'pendiente']);

        return $order;
    }

    public function test_otra_unidad_no_crea_solicitud_de_laboratorio(): void
    {
        $study = $this->study(Branch::create(['name' => 'Unidad Demo']));
        $ajeno = $this->user(UserRole::ADMINISTRATIVO, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)
            ->post("/studies/{$study->id}/lab-orders", ['tests' => ['otro'], 'other_name' => 'X'])
            ->assertForbidden();

        $this->assertSame(0, LabOrder::count());
        $this->assertFalse(AuditLog::where('action', 'LAB_ORDER_CREATE')->exists());
    }

    public function test_misma_unidad_crea_solicitud_de_laboratorio(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch);

        $this->actingAs($this->user(UserRole::ADMINISTRATIVO, $branch->id))
            ->post("/studies/{$study->id}/lab-orders", ['tests' => ['otro'], 'other_name' => 'X'])
            ->assertRedirect();

        $this->assertSame(1, LabOrder::where('study_id', $study->id)->count());
    }

    public function test_otra_unidad_no_carga_resultado_ni_elimina_la_solicitud(): void
    {
        $study = $this->study(Branch::create(['name' => 'Unidad Demo']));
        $order = $this->labOrder($study);
        $item = $order->items()->first();
        $ajeno = $this->user(UserRole::ADMINISTRATIVO, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)
            ->post("/lab-items/{$item->id}/result", ['values' => [['label' => 'Hb', 'value' => '1']]])
            ->assertForbidden();
        $this->assertNull($item->fresh()->values);
        $this->assertFalse(AuditLog::where('action', 'LAB_RESULT_UPLOAD')->exists());

        $this->actingAs($ajeno)->delete("/lab-orders/{$order->id}")->assertForbidden();
        $this->assertNotNull($order->fresh());
        $this->assertFalse(AuditLog::where('action', 'LAB_ORDER_DELETE')->exists());
    }

    public function test_misma_unidad_carga_resultado_y_elimina(): void
    {
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch);
        $order = $this->labOrder($study);
        $item = $order->items()->first();
        $propio = $this->user(UserRole::ADMINISTRATIVO, $branch->id);

        $this->actingAs($propio)
            ->post("/lab-items/{$item->id}/result", ['values' => [['label' => 'Hb', 'value' => '1']]])
            ->assertRedirect();
        $this->assertSame('cargado', $item->fresh()->status);

        $otra = $this->labOrder($study);
        $this->actingAs($propio)->delete("/lab-orders/{$otra->id}")->assertRedirect();
        $this->assertNull($otra->fresh());
    }

    public function test_medico_de_otra_unidad_no_dicta_ni_genera_informe_de_aseguradora(): void
    {
        $this->mock(AiCreditService::class)->shouldReceive('hasBalance')->andReturn(true);
        $service = $this->mock(InsuranceReportService::class);
        $service->shouldNotReceive('dictateFields');
        $service->shouldNotReceive('fillPdf');

        $study = $this->study(Branch::create(['name' => 'Unidad Demo']));
        $ajeno = $this->user(UserRole::MEDICO, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)
            ->post("/interpretations/{$study->id}/aseguradoras/dictate", [
                'audio' => UploadedFile::fake()->create('dictado.webm', 10, 'audio/webm'),
                'aseguradora_key' => 'demo',
            ])
            ->assertForbidden();

        $this->actingAs($ajeno)
            ->postJson("/interpretations/{$study->id}/aseguradoras/generate", [
                'aseguradora_key' => 'demo',
                'fields' => ['nombre' => 'X'],
            ])
            ->assertForbidden();

        $this->assertSame(0, StudyInsuranceReport::count());
    }

    public function test_medico_asignado_genera_informe_de_aseguradora(): void
    {
        $this->mock(InsuranceReportService::class)
            ->shouldReceive('fillPdf')->once()->andReturn('demo/informe.pdf');

        $branch = Branch::create(['name' => 'Unidad Demo']);
        $study = $this->study($branch);
        $medico = $this->user(UserRole::MEDICO, $branch->id);
        $study->update(['radiologist_id' => $medico->id]);

        $this->actingAs($medico)
            ->postJson("/interpretations/{$study->id}/aseguradoras/generate", [
                'aseguradora_key' => 'demo',
                'fields' => ['nombre' => 'X'],
            ])
            ->assertOk();

        $this->assertSame(1, StudyInsuranceReport::where('study_id', $study->id)->count());
    }
}
