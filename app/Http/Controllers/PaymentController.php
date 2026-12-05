<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Services\ReceiptFolioService;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\IncomeEntry;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Study;
use App\Models\StudyCost;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PaymentController extends Controller
{
    /**
     * Nota de venta / recibo imprimible de un pago.
     *
     * Toda cifra proviene de los montos ya persistidos server-side (payments,
     * payment_categories). NO se recalcula nada: la verdad del cobro vive en BD.
     *
     * Pagos sin folio (registrados antes de la secuencia): se les asigna el folio consecutivo
     * bajo demanda la primera vez que se pide su recibo (ReceiptFolioService).
     */
    public function receipt($id, ReceiptFolioService $folios)
    {
        $payment = Payment::with([
            'branch',
            'collectedBy',
            'categories.studyType',
            'studies.patient',
            'studies.doctor', // médico tratante (lo imprime el recibo)
            'tenders', // formas de pago (split)
        ])->findOrFail($id);

        // IDOR: la ruta solo exige sesión y el recibo imprime nombre del paciente y conceptos.
        // Quien cobró siempre reimprime (puede cobrar sin unidad asignada: ver store()); el resto,
        // mismo candado por unidad que StudyPolicy y, por cada procedimiento cobrado, su policy.
        $user = Auth::user();
        if ($payment->collected_by !== $user->id) {
            abort_unless($user->seesAllBranches() || $payment->branch_id === ($user->branch_id ?? -1), 403);
            foreach ($payment->studies as $study) {
                Gate::authorize('view', $study);
            }
        }

        // Folio de nota de venta: asignación transaccional, idempotente.
        $folios->ensureFolio($payment);

        // Folio de integridad VERIFICABLE: la nota de venta que el
        // paciente recibe físicamente debe poder comprobarla un tercero en /verificar,
        // no con el "No. {receipt_folio}" adivinable de @section('doc_folio'). Se sella
        // el pago (verdad del cobro, ya persistida) y el partial imprime folio + QR.
        // Idempotente: solo se sella si aún no tiene sello, para que reimprimir el
        // recibo NO genere un folio distinto cada vez (mismo criterio que ensureFolio).
        $sealService = app(\App\Services\DocumentSealService::class);
        $sealHash = $sealService->hashFor($payment)
            ?? $sealService->seal($payment, $this->receiptSealPayload($payment))->seal_hash;

        // Desglose de servicios: cada payment_category es una línea (P.Unit s/IVA).
        // Cant = 1 por categoría (se cobra por estudio/categoría individual).
        $lines = $payment->categories->map(function ($cat) {
            return [
                'concept' => $cat->studyType?->name ?? 'Servicio',
                'unit_price' => (float) $cat->amount, // s/IVA, ya con descuento prorrateado
                'quantity' => 1,
                'amount' => (float) $cat->amount,
            ];
        });

        // Paciente y médico tratante: los del primer estudio asociado al pago.
        $firstStudy = $payment->studies->first();
        $patient = $firstStudy?->patient;
        $referringDoctor = $firstStudy?->doctor;

        return view('print.payment-receipt', [
            'payment' => $payment,
            'lines' => $lines,
            'patient' => $patient,
            'referringDoctor' => $referringDoctor,
            // Montos derivados estrictamente de lo guardado:
            // subtotal s/IVA es la suma de categorías ANTES de descuento.
            'grossSubtotal' => (float) $payment->subtotal,
            'discount' => (float) $payment->discount_amount,
            'tax' => (float) $payment->tax,
            'total' => (float) $payment->total,
            // Sello de integridad: el partial imprime folio + QR solo si hay sello.
            'sealHash' => $sealHash,
        ]);
    }

    /**
     * Payload canónico del sello de la nota de venta: la verdad del cobro ya
     * persistida server-side (montos, folio, forma de pago). NUNCA incluye datos
     * del cliente. El verificador público recomputa este hash para detectar que el
     * documento no fue alterado (NOM-004: integridad verificable). Los montos van
     * como string (columnas decimal:2) para un hash canónico estable.
     */
    private function receiptSealPayload(Payment $payment): array
    {
        return [
            'doc' => 'payment_receipt',
            'payment_id' => $payment->id,
            'receipt_folio' => (string) $payment->receipt_folio,
            'subtotal' => (string) $payment->subtotal,
            'discount_amount' => (string) $payment->discount_amount,
            'tax' => (string) $payment->tax,
            'total' => (string) $payment->total,
            'payment_method' => (string) $payment->payment_method,
        ];
    }

    /**
     * Store a new payment (Checkout/Cobro POS).
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'study_ids' => 'required|array|min:1',
            'study_ids.*' => 'exists:studies,id',
            // Forma de pago única (compatibilidad). Si llega `tenders`, se ignora.
            'payment_method' => ['nullable', \Illuminate\Validation\Rule::in(PaymentMethod::values())],
            'card_last4' => 'nullable|digits:4',
            'card_bank' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:100',
            // Formas de pago MÚLTIPLES (split): una por forma.
            'tenders' => 'nullable|array|min:1',
            'tenders.*.method' => ['required_with:tenders', \Illuminate\Validation\Rule::in(PaymentMethod::values())],
            'tenders.*.amount' => 'required_with:tenders|numeric|min:0.01',
            'tenders.*.card_last4' => 'nullable|digits:4',
            'tenders.*.card_bank' => 'nullable|string|max:100',
            'tenders.*.reference' => 'nullable|string|max:100',
            'discount_type' => 'required|in:pesos,percentage',
            'discount_amount' => 'required|numeric|min:0',
            // Motivo de descuento (catálogo discount_reasons). Se exige si hay descuento (abajo).
            'discount_reason_id' => 'nullable|exists:discount_reasons,id',
            // Importe recibido (efectivo): opcional; el cambio se calcula server-side.
            'amount_tendered' => 'nullable|numeric|min:0',
            'billing_folio' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ], [
            'card_last4.required_if' => 'Captura los últimos 4 dígitos de la tarjeta.',
            'card_bank.required_if' => 'Selecciona el banco de la tarjeta.',
        ]);

        $user = Auth::user();
        $studyIds = $validated['study_ids'];

        DB::beginTransaction();

        try {
            // 1. Verify studies are not already paid
            $studies = Study::whereIn('id', $studyIds)->with(['costs', 'studyTypes'])->get();
            foreach ($studies as $study) {
                if ($study->isPaid()) {
                    throw new \Exception("El estudio ID #{$study->id} ya cuenta con un pago registrado.");
                }
            }

            // 2. Strict Server-Side Pricing Recalculation
            // Defensa: si el total persistido de un estudio es $0 (tarifa que faltaba al agendar y
            // se corrigió en el catálogo después, sin volver a guardar el estudio en Lista de
            // Trabajo), se reconstruyen sus costos contra la tarifa vigente antes de cobrar. Evita
            // cobrar $0 por un servicio que sí tiene precio.
            $costService = app(\App\Services\StudyCostService::class);
            foreach ($studies as $study) {
                if ((float) $study->costs->sum('price') <= 0.0) {
                    $study->costs()->delete();
                    $costService->build($study, $study->studyTypes->pluck('id')->all(), (int) $study->payer_id);
                    $study->load('costs');
                }
            }

            $subtotal = 0.0;
            $costsByStudyAndType = [];

            foreach ($studies as $study) {
                foreach ($study->costs as $cost) {
                    $subtotal += (float) $cost->price;
                    $costsByStudyAndType[] = [
                        'study_type_id' => $cost->study_type_id,
                        'price' => (float) $cost->price,
                    ];
                }
            }

            if ($subtotal <= 0) {
                throw new \Exception("El subtotal calculado para los estudios seleccionados es de $0.00. No se puede cobrar.");
            }

            // Calculate discount amount in pesos (un-disclaiming percentages)
            $discountInput = (float) $validated['discount_amount'];
            $discountAmountReal = 0.0;

            if ($validated['discount_type'] === 'percentage') {
                $discountAmountReal = $subtotal * ($discountInput / 100.0);
            } else {
                $discountAmountReal = $discountInput;
            }

            // Clamp discount to avoid negative totals
            if ($discountAmountReal > $subtotal) {
                $discountAmountReal = $subtotal;
            }

            // Si hay descuento, el motivo (catálogo discount_reasons) es obligatorio.
            $discountReasonId = $validated['discount_reason_id'] ?? null;
            if ($discountAmountReal > 0 && ! $discountReasonId) {
                throw new \Exception('Selecciona el motivo del descuento.');
            }
            if ($discountAmountReal <= 0) {
                $discountReasonId = null; // sin descuento, sin motivo
            }

            // Net amount without IVA
            $netSubtotal = $subtotal - $discountAmountReal;

            // Recalculate 16% IVA tax and total strictly server side (redondeo a 2 decimales)
            $tax = round($netSubtotal * 0.16, 2);
            $total = round($netSubtotal * 1.16, 2);

            // Importe recibido y cambio (efectivo). El cambio se deriva server-side;
            // NUNCA se confía en el cliente. Si no se capturó importe, queda NULL.
            $tendered = (isset($validated['amount_tendered']) && $validated['amount_tendered'] !== null && $validated['amount_tendered'] !== '')
                ? (float) $validated['amount_tendered'] : null;
            $changeGiven = ($tendered !== null && $tendered > $total) ? round($tendered - $total, 2) : ($tendered !== null ? 0.0 : null);

            // Formas de pago. Por defecto, la única `payment_method`. Si llega `tenders`
            // (split), se valida que la suma cubra el total y se deriva la forma dominante.
            $tenders = $validated['tenders'] ?? null;
            $primaryMethod = $validated['payment_method'] ?? null;
            $primaryCardLast4 = $validated['card_last4'] ?? null;
            $primaryCardBank = $validated['card_bank'] ?? null;
            $primaryReference = $validated['reference'] ?? null;

            if (is_array($tenders) && count($tenders) > 0) {
                $sumTenders = 0.0;
                foreach ($tenders as $t) {
                    $sumTenders += (float) $t['amount'];
                    // Tarjeta exige últimos 4 + banco.
                    if (in_array($t['method'], ['debito', 'credito'], true) && (empty($t['card_last4']) || empty($t['card_bank']))) {
                        throw new \Exception('La forma "tarjeta" requiere los últimos 4 dígitos y el banco.');
                    }
                }
                $sumTenders = round($sumTenders, 2);
                if ($sumTenders + 0.009 < round($total, 2)) {
                    throw new \Exception('Las formas de pago suman $' . number_format($sumTenders, 2) . ', menor al total de $' . number_format($total, 2) . '.');
                }
                $dominant = collect($tenders)->sortByDesc(fn ($t) => (float) $t['amount'])->first();
                $primaryMethod = $dominant['method'];
                $primaryCardLast4 = $dominant['card_last4'] ?? null;
                $primaryCardBank = $dominant['card_bank'] ?? null;
                $primaryReference = $dominant['reference'] ?? null;
                $tendered = $sumTenders;
                $changeGiven = round($sumTenders - $total, 2);
            }

            if (! $primaryMethod) {
                throw new \Exception('Selecciona una forma de pago.');
            }

            // 3. Resolve Branch
            // Prioritize receptor branch, or fallback to first study's branch
            $branchId = $user->branch_id ?? $studies->first()->branch_id;

            // 4. Create Main Payment Record (with tax / c/IVA)
            // El folio de nota de venta se asigna aquí mismo, dentro de la
            // transacción del cobro: si el cobro se revierte, el folio también.
            $payment = Payment::create([
                'branch_id' => $branchId,
                'collected_by' => $user->id,
                'payment_method' => $primaryMethod,
                'card_last4' => $primaryCardLast4,
                'card_bank' => $primaryCardBank,
                'reference' => $primaryReference,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount_amount' => $discountAmountReal,
                'discount_type' => $validated['discount_type'],
                'discount_reason_id' => $discountReasonId,
                'total' => $total,
                'amount_tendered' => $tendered,
                'change_given' => $changeGiven,
                'receipt_folio' => app(ReceiptFolioService::class)->next(),
                'billing_folio' => $validated['billing_folio'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            // 5. Link Studies to Payment (payment_study pivot)
            $payment->studies()->attach($studyIds);

            // 5b. Formas de pago (payment_tenders). Split si llegó `tenders`; si no,
            // una sola fila con la forma única (consistencia para el corte/recibo).
            if (is_array($tenders) && count($tenders) > 0) {
                foreach ($tenders as $t) {
                    \App\Models\PaymentTender::create([
                        'payment_id' => $payment->id,
                        'method' => $t['method'],
                        'amount' => (float) $t['amount'],
                        'card_last4' => $t['card_last4'] ?? null,
                        'card_bank' => $t['card_bank'] ?? null,
                        'reference' => $t['reference'] ?? null,
                    ]);
                }
            } else {
                \App\Models\PaymentTender::create([
                    'payment_id' => $payment->id,
                    'method' => $primaryMethod,
                    'amount' => $total,
                    'card_last4' => $primaryCardLast4,
                    'card_bank' => $primaryCardBank,
                    'reference' => $primaryReference,
                ]);
            }

            // 6. Record Category payments s/IVA applying proportional discount
            // Formula: category_amount = base_price * (1 - total_discount / total_subtotal)
            // This guarantees Sum(payment_categories.amount) = subtotal - discount_amount_real
            // And Sum(payment_categories.amount) * 1.16 = total. Absolute perfection.
            $discountFactor = $subtotal > 0 ? (($subtotal - $discountAmountReal) / $subtotal) : 1.0;

            foreach ($costsByStudyAndType as $item) {
                $discountedAmountS_IVA = $item['price'] * $discountFactor;

                PaymentCategory::create([
                    'payment_id' => $payment->id,
                    'study_type_id' => $item['study_type_id'],
                    'amount' => $discountedAmountS_IVA,
                ]);
            }

            // 7. Register Cash Drawer Entry (IncomeEntry)
            IncomeEntry::create([
                'payment_id' => $payment->id,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'amount' => $total,
                'concept' => "Cobro POS - Estudios #" . implode(', #', $studyIds),
                'type' => 3, // Study Payment category
                'entry_date' => Carbon::now(),
            ]);

            // NOTA (ciclo RIS, regla de producto): el PAGO NO mueve el estado clínico.
            // "Para entrega" solo lo pone la aprobación de la interpretación — el
            // estado de cobro vive en la columna Pago (derivada de payments).

            // 8. Log activity to Audit Trail
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'POS_CHECKOUT',
                'study_id' => $studies->first()->id, // Anchor to primary study
                'description' => "Cobro POS exitoso. Pago ID #{$payment->id} de $" . number_format($total, 2) . " para estudios: #" . implode(', #', $studyIds) . " con método: {$payment->payment_method}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'new_values' => [
                    'payment_id' => $payment->id,
                    'subtotal' => $subtotal,
                    'discount' => $discountAmountReal,
                    'tax' => $tax,
                    'total' => $total,
                ]
            ]);

            DB::commit();

            return redirect()->back()->with('success', "Pago registrado. Nota de venta folio #{$payment->receipt_folio}.");

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors([
                'error' => 'Error al procesar el pago: ' . $e->getMessage()
            ]);
        }
    }
}
