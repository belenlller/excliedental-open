{{--
    Layout del portal PÚBLICO de verificación de integridad. Blade
    standalone, SIN Inertia ni AppLayout: no expone props de sesión a un invitado.
    White-label: la marca sale de config('app.name'). PHI-safe: no muestra datos de paciente.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Verificación de documentos') — {{ config('app.name') }}</title>
    <style>
        :root { --ink:#1b3556; --muted:#5b6472; --line:#d7deea; --accent:#138473; --bad:#b3261e; --bg:#f4f6fb; }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:var(--ink);
               font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height:1.5; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 24px 16px 64px; }
        .card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:24px; }
        header.brand { padding: 20px 0 8px; }
        header.brand .name { font-weight:700; font-size:18px; color:var(--ink); }
        header.brand .sub { color:var(--muted); font-size:12.5px; }
        h1 { font-size:20px; margin:0 0 4px; }
        .muted { color:var(--muted); }
        .label { text-transform:uppercase; letter-spacing:.04em; font-size:11px; color:var(--muted); font-weight:700; }
        .divider { height:1px; background:var(--line); margin:20px 0; border:0; }
        .accent { color:var(--accent); }
        .bad { color:var(--bad); }
        table.meta { width:100%; border-collapse:collapse; margin-top:12px; }
        table.meta td { padding:8px 10px; border:1px solid var(--line); font-size:13.5px; vertical-align:top; }
        input[type=text] { width:100%; padding:10px 12px; border:1px solid var(--line); border-radius:8px; font-size:15px; }
        button { margin-top:12px; padding:10px 18px; border:0; border-radius:8px; background:var(--accent); color:#fff;
                 font-size:15px; font-weight:600; cursor:pointer; }
        .badge { display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:700; }
        .badge.ok { background:#e3f4f0; color:var(--accent); }
        .badge.no { background:#fbe6e4; color:var(--bad); }
        code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; word-break:break-all; }
    </style>
</head>
<body>
    <div class="wrap">
        <header class="brand">
            <div class="name">{{ config('app.name') }}</div>
            <div class="sub">Verificación de autenticidad de documentos</div>
        </header>
        <div class="card">
            @yield('content')
        </div>
        <footer class="legal muted" style="font-size:11.5px; margin-top:24px;">
            Verificación de integridad conforme a la NOM-004-SSA3-2012. Esta página confirma la
            autenticidad del sello del documento; no divulga información clínica ni de paciente.
        </footer>
    </div>
</body>
</html>
