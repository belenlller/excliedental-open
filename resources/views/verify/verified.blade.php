{{--
    Resultado POSITIVo de verificación. PHI-safe: solo metadatos del sello.
    Variables: $seal (DocumentSeal), $docLabel (string), $signer (User|null).
--}}
@extends('verify.layout')

@section('title', 'Documento auténtico')

@section('content')
    <span class="badge ok">✓ Documento auténtico</span>
    <h1 style="margin-top:10px;">Sello verificado</h1>
    <p class="muted">
        El folio corresponde a un documento sellado por esta institución y su sello de integridad
        es válido conforme a la NOM-004-SSA3-2012.
    </p>

    <table class="meta">
        <tr>
            <td><span class="label">Tipo de documento</span><br>{{ $docLabel }}</td>
            <td><span class="label">Fecha de sellado</span><br>{{ optional($seal->sealed_at)->format('d/m/Y H:i') ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Firmado por</span><br>{{ $signer?->name ?? '—' }}</td>
            <td><span class="label">Cédula profesional</span><br>{{ $signer?->professional_id ?? '—' }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="label">Algoritmo de sello</span><br>{{ strtoupper($seal->algorithm) }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="label">Folio de integridad</span><br><code>{{ strtoupper($seal->seal_hash) }}</code></td>
        </tr>
    </table>

    <hr class="divider">
    <p class="muted" style="font-size:12px;">
        Esta verificación confirma la autenticidad e integridad del sello del documento. No revela
        el contenido clínico ni la identidad del paciente. Para consultar un resultado, utilice el
        enlace personal que le proporcionó la clínica.
    </p>
@endsection
