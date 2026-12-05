@extends('print.layout')
@section('doc_type', 'Nota de Egreso / Alta')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    <h2 class="doc-title">Nota de Egreso (NOM-004-SSA3 §8.9)</h2>
    <div class="doc-title-underline"></div>

    @include('print.partials.diagnoses', ['diagnoses' => $diagnoses ?? collect()])

    @php
        $schema = \App\Http\Controllers\ProcedureClinicalController::NOTE_SCHEMAS['egreso'] ?? [];
        $structured = is_array($record->structured) ? $record->structured : [];
        $aldrete = $anesthesia && is_array($anesthesia->aldrete) ? $anesthesia->aldrete : [];
    @endphp

    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:50%;"><span class="label">Fecha de ingreso</span><br>
                {{ $study->admissionRecord?->admitted_at?->format('d/m/Y H:i')
                    ?? \Carbon\Carbon::parse($study->study_date)->format('d/m/Y') }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Fecha de egreso</span><br>
                {{ optional($record->finalized_at ?? $record->updated_at)->format('d/m/Y H:i') }}</td>
        </tr>
    </table>

    @foreach ($schema as $field)
        @php $val = $structured[$field['key']] ?? null; @endphp
        @if (is_string($val) && trim($val) !== '')
            <div style="margin-bottom:10px;"><span class="label">{{ $field['label'] }}</span>
                <div class="section-body">{!! nl2br(e($val)) !!}</div></div>
        @endif
    @endforeach

    @if (count($aldrete) || ($anesthesia?->aldrete_total !== null))
        <div style="margin-bottom:12px;"><span class="label">Recuperación postanestésica — Escala de Aldrete (NOM-026)</span>
            <div class="section-body">
                @foreach ($aldrete as $k => $v){{ ucfirst($k) }}: {{ $v }}@if (! $loop->last) · @endif @endforeach
                @if ($anesthesia?->aldrete_total !== null)
                    — Total: <strong>{{ $anesthesia->aldrete_total }}/10</strong>
                    ({{ $anesthesia->discharge_fit ? 'apto para egreso' : 'NO apto para egreso' }})
                @endif
            </div>
        </div>
    @endif

    @php $di = $prescription && is_array($prescription->discharge_instructions) ? $prescription->discharge_instructions : []; @endphp
    @if (count($di))
        <div style="margin-bottom:12px;"><span class="label">Instrucciones postoperatorias entregadas por escrito (NOM-026)</span>
            <div class="section-body">
                <ul style="margin:4px 0 0 16px; padding:0;">
                    @foreach ($di as $inst)
                        <li>{{ is_array($inst) ? implode(' ', array_filter($inst)) : $inst }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    <table style="width:100%; margin-top:52px; font-size:11px;">
        <tr>
            <td style="width:50%; text-align:center; padding:0 14px;">
                @if(!empty($signature))
                    <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
                @endif
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">{{ $record->author?->name ?? 'Médico responsable' }}</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Médico que autoriza el egreso</p>
            </td>
            <td style="width:50%; text-align:center; padding:0 14px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Paciente / adulto responsable</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">
                    Recibí instrucciones postoperatorias y recomendaciones por escrito
                    @if (!empty($structured['acompanante'])) — {{ $structured['acompanante'] }} @endif
                </p>
            </td>
        </tr>
    </table>
    <p style="font-size:9px; color:#8a93a3; margin:8px 0 0; text-align:center;">
        Versión {{ $record->version }} · Finalizada: {{ optional($record->finalized_at)->format('d/m/Y H:i') ?? 'BORRADOR' }}
    </p>
@endsection
