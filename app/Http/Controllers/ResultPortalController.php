<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ResultToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Portal público de resultados.
 *
 * Superficie ÚNICA que consume los `result_tokens` emitidos por el staff (QR del PDF,
 * correo, WhatsApp). Entrega PHI SIN sesión mediante magic-link opaco, por lo que:
 *
 *  - No usa Inertia: la vista es Blade standalone, para NO exponer a un invitado las
 *    props compartidas de la sesión (usuario autenticado, menús) que Inertia inyecta.
 *  - Neutralidad anti-enumeración: token inexistente, expirado, ya usado o sin reporte
 *    aprobado devuelven EXACTAMENTE la misma respuesta (`results.unavailable`, 404). Un
 *    atacante no puede distinguir "token válido pero caducado" de "token que no existe".
 *  - Un solo uso: al primer consumo válido se marca `used_at` (el andamiaje ya lo
 *    respeta en `ResultToken::isValid()` y en la reutilización de `issueFor()`).
 *  - Acceso a PHI queda en `audit_log` (append-only), con `user_id` NULL (invitado).
 *
 * La ruta lleva `throttle` en `routes/web.php` (mismo patrón que `password.email`).
 */
class ResultPortalController extends Controller
{
    public function show(Request $request, string $token)
    {
        $resultToken = ResultToken::where('token', $token)->first();

        // Neutralidad: cualquier fallo (inexistente / expirado / usado) => misma respuesta.
        if (! $resultToken || ! $resultToken->isValid()) {
            return $this->unavailable();
        }

        $study = $resultToken->study()->with('patient')->first();
        $interpretation = $study?->interpretations()
            ->where('status', 11)          // 11 = Aprobado (firmado)
            ->where('is_current', true)    // NOM-004: solo la versión vigente
            ->latest('id')
            ->first();

        if (! $study || ! $interpretation) {
            return $this->unavailable();
        }

        $interpretation->loadMissing(['studyType', 'approver', 'user']);

        // Primer consumo válido: marca de un solo uso + bitácora de acceso a PHI.
        // En una sola transacción para que el token no quede marcado si el log falla.
        DB::transaction(function () use ($resultToken, $study, $request) {
            $resultToken->forceFill(['used_at' => now()])->save();

            AuditLog::create([
                'user_id' => null, // acceso de invitado por magic-link
                'action' => 'RESULT_PORTAL_VIEW',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => "Resultado del estudio #{$study->id} consultado por el paciente vía enlace tokenizado.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->view('results.show', [
            'study' => $study,
            'patient' => $study->patient,
            'interpretation' => $interpretation,
            'signer' => $interpretation->approver ?? $interpretation->user,
        ]);
    }

    /** Respuesta neutra única (404) para todo enlace no servible. */
    private function unavailable()
    {
        return response()->view('results.unavailable', [], 404);
    }
}
