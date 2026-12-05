<?php

namespace App\Http\Controllers;

use App\Models\DocumentSeal;
use Illuminate\Http\Request;

/**
 * Portal público de verificación de integridad.
 *
 * Superficie PÚBLICA, SIN sesión, que permite a cualquier persona que sostiene un
 * impreso clínico (Hoja de Interpretación, nota, receta…) comprobar que el "Folio de
 * integridad" impreso corresponde a un documento realmente sellado por la clínica y
 * que el eslabón de sello NO fue alterado (NOM-004: integridad verificable).
 *
 * PHI-safe por diseño: NUNCA revela paciente, hallazgos ni contenido clínico. Solo
 * confirma autenticidad y muestra metadatos no sensibles (tipo de documento, algoritmo,
 * fecha de sellado, médico firmante y su cédula — datos que ya van en el propio impreso).
 *
 * A diferencia del portal de resultados (results.token), el folio NO expira y NO es de un
 * solo uso: un impreso debe poder verificarse indefinidamente. Por eso NO consume tokens
 * ni marca `used_at`; solo lee la cadena de sellos (append-only, nunca editada).
 *
 * La ruta lleva `throttle` en routes/web.php (mismo patrón anti-abuso que password.email).
 */
class DocumentVerificationController extends Controller
{
    /** Longitud del folio impreso (prefijo del seal_hash, ver interpretation-pdf.blade.php). */
    private const FOLIO_MIN = 8;

    /** Etiqueta legible del tipo de documento (white-label, sin nombre de clínica). */
    private const DOC_LABELS = [
        'Interpretation' => 'Hoja de Interpretación / Resultado',
        'ClinicalNote' => 'Nota clínica',
        'Prescription' => 'Receta médica',
        'SurgicalNote' => 'Nota postquirúrgica',
        'ConsentForm' => 'Consentimiento informado',
        'Payment' => 'Nota de venta / recibo de pago',
        // El estado de cuenta es un snapshot derivado: se sella el ancla `Patient`.
        'Patient' => 'Estado de cuenta',
    ];

    public function show(Request $request, ?string $folio = null)
    {
        // El folio llega por ruta (/verificar/ABC123) o por el formulario (?folio=ABC123).
        $folio = trim($folio ?? (string) $request->query('folio', ''));

        if ($folio === '') {
            return response()->view('verify.form');
        }

        // El impreso usa strtoupper(substr(seal_hash,0,16)); el seal_hash es hex minúscula.
        // Se normaliza y se acepta solo el alfabeto hex para no lanzar consultas basura.
        $needle = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $folio));

        if (strlen($needle) < self::FOLIO_MIN || ! ctype_xdigit($needle)) {
            return response()->view('verify.invalid', ['folio' => $folio], 404);
        }

        $seal = DocumentSeal::where('seal_hash', 'like', $needle . '%')
            ->latest('id')
            ->first();

        // Se recalcula el seal_hash desde los campos guardados: si el registro del sello
        // fue alterado, el hash deja de cuadrar y NO se declara auténtico.
        if (! $seal || ! $this->sealRecordIntact($seal)) {
            return response()->view('verify.invalid', ['folio' => $folio], 404);
        }

        $seal->loadMissing('signer');

        return response()->view('verify.verified', [
            'seal' => $seal,
            'docLabel' => $this->docLabel($seal->sealable_type),
            'signer' => $seal->signer,
        ]);
    }

    /**
     * Recalcula el seal_hash desde los campos almacenados (mismo algoritmo que
     * DocumentSealService::seal) y lo compara: detecta manipulación del propio sello.
     */
    private function sealRecordIntact(DocumentSeal $seal): bool
    {
        $recomputed = hash('sha256', implode('|', [
            $seal->content_hash,
            $seal->prev_hash ?? 'GENESIS',
            $seal->sealable_type,
            $seal->sealable_id,
            (string) $seal->signed_by,
            optional($seal->sealed_at)->toIso8601String(),
        ]));

        return hash_equals($seal->seal_hash, $recomputed);
    }

    private function docLabel(string $sealableType): string
    {
        $base = class_basename($sealableType);

        return self::DOC_LABELS[$base] ?? 'Documento clínico';
    }
}
