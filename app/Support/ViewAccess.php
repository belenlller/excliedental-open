<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Support\Facades\Gate;

/**
 * Resuelve la VISIBILIDAD y las CAPACIDADES (ver/crear/editar/eliminar) de cada vista para un
 * usuario, combinando: flag GLOBAL · override del USUARIO · plantilla del ROL · línea base (gate).
 *
 *   efectivo(cap) = globalOk AND ( override ?? plantilla ?? baseline(cap) ) AND verEfectivo
 *
 * - El ADMIN ve/puede todo lo globalmente activo.
 * - Vistas SENSIBLES: no escalan (override solo puede ocultar/restringir).
 * - crear/editar/eliminar requieren además poder VER la vista.
 */
class ViewAccess
{
    /** Mapa key => bool de VISIBILIDAD (ver). Compatibilidad con el menú y las pestañas. */
    public static function for(?User $user): array
    {
        $caps = self::capabilities($user);

        return array_map(fn ($c) => (bool) ($c['ver'] ?? false), $caps);
    }

    /** Mapa key => { ver, crear, editar, eliminar } (solo las capacidades soportadas). */
    public static function capabilities(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $isAdmin = ($user->role?->value ?? $user->role) === UserRole::ADMIN->value;
        $roleVal = $user->role?->value ?? (int) $user->role;

        $roleSettings = RoleViewSetting::where('role', $roleVal)->get()
            ->keyBy(fn ($r) => $r->view_key . '|' . $r->capability);
        $userOverrides = UserViewOverride::where('user_id', $user->id)->get()
            ->keyBy(fn ($r) => $r->view_key . '|' . $r->capability);

        $out = [];
        foreach (ViewRegistry::all() as $def) {
            $key = $def['key'];
            $globalOk = $def['feature'] === null || (bool) Setting::get($def['feature'], false);

            $supported = ViewRegistry::capsFor($key);
            $caps = [];

            // VER primero (las demás capacidades dependen de él).
            $verBaseline = $def['gate'] === null || Gate::forUser($user)->allows($def['gate']);
            $ver = self::resolve($key, 'ver', $verBaseline, $def, $globalOk, $isAdmin, $verBaseline, $roleSettings, $userOverrides);
            $caps['ver'] = $ver;

            foreach ($supported as $cap) {
                if ($cap === 'ver') {
                    continue;
                }
                $baseline = match ($cap) {
                    'crear' => $verBaseline, // si puede ver el módulo, por defecto puede agregar
                    'editar' => Gate::forUser($user)->allows('editar'),
                    'eliminar' => Gate::forUser($user)->allows('eliminar'),
                    default => false,
                };
                $val = self::resolve($key, $cap, $baseline, $def, $globalOk, $isAdmin, $verBaseline, $roleSettings, $userOverrides);
                $caps[$cap] = $val && $ver; // no se puede crear/editar/eliminar lo que no se ve
            }

            $out[$key] = $caps;
        }

        return $out;
    }

    /** Resuelve una (vista, capacidad). */
    private static function resolve(string $key, string $cap, bool $baseline, array $def, bool $globalOk, bool $isAdmin, bool $verBaseline, $roleSettings, $userOverrides): bool
    {
        if (! $globalOk) {
            return false;
        }
        if ($isAdmin) {
            return true;
        }

        $k = $key . '|' . $cap;
        $choice = $userOverrides->has($k)
            ? (bool) $userOverrides->get($k)->enabled
            : ($roleSettings->has($k) ? (bool) $roleSettings->get($k)->enabled : $baseline);

        // Sensible: no escala (override/plantilla solo puede restringir respecto al rol).
        if (! empty($def['sensitive'])) {
            $choice = $choice && $verBaseline;
        }

        return $choice;
    }

    /** ¿El usuario puede VER una vista? */
    public static function allows(?User $user, string $key): bool
    {
        return (bool) (self::for($user)[$key] ?? false);
    }

    /** ¿El usuario tiene una CAPACIDAD concreta sobre una vista? */
    public static function allowsCap(?User $user, string $key, string $cap): bool
    {
        return (bool) (self::capabilities($user)[$key][$cap] ?? false);
    }
}
