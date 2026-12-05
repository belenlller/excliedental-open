<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * IDOR de PHI en la nota de venta: GET /payments/{id}/receipt solo exigía sesión y el
 * recibo imprime el nombre del paciente. Ahora: quien cobró reimprime; cualquier otro usuario
 * pasa el candado por unidad y StudyPolicy de cada procedimiento cobrado. Demo sin PHI.
 */
class PaymentReceiptAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private function user(UserRole $role, ?int $branchId): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branchId]);
    }

    private function payment(User $cashier, ?int $radiologistId = null): Payment
    {
        $this->branch = Branch::create(['name' => 'Unidad Demo']);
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
            'branch_id' => $this->branch->id,
            'payer_id' => Payer::create(['name' => 'Particular Demo'])->id,
            'study_date' => now(),
            'radiologist_id' => $radiologistId,
        ]);
        $payment = Payment::create([
            'branch_id' => $this->branch->id,
            'collected_by' => $cashier->id,
            'payment_method' => 'efectivo',
            'subtotal' => 1000.00,
            'tax' => 160.00,
            'discount_amount' => 0.00,
            'discount_type' => 'pesos',
            'total' => 1160.00,
        ]);
        $payment->studies()->attach($study->id);

        return $payment;
    }

    public function test_otra_unidad_no_ve_el_recibo(): void
    {
        $payment = $this->payment($this->user(UserRole::ADMINISTRATIVO, null));
        $ajeno = $this->user(UserRole::ADMINISTRATIVO, Branch::create(['name' => 'Otra Unidad'])->id);

        $this->actingAs($ajeno)->get("/payments/{$payment->id}/receipt")->assertForbidden();

        // Pago sin procedimientos ligados: solo lo detiene el candado por unidad del pago.
        $payment->studies()->detach();
        $this->actingAs($ajeno)->get("/payments/{$payment->id}/receipt")->assertForbidden();
    }

    public function test_medico_no_asignado_de_la_misma_unidad_no_ve_el_recibo(): void
    {
        $asignado = $this->user(UserRole::MEDICO, null);
        $payment = $this->payment($this->user(UserRole::ADMINISTRATIVO, null), $asignado->id);
        $otroMedico = $this->user(UserRole::MEDICO, $this->branch->id);
        $this->assertFalse($otroMedico->seesAllStudies(), 'precondición: el médico no ve todos los estudios');

        $this->actingAs($otroMedico)->get("/payments/{$payment->id}/receipt")->assertForbidden();
    }

    public function test_misma_unidad_y_quien_cobro_si_ven_el_recibo(): void
    {
        $cajeroSinUnidad = $this->user(UserRole::ADMINISTRATIVO, null);
        $payment = $this->payment($cajeroSinUnidad);

        $this->actingAs($cajeroSinUnidad)->get("/payments/{$payment->id}/receipt")->assertOk();
        $this->actingAs($this->user(UserRole::ADMINISTRATIVO, $this->branch->id))
            ->get("/payments/{$payment->id}/receipt")->assertOk();
    }
}
