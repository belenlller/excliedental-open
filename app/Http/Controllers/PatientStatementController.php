<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Services\DocumentSealService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Estado de cuenta por paciente (read-only): cargos (StudyCost) vs pagos (Payment, verdad
 * del cobro) por procedimiento, con saldo. No modifica nada financiero. Acceso a PHI auditado.
 */
class PatientStatementController extends Controller
{
    public function print(Request $request, Patient $patient)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $patient);
        $patient->load(['studies.costs', 'studies.payments', 'studies.studyTypes']);

        $rows = $patient->studies
            ->sortByDesc('study_date')
            ->map(function ($study) {
                $charge = (float) $study->costs->sum('price');
                $paid = (float) $study->payments->sum('total');

                return [
                    'date' => $study->study_date,
                    'folio' => $study->id,
                    'concept' => $study->studyTypes->pluck('name')->join(', ') ?: 'Procedimiento',
                    'charge' => $charge,
                    'paid' => $paid,
                    'balance' => $charge - $paid,
                ];
            })->values();

        $totals = [
            'charge' => $rows->sum('charge'),
            'paid' => $rows->sum('paid'),
            'balance' => $rows->sum('balance'),
        ];

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_STATEMENT_PRINT',
            'patient_id' => $patient->id,
            'description' => "Estado de cuenta del paciente #{$patient->id} generado",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Folio de integridad VERIFICABLE: el estado de cuenta que el
        // paciente recibe FÍSICAMENTE debe poder comprobarlo un tercero en /verificar,
        // no con el "Paciente #id" adivinable de @section('doc_folio'). A diferencia del
        // recibo (respaldado por una fila Payment), el estado de cuenta es un SNAPSHOT
        // derivado: se sella el ancla natural `Patient` con la foto financiera del corte.
        //
        // Idempotencia POR CONTENIDO (no "sellar una vez"): el estado de cuenta cambia con
        // el tiempo (nuevos cargos/pagos), así que reimprimir el MISMO snapshot reutiliza
        // su folio, pero un snapshot distinto acuña un folio nuevo. Se compara el
        // content_hash del snapshot actual contra el último sello del paciente.
        $sealService = app(DocumentSealService::class);
        $payload = $this->statementSealPayload($patient, $rows->all(), $totals);
        $contentHash = $sealService->contentHash($payload);
        $sealHash = DocumentSeal::where('sealable_type', Patient::class)
            ->where('sealable_id', $patient->id)
            ->where('content_hash', $contentHash)
            ->latest('id')
            ->value('seal_hash')
            ?? $sealService->seal($patient, $payload)->seal_hash;

        return view('print.patient-statement', compact('patient', 'rows', 'totals', 'sealHash'));
    }

    /**
     * Payload canónico del sello del estado de cuenta: la foto financiera del corte
     * (cargos vs pagos por procedimiento y totales), derivada estrictamente de lo
     * persistido (StudyCost / Payment, verdad del cobro). PHI-safe: solo lleva el
     * `patient_id` (ya es el ancla del sello) y cifras, NUNCA nombre ni datos clínicos.
     * NO incluye la marca de emisión (`now()`): el folio identifica el SNAPSHOT
     * financiero, no el instante de impresión, para que reimprimir el mismo corte dé el
     * mismo folio. Cifras como string decimal:2 para un hash canónico estable.
     */
    private function statementSealPayload(Patient $patient, array $rows, array $totals): array
    {
        $money = fn ($v) => number_format((float) $v, 2, '.', '');

        return [
            'doc' => 'patient_statement',
            'patient_id' => $patient->id,
            'rows' => array_map(fn ($r) => [
                'folio' => (string) $r['folio'],
                'charge' => $money($r['charge']),
                'paid' => $money($r['paid']),
                'balance' => $money($r['balance']),
            ], $rows),
            'total_charge' => $money($totals['charge']),
            'total_paid' => $money($totals['paid']),
            'total_balance' => $money($totals['balance']),
        ];
    }
}
