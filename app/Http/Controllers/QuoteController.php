<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Cotizaciones / presupuestos (documento comercial NO vinculante). Los totales (IVA 16%) se
 * recalculan SIEMPRE en el servidor a partir de cantidad × precio unitario; nunca del cliente.
 *
 * Cada cotización nace en la unidad de quien la captura (`branch_id`). Quien no ve todas las
 * unidades solo lista, cambia, borra e imprime las de la suya (User::scopedBranch/reachesBranch,
 * el mismo candado que la agenda, el inventario y los procedimientos); una ajena responde 403.
 */
class QuoteController extends Controller
{
    private const IVA = 0.16;

    public function index(Request $request)
    {
        $branchId = $request->user()->scopedBranch();
        $quotes = Quote::with('creator:id,name')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->withCount('items')
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (Quote $q) => [
                'id' => $q->id,
                'client_name' => $q->client_name,
                'status' => $q->status,
                'status_label' => Quote::STATUSES[$q->status] ?? $q->status,
                'valid_until' => optional($q->valid_until)->format('d/m/Y'),
                'total' => (float) $q->total,
                'items_count' => $q->items_count,
                'created_at' => $q->created_at->format('d/m/Y'),
                'creator' => $q->creator?->name,
            ]);

        return Inertia::render('Quotes', [
            'quotes' => $quotes,
            'statuses' => Quote::STATUSES,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'client_name' => 'required|string|max:255',
            'patient_id' => 'nullable|exists:patients,id',
            'valid_until' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        DB::transaction(function () use ($data, $request) {
            // Recálculo server-side (verdad financiera): nunca se toman montos del cliente.
            $subtotal = 0.0;
            $lines = [];
            foreach ($data['items'] as $it) {
                $lineTotal = round((float) $it['quantity'] * (float) $it['unit_price'], 2);
                $subtotal += $lineTotal;
                $lines[] = [
                    'description' => $it['description'],
                    'quantity' => $it['quantity'],
                    'unit_price' => $it['unit_price'],
                    'line_total' => $lineTotal,
                ];
            }
            $subtotal = round($subtotal, 2);
            $tax = round($subtotal * self::IVA, 2);

            $quote = Quote::create([
                'branch_id' => $request->user()->branch_id,
                'patient_id' => $data['patient_id'] ?? null,
                'client_name' => $data['client_name'],
                'status' => 'borrador',
                'valid_until' => $data['valid_until'] ?? null,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => round($subtotal + $tax, 2),
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);
            $quote->items()->createMany($lines);
        });

        return back()->with('success', 'Cotización creada.');
    }

    public function updateStatus(Request $request, Quote $quote)
    {
        abort_unless($request->user()->reachesBranch($quote->branch_id), 403);
        $data = $request->validate([
            'status' => ['required', 'in:' . implode(',', array_keys(Quote::STATUSES))],
        ]);
        $quote->update(['status' => $data['status']]);

        return back()->with('success', 'Estatus actualizado.');
    }

    public function destroy(Quote $quote)
    {
        abort_unless(Auth::user()->reachesBranch($quote->branch_id), 403);
        $quote->delete();

        return back()->with('success', 'Cotización eliminada.');
    }

    public function print(Request $request, Quote $quote)
    {
        abort_unless($request->user()->reachesBranch($quote->branch_id), 403);
        $quote->load('items', 'patient');

        return view('print.quote', compact('quote'));
    }
}
