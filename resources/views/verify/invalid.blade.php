{{--
    Resultado NEGATIVO / neutro de verificación. Se sirve con HTTP 404 tanto
    para folio inexistente como para folio con sello manipulado: no da pistas para distinguir casos.
    Variable: $folio (lo tecleado, escapado por Blade).
--}}
@extends('verify.layout')

@section('title', 'No verificable')

@section('content')
    <span class="badge no">✗ No verificable</span>
    <h1 style="margin-top:10px;">No pudimos verificar este folio</h1>
    <p class="muted">
        El folio <code>{{ $folio }}</code> no corresponde a ningún documento sellado por esta
        institución, o el sello no es válido. Verifique que lo haya tecleado correctamente.
    </p>
    <p class="muted">
        Si el problema persiste, comuníquese con la clínica que emitió el documento.
    </p>
    <hr class="divider">
    <a href="{{ url('/verificar') }}" class="accent">Intentar con otro folio</a>
@endsection
