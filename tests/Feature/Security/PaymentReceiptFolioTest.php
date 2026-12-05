<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DocumentSeal;
use App\Models\Payment;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Impresos financieros: la Nota de Venta (payment-receipt) que el paciente
 * recibe FÍSICAMENTE debe portar un folio de integridad VERIFICABLE por un tercero —
 * derivado server-side del `seal_hash` real + QR escaneable a /verificar — y NO el
 * "No. {receipt_folio}" adivinable de @section('doc_folio').
 *
 * Contrato cubierto:
 *  - al imprimir el recibo el pago queda sellado y el impreso lleva folio + QR;
 *  - el folio impreso NO es el id secuencial adivinable, sino el del seal_hash;
 *  - ese folio resuelve en el verificador público /verificar (DOC_LABELS[Payment]);
 *  - sellar es idempotente: reimprimir NO crea folios nuevos.
 */
class PaymentReceiptFolioTest extends TestCase
{
    use RefreshDatabase;

    /** Pago mínimo válido (verdad del cobro persistida server-side). */
    private function makePayment(): Payment
    {
        $branch = Branch::create(['name' => 'Sucursal Centro']);
        $cashier = User::factory()->create([
            'role' => UserRole::ADMINISTRATIVO,
            'active' => true,
        ]);

        $this->actingAs($cashier);

        return Payment::create([
            'branch_id' => $branch->id,
            'collected_by' => $cashier->id,
            'payment_method' => 'efectivo',
            'subtotal' => 1000.00,
            'tax' => 160.00,
            'discount_amount' => 0.00,
            'discount_type' => 'pesos',
            'total' => 1160.00,
            'receipt_folio' => 501,
        ]);
    }

    public function test_el_recibo_sella_el_pago_e_imprime_folio_y_qr_verificables(): void
    {
        $payment = $this->makePayment();

        $resp = $this->get("/payments/{$payment->id}/receipt");
        $resp->assertOk();

        // El pago quedó sellado (antes del recibo no había sello).
        $seal = DocumentSeal::where('sealable_type', Payment::class)
            ->where('sealable_id', $payment->id)
            ->first();
        $this->assertNotNull($seal, 'El recibo debe sellar el pago para tener folio verificable.');

        $folio = DocumentSealService::folioFor($seal->seal_hash);

        // El impreso lleva el folio de integridad, el QR escaneable y la URL /verificar.
        $resp->assertSee('Folio de integridad: '.$folio, false);
        $resp->assertSee('data:image/svg+xml;base64,', false);
        $resp->assertSee('/verificar', false);

        // El folio de integridad NO es el id secuencial adivinable (receipt_folio).
        $this->assertNotSame((string) $payment->receipt_folio, $folio);
    }

    public function test_el_folio_del_recibo_resuelve_en_el_verificador_publico(): void
    {
        $payment = $this->makePayment();

        $this->get("/payments/{$payment->id}/receipt")->assertOk();

        $seal = DocumentSeal::where('sealable_type', Payment::class)
            ->where('sealable_id', $payment->id)
            ->firstOrFail();
        $folio = DocumentSealService::folioFor($seal->seal_hash);

        // El verificador es público (sin sesión) y reconoce el tipo Payment.
        auth()->logout();
        $this->get('/verificar/'.$folio)
            ->assertOk()
            ->assertSee('Nota de venta', false); // DOC_LABELS[Payment]
    }

    public function test_reimprimir_el_recibo_no_genera_folios_distintos(): void
    {
        $payment = $this->makePayment();

        $this->get("/payments/{$payment->id}/receipt")->assertOk();
        $this->get("/payments/{$payment->id}/receipt")->assertOk();

        // Idempotente: un solo sello por pago (el folio impreso es estable entre reimpresiones).
        $this->assertSame(
            1,
            DocumentSeal::where('sealable_type', Payment::class)
                ->where('sealable_id', $payment->id)
                ->count()
        );
    }
}
