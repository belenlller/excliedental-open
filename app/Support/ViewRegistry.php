<?php

namespace App\Support;

use App\Enums\UserRole;

/**
 * Registro central de VISTAS activables (fuente única). Cada vista declara:
 *  - key: identificador estable (menu.* / proc.*).
 *  - label, group: para la UI del editor de permisos.
 *  - feature: flag GLOBAL del que depende (Setting); null = no depende de flag.
 *  - gate: permiso por rol existente (HandleInertiaRequests::can) que sirve de línea base.
 *  - roles: roles que la ven por DEFAULT (plantilla inicial); null = todos.
 *
 * Lo consumen: el menú (AppLayout), las pestañas de Procedimientos, el editor de
 * permisos por usuario/rol y el resolver de visibilidad (ViewAccess) + middleware view:.
 */
class ViewRegistry
{
    /** Capacidades posibles por vista. */
    public const CAPS = ['ver', 'crear', 'editar', 'eliminar'];

    /** Vistas SOLO de lectura (dashboards/reportes) o permisos especiales: solo capacidad 'ver'. */
    public const VIEW_ONLY = ['menu.inicio', 'menu.finanzas', 'menu.corte', 'menu.reportes', 'menu.creditos', 'scope.todas_unidades', 'scope.todos_estudios'];

    /** Capacidades soportadas por una vista. */
    public static function capsFor(string $key): array
    {
        return in_array($key, self::VIEW_ONLY, true) ? ['ver'] : self::CAPS;
    }

    /** Todas las vistas, en orden, agrupadas para la UI. */
    public static function all(): array
    {
        $ALL = null; // roles=null → visible para todos por default

        return [
            // ── Módulos del menú lateral ─────────────────────────────────────────
            ['key' => 'menu.inicio', 'label' => 'Inicio', 'group' => 'Menú', 'feature' => null, 'gate' => null, 'roles' => $ALL],
            ['key' => 'menu.agenda_qx', 'label' => 'AgendaQX', 'group' => 'Menú', 'feature' => 'quirofano_enabled', 'gate' => 'ver-agenda-qx', 'roles' => $ALL],
            ['key' => 'menu.worklist', 'label' => 'Lista de Trabajo', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-worklist', 'roles' => $ALL],
            ['key' => 'menu.interpretaciones', 'label' => 'Procedimientos', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'menu.pacientes', 'label' => 'Pacientes', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-pacientes', 'roles' => $ALL],
            ['key' => 'menu.catalogos', 'label' => 'Catálogos', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-catalogos', 'roles' => $ALL],
            ['key' => 'menu.finanzas', 'label' => 'Finanzas', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-finanzas', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.corte', 'label' => 'Corte de Caja', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-corte', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.facturacion', 'label' => 'Facturación', 'group' => 'Menú', 'feature' => null, 'gate' => 'facturar', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.cotizaciones', 'label' => 'Cotizaciones', 'group' => 'Menú', 'feature' => null, 'gate' => 'facturar', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.config_facturacion', 'label' => 'Config. Facturación', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-facturacion', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.reportes', 'label' => 'Reportes', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-reportes', 'roles' => $ALL],
            ['key' => 'menu.inventarios', 'label' => 'Inventarios', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-inventario', 'roles' => $ALL],
            ['key' => 'menu.marketing', 'label' => 'Marketing', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-marketing', 'roles' => $ALL],
            ['key' => 'menu.legales', 'label' => 'Doc. Legales', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-legales', 'roles' => $ALL],
            ['key' => 'menu.arco', 'label' => 'Derechos ARCO', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-legales', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.creditos', 'label' => 'Créditos IA', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-creditos', 'roles' => $ALL, 'sensitive' => true],

            // ── Pestañas de la App Procedimientos ────────────────────────────────
            ['key' => 'proc.interpretacion', 'label' => 'Interpretación', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.residente', 'label' => 'Residente (práctica)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            // 'proc.imagenes' (DICOM/PACS) NO se registra a propósito: es radiología, ya des-expuesta
            // al separar el RIS. El tab existe en el frontend (ALL_PROC_TABS) por herencia
            // del RIS de origen pero debe seguir oculto aquí.
            ['key' => 'proc.materiales', 'label' => 'Insumos consumidos', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.solicitud', 'label' => 'Datos de solicitud', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.anestesia', 'label' => 'Anestesia', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.checklist', 'label' => 'Cirugía segura', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.consentimientos', 'label' => 'Consentimientos', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.notasqx', 'label' => 'Notas Qx', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.enfermeria', 'label' => 'Enfermería', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.admision', 'label' => 'Hoja de ingreso (admisión)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.laboratorios', 'label' => 'Laboratorios / preoperatorios', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.ingreso', 'label' => 'Nota de ingreso', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.preoperatoria', 'label' => 'Nota preoperatoria', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.evoluciones', 'label' => 'Evoluciones', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.egreso', 'label' => 'Nota de egreso', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.kardex', 'label' => 'Kárdex de enfermería', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.recetas', 'label' => 'Recetas', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.fotografias', 'label' => 'Fotografías', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.implantes', 'label' => 'Implantes', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.histopatologia', 'label' => 'Histopatología', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],

            // ── Alcance (permisos especiales, no son pantallas) ──────────────────
            ['key' => 'scope.todas_unidades', 'label' => 'Ver todas las unidades', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-todas-sucursales', 'roles' => $ALL],
            // Ver TODOS los procedimientos (no solo los asignados al médico). Maestro/residente/admin por default.
            ['key' => 'scope.todos_estudios', 'label' => 'Ver todos los procedimientos', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-todos-estudios', 'roles' => $ALL],
        ];
    }

    /** Mapa key => definición. */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::all() as $v) {
            $out[$v['key']] = $v;
        }

        return $out;
    }

    /** Llaves válidas (para validación). */
    public static function keys(): array
    {
        return array_map(fn ($v) => $v['key'], self::all());
    }

    /** ¿La vista existe? */
    public static function exists(string $key): bool
    {
        return isset(self::byKey()[$key]);
    }
}
