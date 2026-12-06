<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * CEYE: cargas de esterilización con indicadores y trazabilidad carga→estudio.
 */
class CeyeController extends Controller
{
    public function storeLoad(Request $request)
    {
        $validated = $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
            'autoclave' => 'nullable|string|max:100',
            'cycle_number' => 'nullable|string|max:50',
            'load_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);
        // La carga toma la unidad de su almacén: solo se registra en un almacén de una unidad alcanzable.
        $warehouse = Warehouse::findOrFail($validated['warehouse_id']);
        abort_unless($request->user()->reachesBranch($warehouse->branch_id), 403);

        SterilizationLoad::create([
            ...$validated,
            'load_date' => Carbon::parse($validated['load_date']),
            'status' => 'pendiente',
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Carga de esterilización registrada.');
    }

    /** Resultado de los indicadores → estado de la carga. */
    public function setStatus(Request $request, int $id)
    {
        $load = $this->loadAlAlcance($request, $id);

        $validated = $request->validate([
            'chemical_indicator' => 'required|boolean',
            'biological_indicator' => 'required|boolean',
        ]);

        $status = ($validated['chemical_indicator'] && $validated['biological_indicator'])
            ? 'conforme' : 'no_conforme';

        $load->update([...$validated, 'status' => $status]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_STATUS',
            'description' => "Carga de esterilización #{$load->id} → {$status}"
                . ($status === 'no_conforme' ? ' (REVISAR procedimientos ligados)' : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', $status === 'conforme'
            ? 'Carga marcada como conforme.'
            : 'Carga NO conforme: revisa los procedimientos ligados a esta carga.');
    }

    /** Ligar la carga a un procedimiento (trazabilidad instrumental→paciente). */
    public function linkStudy(Request $request, int $id)
    {
        $load = $this->loadAlAlcance($request, $id);
        $validated = $request->validate(['study_id' => 'required|integer|exists:studies,id']);

        $study = Study::findOrFail($validated['study_id']);
        // IDOR: el gate de inventario no basta; el procedimiento destino debe estar al alcance
        // del usuario (unidad / médico asignado), si no se ligaría y bitacorizaría PHI ajena.
        Gate::authorize('view', $study);
        $load->studies()->syncWithoutDetaching([$study->id]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CEYE_LOAD_LINK',
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'description' => "Carga de esterilización #{$load->id} ligada al procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Carga ligada al procedimiento #{$study->id}.");
    }

    /**
     * IDOR: la lista de cargas se limita a la unidad de su almacén (InventoryController::index); las acciones
     * por id también. Una carga de otra unidad responde 403, con el mismo criterio que User::reachesBranch().
     */
    private function loadAlAlcance(Request $request, int $id): SterilizationLoad
    {
        $load = SterilizationLoad::with('warehouse:id,branch_id')->findOrFail($id);
        abort_unless($request->user()->reachesBranch($load->warehouse?->branch_id), 403);

        return $load;
    }
}
