@extends('print.layout')
@section('doc_type', 'Notas de Enfermería')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    @foreach ($records as $rec)
        @php $v = is_array($rec->vitals) ? $rec->vitals : []; @endphp
        <div style="margin-bottom:16px; page-break-inside:avoid;">
            <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">Turno {{ ucfirst($rec->shift) }}</h2>
            <div style="width:50px; height:2px; background:#138473; margin-bottom:8px;"></div>

            @if (count($v))
                <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:8px;">
                    <tr>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">T/A</span><br>{{ $v['ta'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">FC</span><br>{{ $v['fc'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">FR</span><br>{{ $v['fr'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Temp</span><br>{{ $v['temp'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">SpO₂</span><br>{{ $v['spo2'] ?? '—' }}</td>
                    </tr>
                </table>
            @endif

            @php $meds = is_array($rec->meds_administered) ? $rec->meds_administered : []; @endphp
            @if (count($meds))
                <div style="margin-bottom:6px;"><span class="label">Medicamentos administrados</span>
                    <div class="section-body" style="font-size:11px;">
                        @foreach ($meds as $m)<div>{{ $m['hora'] ?? '' }} — {{ $m['farmaco'] ?? '' }} {{ $m['dosis'] ?? '' }} {{ $m['via'] ?? '' }}</div>@endforeach
                    </div>
                </div>
            @endif

            @php $intraop = is_array($rec->intraop) ? $rec->intraop : []; @endphp
            @if (!empty($intraop['sterilization_validation']) || !empty($intraop['adverse_events']) || !empty($intraop['transfer_service']) || !empty(array_filter($intraop['material_count'] ?? [])))
                <div style="margin-bottom:6px;"><span class="label">Registro transoperatorio</span>
                    @if (!empty($intraop['material_count']))
                        <table style="width:100%; border-collapse:collapse; font-size:10px; margin:4px 0;">
                            <tr style="color:#5b6472;"><td>Material</td><td>Pre</td><td>1ra Cuenta</td><td>2da Cuenta</td><td>Final</td></tr>
                            @foreach (['gasas' => 'Gasas', 'compresas' => 'Compresas', 'cotonoides' => 'Cotonoides'] as $mk => $ml)
                                @php $row = $intraop['material_count'][$mk] ?? []; @endphp
                                <tr>
                                    <td style="padding:2px 4px; border:1px solid #d7deea;">{{ $ml }}</td>
                                    <td style="padding:2px 4px; border:1px solid #d7deea; text-align:center;">{{ $row['pre'] ?? '—' }}</td>
                                    <td style="padding:2px 4px; border:1px solid #d7deea; text-align:center;">{{ $row['primera'] ?? '—' }}</td>
                                    <td style="padding:2px 4px; border:1px solid #d7deea; text-align:center;">{{ $row['segunda'] ?? '—' }}</td>
                                    <td style="padding:2px 4px; border:1px solid #d7deea; text-align:center;">{{ $row['final'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </table>
                    @endif
                    <div class="section-body" style="font-size:11px;">
                        @if (!empty($intraop['sterilization_validation']))Validación de esterilización: <strong>{{ $intraop['sterilization_validation'] === 'positivo' ? 'Positivo' : 'Negativo' }}</strong><br>@endif
                        @if (!empty($intraop['adverse_events']))Eventos adversos: {{ $intraop['adverse_events'] }}<br>@endif
                        @if (!empty($intraop['transfer_service']))Servicio a transferir: {{ $intraop['transfer_service'] }}@endif
                    </div>
                </div>
            @endif

            @if ($rec->observations)
                <div><span class="label">Observaciones</span>
                    <div class="section-body">{!! nl2br(e($rec->observations)) !!}</div></div>
            @endif
            <p style="font-size:9px; color:#8a93a3; margin-top:6px;">
                {{ optional($rec->created_at)->format('d/m/Y H:i') }}@if($rec->nurse) · Registró: {{ $rec->nurse->name }}@endif
            </p>
        </div>
    @endforeach

    <div style="margin-top:40px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">Enfermería responsable</p>
        <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">Nombre, firma y turno</p>
    </div>
@endsection
