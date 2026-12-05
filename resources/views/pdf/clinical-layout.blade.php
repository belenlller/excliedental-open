<!DOCTYPE html>
{{--
    Hoja membretada CLÍNICA — base reutilizable para TODOS los impresos en PDF.
    Renderizado con dompdf (layout con tablas, sin flex). Membrete + pie fijos en cada página.
    Banda NAVY a todo lo ancho con el logotipo en blanco (si la instalación lo configura) o el
    nombre de la clínica + acentos AQUA. Nombre y contacto del emisor activo o de
    config/branding.php (App\Support\Branding).

    Secciones del documento hijo: @section('doc_type'|'doc_folio'|'doc_date'|'content'|'foot_note')
--}}
@php
    $letterhead = \App\Support\Branding::letterhead();
    $orgName = $letterhead['name'];
    $orgContact = $letterhead['contact'];
    $hideBranding = config('app.demo_hide_branding');
    $logoWhite = $hideBranding ? null : \App\Support\Branding::imagePath('logo_inverse');
    $symbol = $hideBranding ? null : \App\Support\Branding::imagePath('symbol');
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>@yield('doc_type', 'Documento clínico') · {{ $orgName }}</title>
    <style>
        @page { margin: 168px 50px 104px 50px; }
        body { font-family:'Helvetica',Arial,sans-serif; color:#1b3556; font-size:12px; line-height:1.55; margin:0; }

        /* Membrete: banda NAVY a todo lo ancho (full-bleed via posición negativa) */
        #membrete { position:fixed; top:-168px; left:-50px; right:-50px; height:128px; background:#142a4a; }
        .mb-inner { padding:30px 50px 0 50px; }
        .doc-type { font-size:14px; font-weight:bold; color:#ffffff; text-transform:uppercase; letter-spacing:.4px; }
        .doc-folio { font-size:11px; color:#7fccc4; font-weight:bold; margin-top:4px; }
        .doc-date { font-size:9.5px; color:#aebfd4; margin-top:2px; }

        /* Pie fijo con acento aqua */
        #pie { position:fixed; bottom:-92px; left:0; right:0; height:74px; border-top:2px solid #7fccc4; padding-top:8px; font-size:8.5px; color:#5b6472; }

        .label { font-weight:bold; color:#5b6472; font-size:9px; text-transform:uppercase; letter-spacing:.5px; }
        .patient-card { width:100%; border-collapse:collapse; margin-bottom:18px; }
        .patient-card td { padding:7px 11px; border:1px solid #d7deea; background-color:#f1f7f6; }
        .doc-title { font-size:16px; font-weight:bold; color:#1b3556; text-transform:uppercase; text-align:center; margin:0 0 6px 0; letter-spacing:.5px; }
        .doc-title-underline { width:64px; height:3px; background:#7fccc4; margin:0 auto 16px; }
        .section-body { text-align:justify; font-size:12.5px; color:#1e293b; }
        .sig-line { width:260px; border-bottom:1px solid #5b6472; margin:24px auto 8px auto; }
    </style>
    @yield('extra_styles')
</head>
<body>

    <!-- Membrete — banda navy + logotipo en blanco o nombre de la clínica (fijo) -->
    <div id="membrete">
        <div class="mb-inner">
            <table width="100%" style="border-collapse: collapse;">
                <tr>
                    <td style="vertical-align: middle;">
                        @if($logoWhite)
                            <img src="{{ $logoWhite }}" style="height:60px;" alt="{{ $orgName }}">
                        @else
                            <div style="font-size:18px; font-weight:bold; color:#ffffff;">{{ $orgName }}</div>
                        @endif
                    </td>
                    <td style="vertical-align: middle; text-align: right;">
                        <div class="doc-type">@yield('doc_type', 'Documento clínico')</div>
                        @hasSection('doc_folio')<div class="doc-folio">Folio interno: @yield('doc_folio')</div>@endif
                        @hasSection('doc_date')<div class="doc-date">@yield('doc_date')</div>@endif
                    </td>
                </tr>
            </table>
        </div>
    </div>

    <!-- Pie (fijo) -->
    <div id="pie">
        <table width="100%" style="border-collapse: collapse;">
            <tr>
                <td style="vertical-align: middle;">
                    @hasSection('foot_note')
                        @yield('foot_note')
                    @else
                        <div style="color:#8a93a3;">Documento clínico generado electrónicamente.</div>
                    @endif
                    <div style="margin-top:4px; color:#138473; font-weight:bold;">{{ $orgName }}</div>
                    <div style="color:#8a93a3;">{{ $orgContact }}</div>
                </td>
                <td style="width:42px; text-align:right; vertical-align:middle;">
                    @if($symbol)
                        <img src="{{ $symbol }}" style="height:34px;" alt="">
                    @endif
                </td>
            </tr>
        </table>
    </div>

    @yield('content')

</body>
</html>
