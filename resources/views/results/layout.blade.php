{{--
    Layout base del portal PÚBLICO de resultados. Blade standalone, SIN Inertia
    ni AppLayout: un invitado no debe recibir las props de sesión del app. White-label:
    la marca sale de config('app.name'), nunca hardcodeada.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Resultados') — {{ config('app.name') }}</title>
    <style>
        :root { --ink:#1b3556; --muted:#5b6472; --line:#d7deea; --accent:#138473; --bg:#f4f6fb; }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:var(--ink);
               font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height:1.5; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 24px 16px 64px; }
        .card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:24px; }
        header.brand { padding: 20px 0 8px; }
        header.brand .name { font-weight:700; font-size:18px; color:var(--ink); }
        header.brand .sub { color:var(--muted); font-size:12.5px; }
        h1 { font-size:20px; margin:0 0 4px; }
        .muted { color:var(--muted); }
        .label { text-transform:uppercase; letter-spacing:.04em; font-size:11px; color:var(--muted); font-weight:700; }
        .section { margin-top:18px; }
        .section-body { white-space:pre-wrap; margin-top:4px; }
        .meta-row { display:flex; flex-wrap:wrap; gap:16px 32px; margin-top:6px; }
        .divider { height:1px; background:var(--line); margin:20px 0; border:0; }
        footer.legal { color:var(--muted); font-size:11.5px; margin-top:24px; }
        .accent { color:var(--accent); }
    </style>
</head>
<body>
    <div class="wrap">
        <header class="brand">
            <div class="name">{{ config('app.name') }}</div>
            <div class="sub">Portal de resultados para pacientes</div>
        </header>
        <div class="card">
            @yield('content')
        </div>
        <footer class="legal">
            Documento clínico oficial conforme a la NOM-004-SSA3-2012. El acceso a esta información
            queda registrado. Este enlace es personal e intransferible.
        </footer>
    </div>
</body>
</html>
