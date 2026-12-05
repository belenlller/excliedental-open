<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ \App\Support\Branding::name() }}</title>

        @php($brandIcon = config('app.demo_hide_branding') ? null : \App\Support\Branding::imageUrl('symbol'))
        @if ($brandIcon)
            <link rel="icon" href="{{ $brandIcon }}">
        @endif

        <!-- Scripts y estilos (fuentes autohospedadas vía @fontsource en app.css) -->
        @routes
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
