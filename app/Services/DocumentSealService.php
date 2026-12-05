<?php

namespace App\Services;

use App\Models\DocumentSeal;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Sellado criptográfico de documentos clínicos (NOM-004: integridad verificable).
 * - seal(): SHA-256 del payload canónico (JSON con claves ordenadas) encadenado
 *   al sello inmediatamente anterior (prev_hash) → tamper-evident.
 * - verify(): recalcula el hash del documento actual y lo compara con el sellado.
 */
class DocumentSealService
{
    /** Hash canónico: JSON con claves ordenadas y sin flotantes ambiguos. */
    public function contentHash(array $payload): string
    {
        ksort($payload);
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function seal(Model $document, array $payload): DocumentSeal
    {
        $contentHash = $this->contentHash($payload);
        $prev = DocumentSeal::orderByDesc('id')->first();
        $sealedAt = Carbon::now();

        $sealHash = hash('sha256', implode('|', [
            $contentHash,
            $prev?->seal_hash ?? 'GENESIS',
            $document::class,
            $document->getKey(),
            (string) Auth::id(),
            $sealedAt->toIso8601String(),
        ]));

        return DocumentSeal::create([
            'sealable_type' => $document::class,
            'sealable_id' => $document->getKey(),
            'algorithm' => 'sha256',
            'content_hash' => $contentHash,
            'prev_hash' => $prev?->seal_hash,
            'seal_hash' => $sealHash,
            'signed_by' => Auth::id(),
            'sealed_at' => $sealedAt,
        ]);
    }

    /**
     * Último `seal_hash` de un documento sellado, o null si no tiene sello.
     * Fuente única para imprimir el "Folio de integridad" en los impresos
     * (mismo dato que consume el verificador público /verificar).
     */
    public function hashFor(Model $document): ?string
    {
        return DocumentSeal::where('sealable_type', $document::class)
            ->where('sealable_id', $document->getKey())
            ->latest('id')
            ->value('seal_hash');
    }

    /**
     * Mapa id => seal_hash (último por documento) para una colección del mismo
     * tipo, en una sola consulta (evita N+1 al imprimir varios documentos).
     */
    public function hashesFor(string $sealableType, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return DocumentSeal::where('sealable_type', $sealableType)
            ->whereIn('sealable_id', $ids)
            ->orderBy('id')
            ->pluck('seal_hash', 'sealable_id')
            ->all();
    }

    /**
     * Folio impreso: prefijo de 16 caracteres del `seal_hash`, en mayúsculas.
     * Es el mismo folio que el usuario teclea y que acepta
     * DocumentVerificationController (normaliza a minúsculas y matchea `like`).
     * Fuente ÚNICA del folio, compartida por el partial de impreso y el QR.
     */
    public static function folioFor(string $sealHash): string
    {
        return strtoupper(substr($sealHash, 0, 16));
    }

    /**
     * QR de verificación en SVG (bacon-qr-code, PHP puro — sin Imagick/Chromium)
     * embebido como data URI para que dompdf lo rasterice en el impreso. Apunta al
     * verificador público /verificar/{folio}, derivado SERVER-SIDE del `seal_hash`
     * real (no un id secuencial adivinable). Con esto el folio de integridad es
     * ESCANEABLE en todos los impresos que incluyen el partial, no solo tecleable.
     * Devuelve null si el documento no tiene sello (mismo criterio que el folio).
     */
    public static function folioQrDataUri(?string $sealHash): ?string
    {
        if (empty($sealHash)) {
            return null;
        }

        $url = route('results.verify', ['folio' => self::folioFor($sealHash)]);

        $renderer = new ImageRenderer(
            new RendererStyle(220, 1),
            new SvgImageBackEnd()
        );
        $svg = (new Writer($renderer))->writeString($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** ¿El documento actual coincide con lo que se selló? */
    public function verify(Model $document, array $payload): ?bool
    {
        $seal = DocumentSeal::where('sealable_type', $document::class)
            ->where('sealable_id', $document->getKey())
            ->orderByDesc('id')->first();

        if (! $seal) {
            return null; // sin sello (documento previo a esta capacidad)
        }

        return hash_equals($seal->content_hash, $this->contentHash($payload));
    }
}
