{{--
    Resultado servido por magic-link. Variables: $study, $patient, $interpretation, $signer.
    Solo la versión vigente y aprobada de la interpretación (el controlador ya lo garantiza).
--}}
@extends('results.layout')

@section('title', 'Resultado del estudio #'.$study->id)

@section('content')
    <h1>{{ $interpretation->studyType?->name ?? 'Resultado de estudio' }}</h1>
    <div class="muted">Folio #{{ $study->id }} &bull; Versión {{ $interpretation->version }} del reporte</div>

    <div class="section">
        <span class="label">Paciente</span>
        <div class="section-body">{{ $patient->full_name }}</div>
        <div class="meta-row">
            <div><span class="label">Fecha del estudio</span><br>{{ \Illuminate\Support\Carbon::parse($study->study_date)->format('d/m/Y') }}</div>
            <div><span class="label">Fecha del reporte</span><br>{{ optional($interpretation->approved_at ?? $interpretation->created_at)->format('d/m/Y H:i') ?? '—' }}</div>
        </div>
    </div>

    <hr class="divider">

    @if (!empty($interpretation->tecnica))
        <div class="section">
            <span class="label">Técnica</span>
            <div class="section-body">{{ $interpretation->tecnica }}</div>
        </div>
    @endif

    <div class="section">
        <span class="label">Hallazgos</span>
        <div class="section-body">{{ $interpretation->text }}</div>
    </div>

    @if (!empty($interpretation->impresion))
        <div class="section">
            <span class="label">Impresión</span>
            <div class="section-body">{{ $interpretation->impresion }}</div>
        </div>
    @endif

    <hr class="divider">

    <div class="section">
        <span class="label">Reporte firmado por</span>
        <div class="section-body">{{ $signer?->name ?? 'Médico responsable' }}</div>
        @if ($interpretation->approved_at)
            <div class="muted" style="font-size:12px;">Aprobado el {{ $interpretation->approved_at->format('d/m/Y H:i') }}</div>
        @endif
    </div>
@endsection
