{{-- Folio de integridad verificable (NOM-004): prefijo del seal_hash del documento
     sellado + URL del portal público de verificación + QR escaneable al mismo folio.
     Solo se imprime si el documento tiene sello. `$sealHash` = último seal_hash
     (ver DocumentSealService::hashFor). El QR y el folio salen de la MISMA fuente
     (DocumentSealService::folioFor / folioQrDataUri) → 1 punto de cambio, N impresos. --}}
@if (!empty($sealHash))
    @php($__folioQr = \App\Services\DocumentSealService::folioQrDataUri($sealHash))
    <table style="width:auto; margin:1px 0 0 0; border-collapse:collapse;"><tr>
        @if ($__folioQr)
            <td style="width:52px; vertical-align:top; padding:0 6px 0 0;">
                <img src="{{ $__folioQr }}" alt="Código QR de verificación de autenticidad" style="width:48px; height:48px;">
            </td>
        @endif
        <td style="vertical-align:top;">
            <p style="font-size:7px; color:#8a93a3; margin:1px 0 0 0;">Folio de integridad: {{ \App\Services\DocumentSealService::folioFor($sealHash) }}</p>
            <p style="font-size:7px; color:#8a93a3; margin:1px 0 0 0;">Escanee el código o verifique la autenticidad de este documento en {{ url('/verificar') }} con el folio de arriba.</p>
        </td>
    </tr></table>
@endif
