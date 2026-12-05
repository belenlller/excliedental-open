<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\ViewRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

/**
 * Zona de Configuración: datos del usuario, región y ajustes del sistema
 * (feature flags que separan RIS/LIS por instalación).
 */
class SettingsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Settings', [
            // Tarjeta Usuario
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => $user->role?->label() ?? 'Personal',
            ],
            // Tarjeta Región + Configuración del Sistema (compartidas globalmente vía
            // HandleInertiaRequests; aquí van explícitas para la página).
            'region' => [
                'country' => Setting::get('country', 'MX'),
                'language' => Setting::get('language', 'es'),
            ],
            'system' => [
                'worklist_enabled' => (bool) Setting::get('worklist_enabled', true),
                'quirofano_enabled' => (bool) Setting::get('quirofano_enabled', false),
                'expediente_qx_enabled' => (bool) Setting::get('expediente_qx_enabled', false),
                'inventario_avanzado_enabled' => (bool) Setting::get('inventario_avanzado_enabled', false),
                'residente_ia_enabled' => (bool) Setting::get('residente_ia_enabled', false),
            ],
            // Tarjeta "App Procedimientos": perfil de tabs (Radiología / Hospitalario).
            'procedures' => [
                'proc_radiologia' => (bool) Setting::get('proc_radiologia', true),
                'proc_hospitalario' => (bool) Setting::get('proc_hospitalario', false),
            ],
            // Datos de la empresa (unidad médica): branding y fiscales.
            'company' => [
                'name' => Setting::get('company_name', \App\Support\Branding::name()),
                'rfc' => Setting::get('company_rfc', ''),
                'address' => Setting::get('company_address', ''),
                'phone' => Setting::get('company_phone', ''),
                'logo_url' => Setting::get('company_logo_path')
                    ? Storage::disk('public')->url(Setting::get('company_logo_path'))
                    : null,
            ],
            // Solo el admin puede tocar región y sistema.
            'isAdmin' => $isAdmin = ($user->role?->value ?? $user->role) === UserRole::ADMIN->value,
            // ── Usuarios y permisos (solo admin) ──
            'users' => $isAdmin ? User::with('branch:id,name')->orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role?->value ?? $u->role,
                'role_label' => $u->role?->label() ?? 'Personal',
                'branch_id' => $u->branch_id,
                'branch' => $u->branch?->name,
                'pin' => $u->pin,
                'show_kpis' => (bool) $u->show_kpis,
                'active' => (bool) $u->active,
                'professional_id' => $u->professional_id,
            ]) : [],
            'branches' => $isAdmin ? Branch::orderBy('name')->get(['id', 'name']) : [],
            'roles' => collect(UserRole::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()]),
            // Registro de vistas agrupado + estado actual de plantillas por rol y overrides por usuario.
            'viewGroups' => $isAdmin ? $this->viewGroups() : [],
            // Plantillas/overrides keyed por "view_key|capability".
            'roleViewSettings' => $isAdmin ? RoleViewSetting::all()
                ->groupBy('role')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])) : [],
            'userViewOverrides' => $isAdmin ? UserViewOverride::all()
                ->groupBy('user_id')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])) : [],
            // Línea base por rol y capacidad (para mostrar el valor efectivo cuando "Hereda").
            'roleBaselines' => $isAdmin ? $this->roleBaselines() : [],
        ]);
    }

    /** Vistas del registro agrupadas por su grupo, con sus capacidades soportadas. */
    private function viewGroups(): array
    {
        $groups = [];
        foreach (ViewRegistry::all() as $v) {
            $groups[$v['group']][] = [
                'key' => $v['key'], 'label' => $v['label'],
                'feature' => $v['feature'], 'sensitive' => $v['sensitive'] ?? false,
                'caps' => ViewRegistry::capsFor($v['key']),
            ];
        }

        return collect($groups)->map(fn ($views, $group) => ['group' => $group, 'views' => $views])->values()->all();
    }

    /** Para cada rol: línea base por (vista|capacidad), sin plantilla ni override. */
    private function roleBaselines(): array
    {
        $gate = fn ($probe, $g) => $g === null || \Illuminate\Support\Facades\Gate::forUser($probe)->allows($g);
        $out = [];
        foreach (UserRole::cases() as $role) {
            $probe = new User();
            $probe->role = $role;
            $map = [];
            foreach (ViewRegistry::all() as $v) {
                $verB = $gate($probe, $v['gate']);
                foreach (ViewRegistry::capsFor($v['key']) as $cap) {
                    $base = match ($cap) {
                        'ver' => $verB,
                        'crear' => $verB,
                        'editar' => $gate($probe, 'editar'),
                        'eliminar' => $gate($probe, 'eliminar'),
                        default => false,
                    };
                    // crear/editar/eliminar requieren ver.
                    $map[$v['key'] . '|' . $cap] = $cap === 'ver' ? $base : ($base && $verB);
                }
            }
            $out[$role->value] = $map;
        }

        return $out;
    }

    /** Actualiza el correo del usuario en sesión. */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $user->update(['email' => $data['email']]);

        return back()->with('success', 'Correo actualizado.');
    }

    /** Cambio de contraseña con verificación de la actual. */
    public function updatePassword(Request $request)
    {
        $user = $request->user();
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ]);

        $user->update(['password' => $request->password]);

        return back()->with('success', 'Contraseña actualizada.');
    }

    /** Región (país e idioma) — solo admin. */
    public function updateRegion(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'country' => ['required', 'string', 'size:2'],
            'language' => ['required', 'string', 'max:5'],
        ]);

        Setting::set('country', strtoupper($data['country']));
        Setting::set('language', $data['language']);

        return back()->with('success', 'Región actualizada.');
    }

    /** Configuración del sistema (feature flags) — solo admin. */
    public function updateSystem(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'worklist_enabled' => ['required', 'boolean'],
            'quirofano_enabled' => ['required', 'boolean'],
            'expediente_qx_enabled' => ['required', 'boolean'],
            'inventario_avanzado_enabled' => ['required', 'boolean'],
            'residente_ia_enabled' => ['required', 'boolean'],
        ]);

        Setting::set('worklist_enabled', $data['worklist_enabled']);
        Setting::set('quirofano_enabled', $data['quirofano_enabled']);
        Setting::set('expediente_qx_enabled', $data['expediente_qx_enabled']);
        Setting::set('inventario_avanzado_enabled', $data['inventario_avanzado_enabled']);
        Setting::set('residente_ia_enabled', $data['residente_ia_enabled']);

        return back()->with('success', 'Configuración del sistema actualizada.');
    }

    /** Perfil de la App Procedimientos (qué tabs se muestran) — solo admin. */
    public function updateProcedures(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'proc_radiologia' => ['required', 'boolean'],
            'proc_hospitalario' => ['required', 'boolean'],
        ]);

        Setting::set('proc_radiologia', $data['proc_radiologia']);
        Setting::set('proc_hospitalario', $data['proc_hospitalario']);

        return back()->with('success', 'Configuración de App Procedimientos actualizada.');
    }

    /** Datos de la empresa (unidad médica) — solo admin. */
    public function updateCompany(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        Setting::set('company_name', $data['name']);
        Setting::set('company_rfc', $data['rfc'] ?? '');
        Setting::set('company_address', $data['address'] ?? '');
        Setting::set('company_phone', $data['phone'] ?? '');

        if ($request->hasFile('logo')) {
            Setting::set('company_logo_path', $request->file('logo')->store('company', 'public'));
        }

        return back()->with('success', 'Datos de la empresa actualizados.');
    }

    /** Alta/edición de usuario — solo admin (movido de Catálogos). */
    public function storeUser(Request $request)
    {
        $this->authorizeAdmin($request);
        $request->validate([
            'id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $request->id,
            'password' => $request->id ? 'nullable|string|min:6' : 'required|string|min:6',
            'role' => ['required', \Illuminate\Validation\Rule::enum(UserRole::class)],
            'branch_id' => 'nullable|exists:branches,id',
            'show_kpis' => 'required|boolean',
            'active' => 'required|boolean',
            'professional_id' => 'nullable|string|max:50',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
        ]);

        DB::transaction(function () use ($request) {
            $data = [
                'name' => $request->name,
                'email' => $request->email,
                'role' => $request->role,
                'branch_id' => $request->branch_id,
                'show_kpis' => $request->show_kpis,
                'active' => $request->active,
                'professional_id' => $request->professional_id,
            ];
            if ($request->hasFile('signature')) {
                $data['signature_path'] = $request->file('signature')->store('signatures', 'public');
            }
            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }
            if (! $request->id) {
                do {
                    $pin = str_pad((string) rand(0, 9999), 4, '0', STR_PAD_LEFT);
                } while (User::where('pin', $pin)->exists());
                $data['pin'] = $pin;
            }
            User::updateOrCreate(['id' => $request->id], $data);
        });

        return back()->with('success', 'Usuario guardado exitosamente.');
    }

    /** Guarda los OVERRIDES de vistas de un usuario (3 estados por vista). */
    public function saveUserPermissions(Request $request, int $userId)
    {
        $this->authorizeAdmin($request);
        $user = User::findOrFail($userId);

        // overrides: { view_key: 'inherit' | 'on' | 'off' }
        $data = $request->validate(['overrides' => 'present|array']);

        DB::transaction(function () use ($user, $data) {
            foreach ($data['overrides'] as $composite => $state) {
                [$key, $cap] = array_pad(explode('|', $composite, 2), 2, 'ver');
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                if ($state === 'inherit') {
                    UserViewOverride::where('user_id', $user->id)->where('view_key', $key)->where('capability', $cap)->delete();
                } elseif (in_array($state, ['on', 'off'], true)) {
                    UserViewOverride::updateOrCreate(
                        ['user_id' => $user->id, 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => $state === 'on'],
                    );
                }
            }
        });

        return back()->with('success', "Permisos de {$user->name} actualizados.");
    }

    /** Guarda la PLANTILLA de vistas de un rol (default que heredan sus usuarios). */
    public function saveRolePermissions(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'role' => 'required|integer',
            'settings' => 'present|array', // { view_key: 'default' | 'on' | 'off' }
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['settings'] as $composite => $state) {
                [$key, $cap] = array_pad(explode('|', $composite, 2), 2, 'ver');
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                if ($state === 'default') {
                    RoleViewSetting::where('role', $data['role'])->where('view_key', $key)->where('capability', $cap)->delete();
                } elseif (in_array($state, ['on', 'off'], true)) {
                    RoleViewSetting::updateOrCreate(
                        ['role' => $data['role'], 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => $state === 'on'],
                    );
                }
            }
        });

        return back()->with('success', 'Plantilla del rol actualizada.');
    }

    private function authorizeAdmin(Request $request): void
    {
        $role = $request->user()->role;
        abort_unless(($role?->value ?? $role) === 1, 403);
    }
}
