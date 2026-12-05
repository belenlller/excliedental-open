<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);

        // Alias para gatear rutas que consumen IA por saldo de créditos.
        $middleware->alias([
            'ai.balance' => \App\Http\Middleware\CheckAiBalance::class,
            // Feature flag RIS/LIS: bloquea rutas DICOM/Worklist si está desactivado.
            'feature.worklist' => \App\Http\Middleware\EnsureWorklistEnabled::class,
            // Feature flag Quirófanos: bloquea catálogo de quirófanos + AgendaQX si está desactivado.
            'feature.quirofano' => \App\Http\Middleware\EnsureQuirofanoEnabled::class,
            // Feature flag Expediente Quirúrgico: bloquea notas/recetas Qx en /interpretations.
            'feature.expediente_qx' => \App\Http\Middleware\EnsureExpedienteQxEnabled::class,
            // Feature flag Inventario avanzado: bloquea proveedores/lotes/OC si está desactivado.
            'feature.inventario_avanzado' => \App\Http\Middleware\EnsureInventarioAvanzadoEnabled::class,
            // Control de vistas por usuario/rol: `view:<llave>` → 404 si el usuario no la tiene.
            'view' => \App\Http\Middleware\EnsureViewAllowed::class,
            // Capacidad por vista: `cap:<llave>,<crear|editar|eliminar>` → 403 si no la tiene.
            'cap' => \App\Http\Middleware\EnsureCapAllowed::class,
        ]);

        // El webhook de Stripe llega sin token CSRF; se valida por firma en el controlador.
        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
            'tasks/*', // disparadores de Cloud Scheduler (protegidos por token compartido)
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
