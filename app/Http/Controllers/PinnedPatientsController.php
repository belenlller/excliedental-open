<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\User;
use App\Models\UserPinnedPatient;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Seguimientos Activos": pacientes fijados por-usuario, servidos al atajo
 * global del header (ícono de pin presente en TODAS las pantallas).
 *
 * Seguridad (marco #4, sin IDOR):
 *  - `index` devuelve SOLO los pines del usuario autenticado (scope por `user_id`).
 *  - `store` autoriza con PatientPolicy::view → un usuario no puede fijar (ni así
 *    filtrar el nombre de) un paciente que no le corresponde.
 *  - `destroy`/`update` verifican ownership del pin (`user_id`) antes de tocarlo.
 *
 * El color del nivel se resuelve AQUÍ (backend), no en el front, para no acoplar la
 * UI al vocabulario de estados y tolerar datos históricos con/sin acento.
 */
class PinnedPatientsController extends Controller
{
    use AuthorizesRequests;

    /** Mapa nivel → token semántico de color (el front lo pinta con su tema). */
    private const LEVELS = [
        'critico' => 'critical',
        'observacion' => 'warning',
        'estable' => 'success',
        'nuevo' => 'info',
    ];

    /** Lista ligera de los pines del usuario, con color ya resuelto. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $pinned = UserPinnedPatient::query()
            ->where('user_id', $user->id)
            ->with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (UserPinnedPatient $p) => $p->patient !== null)
            ->map(fn (UserPinnedPatient $p) => [
                'id' => $p->id,
                'patient_id' => $p->patient_id,
                'name' => $p->patient->full_name,
                'status' => $p->status,
                'level' => $this->levelFor($p->status),
                'reason' => $p->reason,
            ])
            ->values();

        return response()->json([
            'count' => $pinned->count(),
            'patients' => $pinned,
        ]);
    }

    /** Fija un paciente para el usuario actual (idempotente ante duplicado). */
    public function store(Request $request, Patient $patient): RedirectResponse
    {
        // Control a nivel de objeto: solo se fija lo que el usuario puede ver.
        $this->authorize('view', $patient);

        $data = $request->validate([
            'status' => ['nullable', 'string'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        UserPinnedPatient::firstOrCreate(
            ['user_id' => $request->user()->id, 'patient_id' => $patient->id],
            [
                'status' => $this->normalizeStatus($data['status'] ?? 'Nuevo'),
                'reason' => $data['reason'] ?? null,
            ],
        );

        return back()->with('success', 'Paciente agregado a tus seguimientos.');
    }

    /** Cambia nivel/razón de un pin propio. */
    public function update(Request $request, UserPinnedPatient $pinnedPatient): RedirectResponse
    {
        $this->ownOrForbid($pinnedPatient);

        $data = $request->validate([
            'status' => ['nullable', 'string'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $pinnedPatient->update([
            'status' => $this->normalizeStatus($data['status'] ?? $pinnedPatient->status),
            'reason' => array_key_exists('reason', $data) ? $data['reason'] : $pinnedPatient->reason,
        ]);

        return back()->with('success', 'Seguimiento actualizado.');
    }

    /** Quita un pin propio. */
    public function destroy(UserPinnedPatient $pinnedPatient): RedirectResponse
    {
        $this->ownOrForbid($pinnedPatient);
        $pinnedPatient->delete();

        return back()->with('success', 'Paciente quitado de tus seguimientos.');
    }

    /** 403 si el pin no es del usuario autenticado (candado anti-IDOR). */
    private function ownOrForbid(UserPinnedPatient $pinnedPatient): void
    {
        abort_unless((int) $pinnedPatient->user_id === (int) Auth::id(), 403);
    }

    /** Normaliza el estado entrante a la lista cerrada, tolerante a acentos/mayúsculas. */
    private function normalizeStatus(?string $status): string
    {
        $key = $this->deaccent($status ?? '');
        foreach (UserPinnedPatient::STATUSES as $canonical) {
            if ($this->deaccent($canonical) === $key) {
                return $canonical;
            }
        }

        return 'Nuevo';
    }

    /** Token de color para un estado dado (tolerante a acentos/grafías históricas). */
    private function levelFor(?string $status): string
    {
        return self::LEVELS[$this->deaccent($status ?? '')] ?? 'info';
    }

    /** minúsculas sin acentos, para comparar estados con grafías mixtas. */
    private function deaccent(string $value): string
    {
        return strtr(mb_strtolower(trim($value)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        ]);
    }
}
