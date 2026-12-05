@extends('print.layout')
@section('doc_type', 'Receta Médica y Hoja de Indicaciones')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    <h2 class="doc-title">Receta Médica</h2>
    <div class="doc-title-underline"></div>

    @include('print.partials.diagnoses', ['diagnoses' => $diagnoses ?? collect()])

    @if ($record->diagnosis)
        <div style="margin-bottom:10px;"><span class="label">Diagnóstico (texto)</span>
            <div class="section-body">{{ $record->diagnosis }}</div></div>
    @endif

    @php $items = is_array($record->items) ? $record->items : []; @endphp
    <span class="label">Indicación farmacológica</span>
    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-top:4px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Medicamento</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Presentación</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Dosis</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Vía</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Frecuencia</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Duración</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Cantidad</th>
        </tr>
        @forelse ($items as $it)
            <tr>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['medication'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['presentation'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['dose'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['route'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['frequency'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['duration'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['quantity'] ?? '' }}</td>
            </tr>
            @if (!empty($it['instructions']))
                <tr><td colspan="7" style="padding:2px 7px 6px; border:1px solid #d7deea; border-top:none; font-size:10px; color:#5b6472;">↳ {{ $it['instructions'] }}</td></tr>
            @endif
        @empty
            <tr><td colspan="7" style="padding:6px; border:1px solid #d7deea; color:#8a93a3;">Sin medicamentos</td></tr>
        @endforelse
    </table>

    @if ($record->indications)
        <div style="margin-top:12px;"><span class="label">Indicaciones generales</span>
            <div class="section-body">{!! nl2br(e($record->indications)) !!}</div></div>
    @endif

    @php
        $di = is_array($record->discharge_instructions) ? $record->discharge_instructions : [];
        $diLabels = ['diet' => 'Dieta', 'activity' => 'Actividad física', 'wound_care' => 'Cuidado de la herida', 'warning_signs' => 'Signos de alarma — acudir a Urgencias si presenta', 'follow_up' => 'Próxima cita', 'emergency_contact' => 'Contacto de urgencia'];
        $diHasContent = collect($di)->filter(fn ($v) => filled($v))->isNotEmpty();
    @endphp
    @if ($diHasContent)
        <h2 class="doc-title" style="margin-top:16px;">Hoja de Indicaciones al Alta</h2>
        <div class="doc-title-underline"></div>
        @foreach ($diLabels as $key => $label)
            @if (!empty($di[$key]))
                <div style="margin-bottom:8px;"><span class="label">{{ $label }}</span>
                    <div class="section-body">{!! nl2br(e($di[$key])) !!}</div></div>
            @endif
        @endforeach
    @endif

    <div style="margin-top:50px; text-align:center;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ ($signerName ?? null) ?: ($study->doctor?->name ?? 'Médico responsable') }}</p>
        <p style="font-size:10px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ ($signerCedula ?? null) ?: '____________________' }}</p>
        @include('print.partials.integrity-folio', ['sealHash' => $sealHash ?? null])
    </div>
@endsection
