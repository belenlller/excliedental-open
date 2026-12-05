@extends('print.layout')
@section('doc_type', 'Consentimiento Informado')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    @foreach ($records as $consent)
        <h2 class="doc-title">Consentimiento — {{ \App\Models\ConsentForm::TYPES[$consent->type] ?? ucfirst($consent->type) }}</h2>
        <div class="doc-title-underline"></div>

        <div class="section-body" style="margin-bottom:24px;">{!! nl2br(e($consent->content)) !!}</div>

        {{-- NOM-004 §10.1.1: firma del paciente/representante + DOS testigos --}}
        <table style="width:100%; margin-top:46px; page-break-inside:avoid;"><tr>
            <td style="text-align:center; width:34%; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Paciente / Representante legal</span>
            </td>
            <td style="text-align:center; width:33%; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Testigo 1 @if($consent->witness) · {{ $consent->witness }} @endif</span>
            </td>
            <td style="text-align:center; width:33%; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Testigo 2 @if($consent->witness2) · {{ $consent->witness2 }} @endif</span>
            </td>
        </tr></table>
        <p style="font-size:9px; color:#8a93a3; text-align:center; margin-top:8px;">
            @if($consent->signed_at) Firmado el {{ $consent->signed_at->format('d/m/Y H:i') }} @else Pendiente de firma @endif
        </p>
        @if (! $loop->last)<div style="page-break-after:always;"></div>@endif
    @endforeach
@endsection
