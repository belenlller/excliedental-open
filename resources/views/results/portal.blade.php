{{--
    Landing informativa del portal. URL fija que el PDF imprime en su pie
    (route('results.portal')). NO tiene formulario de captura de token: el autoservicio
    (paciente solicita su enlace) está pendiente y requiere diseño explícito
    por exponer PHI sin sesión. Aquí solo se instruye al paciente a usar su enlace personal.
--}}
@extends('results.layout')

@section('title', 'Portal de resultados')

@section('content')
    <h1>Portal de resultados</h1>
    <p class="muted">
        Para consultar su resultado, abra el <strong>enlace personal</strong> que la clínica le envió
        por correo o mensaje, o escanee el código QR impreso en su documento.
    </p>
    <p class="muted">
        Cada enlace es de un solo uso y tiene vigencia limitada. Si el suyo ya no funciona,
        comuníquese con la clínica para que le envíe uno nuevo.
    </p>
@endsection
