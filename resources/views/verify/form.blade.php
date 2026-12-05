{{--
    Landing + formulario de verificación. El impreso trae el "Folio de
    integridad"; aquí se teclea para comprobar autenticidad. GET simple → ?folio=... (sin CSRF,
    idempotente). throttle en la ruta.
--}}
@extends('verify.layout')

@section('title', 'Verificar un documento')

@section('content')
    <h1>Verificar un documento</h1>
    <p class="muted">
        Introduzca el <strong>Folio de integridad</strong> impreso en su documento clínico para
        comprobar que fue emitido y sellado por esta institución y que no ha sido alterado.
    </p>
    <form method="GET" action="{{ url('/verificar') }}" style="margin-top:16px;">
        <label class="label" for="folio">Folio de integridad</label>
        <input type="text" id="folio" name="folio" autocomplete="off" spellcheck="false"
               placeholder="Ej. 3F9A1C4B7E2D8056" maxlength="64" value="{{ old('folio') }}">
        <button type="submit">Verificar</button>
    </form>
    <p class="muted" style="font-size:12px; margin-top:16px;">
        Esta comprobación no requiere datos personales y no muestra información del paciente.
    </p>
@endsection
