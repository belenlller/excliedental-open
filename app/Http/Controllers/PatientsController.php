<?php

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PatientsController extends Controller
{
    /**
     * Display a list of clinical patients.
     */
    public function index(Request $request): Response
    {
        $search = $request->input('search');

        if ($search) {
            // Búsqueda vía Scout (Meilisearch o database engine según SCOUT_DRIVER).
            // withCount añade la cantidad de estudios al hidratar; full_name y age
            // se serializan vía $appends del modelo.
            $patients = Patient::search($search)
                ->query(fn ($q) => $q->withCount('studies'))
                ->paginate(15)
                ->withQueryString();
        } else {
            $patients = Patient::withCount('studies')
                ->orderBy('paternal_last_name')
                ->orderBy('first_name')
                ->paginate(15)
                ->withQueryString();
        }

        return Inertia::render('Patients', [
            'patients' => $patients,
            'filters' => [
                'search' => $search,
            ]
        ]);
    }

    /**
     * Store or update a patient.
     */
    public function store(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:patients,id',
            'first_name' => 'required|string|max:100',
            'paternal_last_name' => 'required|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'gender' => 'required|in:M,F,O',
            'curp' => 'nullable|string|max:18',
            'birth_date' => 'required|date',
            'state' => 'required|string|max:100',
            'municipality' => 'required|string|max:100',
            'address' => 'nullable|string|max:500',
            'phone_primary' => 'required|string|max:20',
            'phone_secondary' => 'nullable|string|max:20',
            'occupation' => 'nullable|string|max:150',
            'civil_status' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
            'referred_by' => 'nullable|string|max:255',
            'medical_history' => 'nullable|array',
        ]);

        Patient::updateOrCreate(
            ['id' => $request->id],
            $request->all()
        );

        return redirect()->back()->with('success', 'Paciente guardado exitosamente.');
    }

    /**
     * Alta rápida desde la agenda (botón del modal de cita).
     * Captura mínima: nombre, apellido y teléfono; lo demás se completa cuando el
     * paciente llega (GUARDAR de recepción). Devuelve JSON para seleccionarlo
     * de inmediato en el autocomplete del modal.
     */
    public function quickStore(Request $request)
    {
        // Cierre de auditoría: estaba solo con 'auth' — cualquier autenticado (p. ej.
        // DEPENDENCIA) podía crear pacientes. Lo usan recepción/admin (ver-pacientes)
        // y el modal de AgendaQX (médicos/quirúrgicos, que no ven Pacientes).
        abort_unless(
            $request->user()->can('ver-pacientes') || $request->user()->can('ver-agenda-qx'),
            403
        );

        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'paternal_last_name' => 'required|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'phone_primary' => 'required|string|max:20',
            'birth_date' => 'nullable|date|before_or_equal:today',
            'gender' => 'nullable|in:M,F,O',
        ]);

        $patient = Patient::create([
            ...$validated,
            'gender' => $validated['gender'] ?? 'O',
            // Defaults geográficos de la clínica; se corrigen al verificar datos en recepción.
            'state' => 'CHIHUAHUA',
            'municipality' => 'CHIHUAHUA',
        ]);

        return response()->json([
            'id' => $patient->id,
            'full_name' => $patient->full_name,
            'age' => $patient->age,
            'birth_date' => $patient->birth_date?->toDateString(),
            'phone_primary' => $patient->phone_primary,
            'studies_count' => 0,
            'label' => "{$patient->full_name} · " . ($patient->age !== null ? "{$patient->age} años · " : '')
                . "{$patient->phone_primary} · paciente nuevo",
        ], 201);
    }

    public function history(Request $request, $id = null)
    {
        $id = $id ?? $request->query('id');
        if (!$id) {
            return response()->json(['error' => 'ID de paciente requerido.'], 400);
        }
        $patient = Patient::findOrFail($id);
        \Illuminate\Support\Facades\Gate::authorize('view', $patient);

        // Solo lo que muestra la ventana del historial. Antes iban la ficha completa del paciente y
        // los pagos de cada estudio (últimos dígitos de tarjeta, banco, referencia) a cualquiera con
        // la pantalla Pacientes, incluido personal que no cobra.
        $studies = Study::with(['branch:id,name', 'studyTypes:id,name', 'costs'])
            ->where('patient_id', $patient->id)
            ->orderBy('study_date', 'desc')
            ->get()
            ->map(fn (Study $study) => [
                'id' => $study->id,
                'study_date' => $study->study_date,
                'status' => $study->status,
                'branch' => $study->branch ? ['id' => $study->branch->id, 'name' => $study->branch->name] : null,
                'study_types' => $study->studyTypes->map(fn ($type) => ['id' => $type->id, 'name' => $type->name])->values(),
                'total_price' => $study->totalPrice(),
            ]);

        return response()->json([
            'patient' => $patient->only(['id', 'first_name', 'paternal_last_name', 'maternal_last_name']),
            'studies' => $studies,
        ]);
    }

    /**
     * Autocomplete de pacientes (Scout) — compartido por agenda, agenda-qx y la
     * captura de procedimientos. Devuelve datos enriquecidos para prellenar formularios.
     */
    public function autocomplete(Request $request)
    {
        $search = $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $patients = Patient::search($search)
            ->query(fn ($q) => $q->withCount('studies'))
            ->take(10)
            ->get()
            ->map(function ($patient) {
                return [
                    'id' => $patient->id,
                    'first_name' => $patient->first_name,
                    'paternal_last_name' => $patient->paternal_last_name,
                    'maternal_last_name' => $patient->maternal_last_name,
                    'full_name' => $patient->fullName,
                    'gender' => $patient->gender,
                    'birth_date' => $patient->birth_date ? $patient->birth_date->toDateString() : null,
                    'age' => $patient->age,
                    'studies_count' => $patient->studies_count,
                    'email' => $patient->email,
                    'phone_primary' => $patient->phone_primary,
                    'phone_secondary' => $patient->phone_secondary,
                    'address' => $patient->address,
                    'state' => $patient->state,
                    'municipality' => $patient->municipality,
                    'civil_status' => $patient->civil_status,
                    'occupation' => $patient->occupation,
                    'label' => "{$patient->fullName} · {$patient->age} años · "
                        . ($patient->birth_date ? $patient->birth_date->format('d/m/Y') : 's/f')
                        . " · {$patient->studies_count} estudios",
                ];
            });

        return response()->json($patients);
    }

    /**
     * Autocomplete de médicos (referente / cirujano).
     */
    public function autocompleteDoctors(Request $request)
    {
        $search = $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $doctors = Doctor::active()
            ->where('name', 'like', "%{$search}%")
            ->orWhere('specialty', 'like', "%{$search}%")
            ->limit(10)
            ->get()
            ->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'name' => $doc->name,
                    'label' => "{$doc->name} ({$doc->specialty})",
                ];
            });

        return response()->json($doctors);
    }
}
