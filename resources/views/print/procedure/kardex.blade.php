@extends('print.layout')
@section('doc_type', 'Kárdex de Enfermería')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    <h2 class="doc-title">Kárdex de Enfermería</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:50%;"><span class="label">Dieta</span><br>{{ $record->diet ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Fórmula</span><br>{{ $record->formula ?: '—' }}</td>
        </tr>
        @if ($record->notes)
        <tr><td colspan="2" style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Indicaciones</span><br>{{ $record->notes }}</td></tr>
        @endif
    </table>

    <span class="label">Medicamentos</span>
    <table style="width:100%; border-collapse:collapse; font-size:10.5px; margin-top:4px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Medicamento</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Dosis</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Vía</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Frecuencia</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Horario</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">M</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">V</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">N</th>
        </tr>
        @forelse ($record->meds as $m)
            <tr style="{{ $m->suspended ? 'color:#9ca3af; text-decoration:line-through;' : '' }}">
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->medication }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->dose }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->route }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->frequency }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->schedule }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">{{ $m->shift_morning ? '✓' : '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">{{ $m->shift_evening ? '✓' : '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">{{ $m->shift_night ? '✓' : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="8" style="padding:6px; border:1px solid #d7deea; color:#8a93a3;">Sin medicamentos registrados</td></tr>
        @endforelse
    </table>
    <p style="font-size:9px; color:#8a93a3; margin-top:8px;">M = matutino · V = vespertino · N = nocturno</p>
@endsection
