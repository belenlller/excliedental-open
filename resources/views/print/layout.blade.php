<!DOCTYPE html>
{{--
    Hoja membretada CLÍNICA — base HTML REUTILIZABLE para TODOS los impresos
    (recibos, notas Qx, anestesia, consentimientos, kárdex, recetas, etc.).
    Se imprime desde el NAVEGADOR (window.print + @media print) → CSS moderno completo.

    En PANTALLA el membrete/pie van en flujo normal (se ven completos bajo la barra de acciones).
    Al IMPRIMIR pasan a `position:fixed` para REPETIRSE en cada hoja (Chrome).

    Marca blanca: nombre y contacto del emisor activo (Config. Facturación) o de config/branding.php;
    logotipos solo si la instalación los configura (App\Support\Branding).
    Secciones del documento hijo: @section('doc_type'|'doc_folio'|'doc_date'|'content'|'foot_note').
--}}
@php
    $letterhead = \App\Support\Branding::letterhead();
    $orgName = $letterhead['name'];
    $orgContact = $letterhead['contact'];
    $hideBranding = config('app.demo_hide_branding');
    $logoInverse = $hideBranding ? null : \App\Support\Branding::imageUrl('logo_inverse');
    $symbol = $hideBranding ? null : \App\Support\Branding::imageUrl('symbol');
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('doc_type', 'Documento clínico') · {{ $orgName }}</title>
    <style>
        :root {
            --navy:#142a4a; --navy-text:#1b3556; --aqua:#7fccc4; --green:#138473;
            --muted:#5b6472; --subtle:#8a93a3; --line:#d7deea; --mint:#f1f7f6;
        }
        * { box-sizing:border-box; }
        html, body { margin:0; padding:0; }
        body {
            font-family:'Figtree','Segoe UI',system-ui,-apple-system,Arial,sans-serif;
            color:var(--navy-text); font-size:12px; line-height:1.55;
            background:#e9edf2; -webkit-print-color-adjust:exact; print-color-adjust:exact;
        }

        /* Barra de acciones (solo pantalla) */
        .toolbar {
            position:sticky; top:0; z-index:50; display:flex; gap:10px; justify-content:flex-end;
            padding:12px 18px; background:#ffffff; border-bottom:1px solid var(--line);
        }
        .btn { font:inherit; font-size:13px; font-weight:600; border-radius:9px; padding:9px 16px; cursor:pointer; border:1px solid var(--line); }
        .btn-primary { background:var(--green); color:#fff; border-color:var(--green); }
        .btn-ghost { background:#fff; color:var(--navy-text); }

        /* La hoja */
        .sheet { width:21.59cm; margin:18px auto; background:#fff; box-shadow:0 6px 24px rgba(20,42,74,.12); overflow:hidden; }

        /* Membrete (banda navy + logo blanco) */
        .ph { background:var(--navy); padding:0 1.5cm; height:2.7cm; }
        .ph-grid { display:flex; align-items:center; justify-content:space-between; height:100%; }
        .ph img { height:1.6cm; display:block; }
        .ph .org-mark { font-size:18px; font-weight:700; color:#fff; letter-spacing:.2px; }
        .ph .doc-type { font-size:14px; font-weight:700; color:#fff; text-transform:uppercase; letter-spacing:.4px; text-align:right; }
        .ph .doc-folio { font-size:11px; font-weight:700; color:var(--aqua); margin-top:3px; text-align:right; }
        .ph .doc-date { font-size:9.5px; color:#aebfd4; margin-top:2px; text-align:right; }

        /* Cuerpo */
        .body-pad { padding:1.1cm 1.5cm 1.2cm; }

        /* Pie */
        .pf { border-top:2px solid var(--aqua); padding:10px 1.5cm 14px; }
        .pf-grid { display:flex; align-items:center; justify-content:space-between; gap:14px; font-size:8.5px; color:var(--muted); }
        .pf .org { color:var(--green); font-weight:700; margin-top:3px; }
        .pf .legal { color:var(--subtle); }
        .pf img { height:0.95cm; }

        /* Utilidades de contenido compartidas */
        .label { font-weight:700; color:var(--muted); font-size:9px; text-transform:uppercase; letter-spacing:.5px; }
        .section-body { text-align:justify; font-size:12.5px; color:#1e293b; }
        .doc-title { font-size:16px; font-weight:700; color:var(--navy-text); text-transform:uppercase; text-align:center; letter-spacing:.5px; margin:0 0 6px; }
        .doc-title-underline { width:64px; height:3px; background:var(--aqua); margin:0 auto 16px; border-radius:2px; }
        .patient-card { width:100%; border-collapse:collapse; margin-bottom:18px; }
        .patient-card td { padding:7px 11px; border:1px solid var(--line); background:var(--mint); }
        table.grid { width:100%; border-collapse:collapse; }
        table.grid td, table.grid th { border:1px solid var(--line); padding:6px 9px; }
        .sig-line { width:260px; border-bottom:1px solid var(--muted); margin:24px auto 8px; }
        .mt-sig { margin-top:46px; text-align:center; }

        @media print {
            body { background:#fff; }
            .no-print { display:none !important; }
            @page { size:letter; margin:0; }
            .sheet { width:auto; margin:0; box-shadow:none; }
            /* Header/pie fijos → se repiten en cada hoja; el cuerpo deja espacio */
            .ph  { position:fixed; top:0; left:0; right:0; }
            .pf  { position:fixed; bottom:0; left:0; right:0; background:#fff; }
            .body-pad { padding:3.2cm 1.5cm 2.6cm; }
        }
    </style>
    @yield('extra_styles')
</head>
<body>
    <div class="toolbar no-print">
        <button class="btn btn-ghost" onclick="window.close()">Cerrar</button>
        <button class="btn btn-primary" onclick="window.print()">Imprimir</button>
    </div>

    <div class="sheet">
        <!-- Membrete -->
        <div class="ph">
            <div class="ph-grid">
                @if($logoInverse)
                    <img src="{{ $logoInverse }}" alt="{{ $orgName }}">
                @else
                    <div class="org-mark">{{ $orgName }}</div>
                @endif
                <div>
                    <div class="doc-type">@yield('doc_type', 'Documento clínico')</div>
                    @hasSection('doc_folio')<div class="doc-folio">Folio interno: @yield('doc_folio')</div>@endif
                    @hasSection('doc_date')<div class="doc-date">@yield('doc_date')</div>@endif
                </div>
            </div>
        </div>

        <!-- Cuerpo -->
        <div class="body-pad">
            @yield('content')
        </div>

        <!-- Pie -->
        <div class="pf">
            <div class="pf-grid">
                <div>
                    @hasSection('foot_note')
                        @yield('foot_note')
                    @else
                        <div class="legal">Documento clínico generado electrónicamente.</div>
                    @endif
                    <div class="org">{{ $orgName }}</div>
                    <div class="legal">{{ $orgContact }}</div>
                </div>
                @if($symbol)
                    <img src="{{ $symbol }}" alt="">
                @endif
            </div>
        </div>
    </div>

    @if(request('print'))<script>window.addEventListener('load',()=>setTimeout(()=>window.print(),350));</script>@endif
</body>
</html>
