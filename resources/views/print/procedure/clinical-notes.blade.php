@extends('print.layout')
@section('doc_type', 'Notas Clínicas')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@php
    $noteLabels = ['ingreso' => 'Ingreso', 'pre_operatoria' => 'Preoperatoria', 'post_operatoria' => 'Postoperatoria', 'evolucion' => 'Evolución'];
@endphp
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    @include('print.partials.diagnoses', ['diagnoses' => $diagnoses ?? collect()])

    @foreach ($records as $note)
        <div style="margin-bottom:16px; page-break-inside:avoid;">
            <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">Nota de {{ $noteLabels[$note->type] ?? ucfirst(str_replace('_', ' ', $note->type)) }}</h2>
            <div style="width:50px; height:2px; background:#138473; margin-bottom:8px;"></div>
            <div class="section-body">{!! nl2br(e($note->content)) !!}</div>
            <p style="font-size:9px; color:#8a93a3; margin-top:6px;">
                {{ optional($note->finalized_at)->format('d/m/Y H:i') ?? 'Borrador' }} · Versión {{ $note->version }}
                @if($note->author) · {{ $note->author->name }}@if($note->author->professional_id) · Céd. {{ $note->author->professional_id }}@endif @endif
            </p>
            @include('print.partials.integrity-folio', ['sealHash' => ($sealHashes ?? [])[$note->id] ?? null])
        </div>
    @endforeach

    @php $lastAuthor = $records->last()?->author; @endphp
    <div style="margin-top:40px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ $lastAuthor?->name ?: 'Médico responsable' }}</p>
        @if($lastAuthor?->professional_id)<p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $lastAuthor->professional_id }}</p>@endif
    </div>
@endsection
