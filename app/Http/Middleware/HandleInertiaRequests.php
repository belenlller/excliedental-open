<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->role?->value ?? $request->user()->role,
                    // Fuente única de la etiqueta de rol — evita mapas duplicados en Vue.
                    'role_label' => $request->user()->role?->label() ?? 'Personal',
                    'branch_id' => $request->user()->branch_id,
                ] : null,
                // Permisos por rol para ocultar en la UI lo que el usuario no puede hacer.
                // La seguridad real vive en el backend (middleware can: + Gate); esto es solo UX.
                'can' => $request->user() ? [
                    'es_admin' => $request->user()->can('es-admin'),
                    'catalogos' => $request->user()->can('gestionar-catalogos'),
                    'finanzas' => $request->user()->can('ver-finanzas'),
                    'reportes' => $request->user()->can('ver-reportes'),
                    'marketing' => $request->user()->can('gestionar-marketing'),
                    'legales' => $request->user()->can('gestionar-legales'),
                    'inventario' => $request->user()->can('gestionar-inventario'),
                    'cobrar' => $request->user()->can('cobrar'),
                    'corte' => $request->user()->can('ver-corte'),
                    'facturar' => $request->user()->can('facturar'),
                    'gestionar_facturacion' => $request->user()->can('gestionar-facturacion'),
                    'dicom' => $request->user()->can('gestionar-dicom'),
                    'creditos' => $request->user()->can('ver-creditos'),
                    'aprobar_interpretacion' => $request->user()->can('aprobar-interpretacion'),
                    'todas_sucursales' => $request->user()->can('ver-todas-sucursales'),
                    // Acceso por pantalla (matriz de permisos)
                    'agenda' => $request->user()->can('ver-agenda'),
                    'agenda_qx' => $request->user()->can('ver-agenda-qx'),
                    'worklist' => $request->user()->can('ver-worklist'),
                    'pacientes' => $request->user()->can('ver-pacientes'),
                    'interpretaciones' => $request->user()->can('ver-interpretaciones'),
                    // Acciones transversales: el capturista NO edita ni elimina (perfil solo-agregar).
                    'editar' => $request->user()->can('editar'),
                    'eliminar' => $request->user()->can('eliminar'),
                    // Escritura clínica (charteo del odontograma, notas): muestra el alta de eventos.
                    'nota_clinica' => $request->user()->can('escribir-nota-clinica'),
                ] : [],
                // Visibilidad efectiva (ver) por usuario/rol — usada por menú y pestañas.
                'views' => \App\Support\ViewAccess::for($request->user()),
                // Capacidades efectivas { ver, crear, editar, eliminar } por vista — gatean botones.
                'caps' => \App\Support\ViewAccess::capabilities($request->user()),
                // ¿Ve todas las unidades? Decide si se muestra el selector de Unidad (si no, casado).
                'sees_all_branches' => $request->user() ? $request->user()->seesAllBranches() : false,
            ],
            // Ajustes de instalación (feature flags + región) para que la UI muestre/oculte
            // módulos (separación RIS/LIS). La seguridad real vive en el backend (middleware
            // feature.worklist); esto es solo para el menú lateral y la página de Configuración.
            'settings' => [
                'worklist_enabled' => (bool) \App\Models\Setting::get('worklist_enabled', true),
                'quirofano_enabled' => (bool) \App\Models\Setting::get('quirofano_enabled', false),
                'expediente_qx_enabled' => (bool) \App\Models\Setting::get('expediente_qx_enabled', false),
                'inventario_avanzado_enabled' => (bool) \App\Models\Setting::get('inventario_avanzado_enabled', false),
                'country' => \App\Models\Setting::get('country', 'MX'),
                'language' => \App\Models\Setting::get('language', 'es'),
                // Perfil de la App Procedimientos (qué tabs se muestran).
                'proc_radiologia' => (bool) \App\Models\Setting::get('proc_radiologia', true),
                'proc_hospitalario' => (bool) \App\Models\Setting::get('proc_hospitalario', false),
                // Modo demo sin marca: oculta logotipos y contacto de la clínica (ver config/app.php).
                'demo_hide_branding' => (bool) config('app.demo_hide_branding'),
                // Botones de acceso rápido con las cuentas de demostración en el login (apagado por
                // omisión: solo para una demo local sembrada con DemoUsersSeeder).
                'demo_quick_login' => (bool) config('app.demo_quick_login'),
            ],
            // Identidad de la clínica (marca blanca, config/branding.php).
            'branding' => \App\Support\Branding::forFrontend(),
            // Unidades para el selector global de la barra superior (solo si ve todas).
            'branches' => ($request->user() && $request->user()->seesAllBranches())
                ? \App\Models\Branch::orderBy('name')->get(['id', 'name'])
                : [],
            // Mensajes flash (ej. confirmación neutra de recuperación de contraseña).
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'errors' => $request->session()->get('errors')
                ? $request->session()->get('errors')->getBag('default')->getMessages()
                : (object) [],
        ];
    }
}
