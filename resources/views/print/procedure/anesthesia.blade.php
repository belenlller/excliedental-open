@extends('print.layout')
@section('doc_type', 'Hoja de Anestesia')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    <h2 class="doc-title">Registro Anestésico</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">ASA</span><br>{{ $record->asa ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Mallampati</span><br>{{ $record->mallampati ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Ayuno</span><br>{{ $record->fasting_hours !== null ? $record->fasting_hours . ' h' : '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Apto para alta</span><br>{{ $record->discharge_fit ? 'Sí' : 'No' }}</td>
        </tr>
        <tr>
            <td colspan="2" style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Técnica anestésica (NOM-006)</span><br>
                {{ \App\Models\AnesthesiaRecord::TECHNIQUES[$record->technique] ?? '—' }}</td>
            <td colspan="2" style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Balance (ml): líquidos / sangrado / uresis</span><br>
                <span class="tabular-nums">{{ $record->fluids_ml ?? '—' }} / {{ $record->blood_loss_ml ?? '—' }} / {{ $record->urine_ml ?? '—' }}</span></td>
        </tr>
    </table>

    @if ($record->pre_assessment)
        <div style="margin-bottom:10px;"><span class="label">Valoración preanestésica</span>
            <div class="section-body">{!! nl2br(e($record->pre_assessment)) !!}</div></div>
    @endif

    @if ($record->premedication)
        <div style="margin-bottom:10px;"><span class="label">Medicación preanestésica</span>
            <div class="section-body">{!! nl2br(e($record->premedication)) !!}</div></div>
    @endif

    @if (is_array($record->trans_events) && count($record->trans_events))
        <div style="margin-bottom:10px;"><span class="label">Eventos transanestésicos</span>
            <table style="width:100%; border-collapse:collapse; font-size:11px; margin-top:4px;">
                <tr style="background:#f1f7f6;">
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Hora</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">TA</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">FC</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">SpO₂</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Fármaco</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Dosis</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Nota</th>
                </tr>
                @foreach ($record->trans_events as $e)
                    <tr>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['t'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['ta'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['fc'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['spo2'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['farmaco'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['dosis'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['nota'] ?? '' }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @php $aldrete = is_array($record->aldrete) ? $record->aldrete : []; @endphp
    @if (count($aldrete))
        <div style="margin-bottom:10px;"><span class="label">Escala de Aldrete (recuperación)</span>
            <div class="section-body" style="font-size:11px;">
                @foreach ($aldrete as $k => $v)
                    {{ ucfirst(str_replace('_', ' ', $k)) }}: <strong>{{ $v }}</strong>@if(!$loop->last) · @endif
                @endforeach
                @if ($record->aldrete_total !== null) &nbsp;—&nbsp; Total: <strong>{{ $record->aldrete_total }}/10</strong>@endif
            </div>
        </div>
    @endif

    @if ($record->post_notes)
        <div style="margin-bottom:10px;"><span class="label">Notas postanestésicas</span>
            <div class="section-body">{!! nl2br(e($record->post_notes)) !!}</div></div>
    @endif

    @if ($record->complications)
        <div style="margin-bottom:10px;"><span class="label">Complicaciones postanestésicas</span>
            <div class="section-body">{!! nl2br(e($record->complications)) !!}</div></div>
    @endif

    <div style="margin-top:46px; text-align:center;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ ($signerName ?? null) ?: 'Anestesiólogo(a)' }}</p>
        @if(!empty($signerCedula))<p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $signerCedula }}</p>@endif
        <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">Finalizado: {{ optional($record->finalized_at)->format('d/m/Y H:i') ?? '—' }}</p>
    </div>
@endsection
