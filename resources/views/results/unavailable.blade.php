{{--
    Respuesta NEUTRA: idéntica para token inexistente, expirado, ya usado o sin
    reporte aprobado. Sin pistas que permitan enumerar tokens válidos. Servida con HTTP 404.
--}}
@extends('results.layout')

@section('title', 'Enlace no disponible')

@section('content')
    <h1>Enlace no disponible</h1>
    <p class="muted">
        Este enlace de resultados no es válido, ya fue utilizado o ha expirado. Por su seguridad,
        cada enlace es de un solo uso y tiene vigencia limitada.
    </p>
    <p class="muted">
        Si necesita consultar su resultado, comuníquese con la clínica para que le envíe un nuevo enlace.
    </p>
@endsection
