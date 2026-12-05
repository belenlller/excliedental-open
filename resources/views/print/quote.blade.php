@extends('print.layout')
@section('doc_type', 'Cotización')
@section('doc_folio', '#' . $quote->id)
@section('doc_date', 'Emitida: ' . $quote->created_at->format('d/m/Y'))
@section('content')
    <table style="width:100%; font-size:11px; margin-bottom:10px;">
        <tr>
            <td><strong style="color:#1b3556;">Cliente:</strong> {{ $quote->client_name }}</td>
            <td style="text-align:right;"><strong style="color:#1b3556;">Vigencia:</strong> {{ optional($quote->valid_until)->format('d/m/Y') ?? 'No especificada' }}</td>
        </tr>
    </table>

    <h2 class="doc-title">Presupuesto / Cotización</h2>
    <div class="doc-title-underline"></div>

    <table class="grid" style="font-size:11px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:left;">Concepto</th>
            <th style="text-align:center;">Cantidad</th>
            <th style="text-align:right;">Precio unit.</th>
            <th style="text-align:right;">Importe</th>
        </tr>
        @foreach ($quote->items as $it)
            <tr>
                <td>{{ $it->description }}</td>
                <td style="text-align:center;" class="tabular-nums">{{ rtrim(rtrim(number_format($it->quantity, 2), '0'), '.') }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($it->unit_price, 2) }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($it->line_total, 2) }}</td>
            </tr>
        @endforeach
        <tr><td colspan="3" style="text-align:right;">Subtotal</td><td style="text-align:right;" class="tabular-nums">${{ number_format($quote->subtotal, 2) }}</td></tr>
        <tr><td colspan="3" style="text-align:right;">IVA (16%)</td><td style="text-align:right;" class="tabular-nums">${{ number_format($quote->tax, 2) }}</td></tr>
        <tr><td colspan="3" style="text-align:right; font-weight:bold;">Total</td><td style="text-align:right; font-weight:bold; color:#138473;" class="tabular-nums">${{ number_format($quote->total, 2) }}</td></tr>
    </table>

    @if ($quote->notes)
        <p style="font-size:10px; color:#5b6472; margin-top:12px;"><strong>Notas:</strong> {{ $quote->notes }}</p>
    @endif
    <p style="font-size:9px; color:#8a93a3; margin-top:10px;">Documento informativo sin valor fiscal. Precios sujetos a cambio una vez vencida la vigencia indicada. No constituye comprobante de pago ni CFDI.</p>

    <div style="margin-top:46px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">Atención a pacientes</p>
    </div>
@endsection
