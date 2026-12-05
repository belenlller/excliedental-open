{{-- Nota de venta sobre el membrete de la clínica (print.layout). Datos del emisor: el layout
     los lee de App\Models\Emisor (Config. Facturación). Montos ya calculados server-side. --}}
@extends('print.layout')
@php
    use Carbon\Carbon;
    $money = fn ($v) => '$' . number_format((float) $v, 2, '.', ',');
    $methodLabels = ['efectivo' => 'EFECTIVO', 'debito' => 'TARJETA DE DÉBITO', 'credito' => 'TARJETA DE CRÉDITO', 'cheque' => 'CHEQUE'];
    $methodLabel = $methodLabels[$payment->payment_method] ?? strtoupper($payment->payment_method);
    $patientName = $patient
        ? trim("{$patient->paternal_last_name} {$patient->maternal_last_name}, {$patient->first_name}")
        : 'PÚBLICO EN GENERAL';
@endphp

@section('doc_type', 'Nota de Venta')
@section('doc_folio', 'No. ' . $payment->receipt_folio)
@section('doc_date', Carbon::parse($payment->created_at)->format('d/m/Y H:i'))

@section('foot_note')
    <div class="legal"><strong>Documento informativo de cobro. No es un comprobante fiscal (CFDI). Para factura solicite su comprobante con RFC y uso CFDI.</strong></div>
@endsection

@section('extra_styles')
<style>
    .rc-datos { width:100%; border-collapse:collapse; margin-bottom:14px; }
    .rc-datos td { border:1px solid var(--line); padding:7px 11px; width:50%; }
    .items { width:100%; border-collapse:collapse; margin-bottom:12px; font-size:12px; }
    .items thead th { background:var(--navy); color:#fff; text-align:left; padding:7px 10px; font-size:10px; letter-spacing:.5px; }
    .items thead th.r { text-align:right; } .items thead th.c { text-align:center; }
    .items tbody td { padding:7px 10px; border-bottom:1px solid #eef0f4; }
    .items tbody td.r { text-align:right; } .items tbody td.c { text-align:center; }
    .pie { display:flex; justify-content:space-between; align-items:flex-end; gap:20px; }
    .tot { min-width:260px; }
    .tot .row { display:flex; justify-content:space-between; padding:4px; font-size:12.5px; color:var(--muted); }
    .tot .row.grand { border-top:2px solid var(--green); margin-top:6px; padding-top:7px; font-size:15px; font-weight:800; color:var(--navy-text); }
    .num { font-variant-numeric: tabular-nums; }
</style>
@endsection

@section('content')
    <!-- Datos del paciente / atención -->
    <table class="rc-datos">
        <tr>
            <td><span class="label">Paciente</span><br><strong>{{ $patientName }}</strong></td>
            <td><span class="label">Teléfono</span><br>{{ trim(($patient?->phone_primary ?? '') . ' ' . ($patient?->phone_secondary ?? '')) ?: '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Médico tratante</span><br>{{ $referringDoctor?->name ?? '—' }}</td>
            <td><span class="label">Atendió</span><br>{{ $payment->collectedBy?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Sucursal</span><br>{{ $payment->branch?->name ?? '—' }}</td>
            <td><span class="label">Forma de pago</span><br>
                @if($payment->tenders && $payment->tenders->count() > 1)
                    @foreach($payment->tenders as $tn)
                        {{ $methodLabels[$tn->method] ?? strtoupper($tn->method) }}: {{ $money($tn->amount) }}@if($tn->card_last4) ••••{{ $tn->card_last4 }}@endif<br>
                    @endforeach
                @else {{ $methodLabel }} @endif
            </td>
        </tr>
    </table>

    <!-- Conceptos -->
    <table class="items">
        <thead><tr><th>Concepto</th><th class="c">Cant.</th><th class="r">P. Unit.</th><th class="r">Importe</th></tr></thead>
        <tbody>
            @forelse($lines as $line)
                <tr>
                    <td>{{ $line['concept'] }}</td>
                    <td class="c num">{{ $line['quantity'] }}</td>
                    <td class="r num">{{ $money($line['unit_price']) }}</td>
                    <td class="r num">{{ $money($line['amount']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" style="text-align:center;color:#8a93a3;">Sin servicios registrados.</td></tr>
            @endforelse
        </tbody>
    </table>

    <!-- Totales -->
    <div class="pie">
        <div></div>
        <div class="tot">
            <div class="row"><span>Subtotal</span><span class="num">{{ $money($grossSubtotal) }}</span></div>
            @if($discount > 0)<div class="row"><span>Descuento</span><span class="num">-{{ $money($discount) }}</span></div>@endif
            <div class="row"><span>IVA (16%)</span><span class="num">{{ $money($tax) }}</span></div>
            <div class="row grand"><span>TOTAL</span><span class="num">{{ $money($total) }}</span></div>
            @if($payment->amount_tendered !== null)
                <div class="row"><span>Recibí</span><span class="num">{{ $money($payment->amount_tendered) }}</span></div>
                <div class="row"><span>Cambio</span><span class="num">{{ $money($payment->change_given ?? 0) }}</span></div>
            @endif
        </div>
    </div>

    @if($payment->notes)
        <div style="margin-top:12px; font-size:11px; color:var(--muted);"><strong>Observaciones:</strong> {{ $payment->notes }}</div>
    @endif

    {{-- Folio de integridad verificable + QR: un tercero puede
         comprobar la autenticidad de esta nota de venta en /verificar. --}}
    <div style="margin-top:14px;">
        @include('print.partials.integrity-folio', ['sealHash' => $sealHash ?? null])
    </div>
@endsection
