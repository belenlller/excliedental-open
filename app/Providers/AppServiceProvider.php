<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if (config('app.env') === 'production' || str_starts_with(config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        $this->defineGates();
    }

    /**
     * Autorización por rol. El PIN NO autoriza nada — solo identifica al cobrador.
     * Fuente de verdad del rol: App\Enums\UserRole. Estos Gates se usan en rutas (middleware
     * `can:`), en controladores (`Gate::authorize`) y se exponen a la UI vía HandleInertiaRequests.
     */
    private function defineGates(): void
    {
        // Helper: ¿el rol del usuario está en la lista permitida?
        $isAny = fn (User $u, array $roles) => in_array($u->role, $roles, true);

        // Admin total.
        Gate::define('es-admin', fn (User $u) => $u->role === UserRole::ADMIN);

        // --- Grupos de roles (matriz de permisos definida por producto, 2026-06-18) ---
        $admins = [UserRole::ADMIN, UserRole::ADMINISTRATIVO];
        $medicos = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO];
        // Capturista = perfil de apoyo de captura inicial: ve TODAS las pantallas del admin
        // pero en modo "solo agregar" (no edita ni elimina — se refuerza con los gates `editar`/`eliminar`).
        $cap = UserRole::CAPTURISTA;
        // Personal operativo de recepción: Recepción + Técnico (el técnico hace además "lo de recepción").
        $recepcion = [UserRole::RECEPCION, UserRole::TECNICO];
        // Hospital Escuela: roles docentes de radiología (maestro firma/califica, residente practica).
        $maestro = UserRole::RADIOLOGO_MAESTRO;
        $residente = UserRole::RADIOLOGO_RESIDENTE;
        $docentes = [$maestro, $residente];
        // Roles clínicos del quirófano (cirugía ambulatoria): cirujano, anestesiólogo, enfermería.
        $quirurgicos = UserRole::quirurgicos();

        // Gestión administrativa "completa" → solo Admin (Administrativo se limitó a sus 9 pantallas).
        Gate::define('ver-reportes', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        Gate::define('gestionar-marketing', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        Gate::define('gestionar-legales', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        // Config de facturación (emisores/CSD, motivos de descuento) → Admin (+ capturista solo-agregar).
        Gate::define('gestionar-facturacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        // DICOM / Worklist (infraestructura) → Admin (+ capturista). NO Administrativo.
        Gate::define('gestionar-dicom', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));
        // Panel de Créditos IA → Admin (+ capturista, solo lectura; las recargas siguen admin-only).
        Gate::define('ver-creditos', fn (User $u) => $isAny($u, [UserRole::ADMIN, $cap]));

        // Pantallas que comparten Admin + Administrativo (+ capturista solo-agregar).
        Gate::define('gestionar-catalogos', fn (User $u) => $isAny($u, [...$admins, $cap]));
        Gate::define('ver-finanzas', fn (User $u) => $isAny($u, [...$admins, $cap]));
        Gate::define('gestionar-inventario', fn (User $u) => $isAny($u, [...$admins, $cap]));

        // Cobro / POS: admin/administrativo + recepción/técnico + capturista.
        Gate::define('cobrar', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // Corte de caja: quien cobra ve SU corte. (Decisión del cliente: recepción también
        // puede ver el de otros + el corte maestro — más apertura de la recomendada, pero pedida.)
        Gate::define('ver-corte', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        Gate::define('ver-corte-todos', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // Facturación CFDI: admin/administrativo + recepción/técnico + capturista.
        Gate::define('facturar', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));

        // Interpretaciones: escribir y aprobar → médicos (radiólogo / externo) + admin (superusuario).
        // Nota NOM-004: en producción el aprobador/firmante real debe ser el médico; el admin se incluye
        // como superusuario operativo (consistente con escribir-nota-clinica). El sello de autoría queda
        // registrado con el usuario que aprueba.
        // Escribir → médicos + admin + docentes (maestro y residente; el residente solo genera
        // borradores/práctica, no firma — la firma se controla con aprobar-interpretacion).
        Gate::define('escribir-interpretacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, ...$docentes]));
        // Aprobar/firmar → médicos + admin + maestro (NO el residente: practica pero no firma oficial).
        Gate::define('aprobar-interpretacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, $maestro]));
        // Notas clínicas del expediente (NOM-004): médicos + admin + personal quirúrgico (cirujano/anestesiólogo).
        Gate::define('escribir-nota-clinica', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, UserRole::CIRUJANO, UserRole::ANESTESIOLOGO]));
        // Apoyo radiológico: adjuntar DICOM, dictado y apoyo IA (MedGemma). Personal de radiología + docentes.
        Gate::define('apoyo-radiologia', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, ...$docentes]));

        // --- Hospital Escuela / docencia ---
        // Gestión docente: programa Residentes Aplicados, calificar, tablero del maestro. Maestro + admin.
        Gate::define('gestionar-docencia', fn (User $u) => $isAny($u, [UserRole::ADMIN, $maestro]));
        // Ver TODOS los estudios sin el filtro "solo los míos asignados". Por defecto un médico/residente
        // solo ve los procedimientos donde es el radiólogo asignado; admin + docentes ven todo (práctica).
        Gate::define('ver-todos-estudios', fn (User $u) => $isAny($u, [...$admins, ...$docentes]));

        // Acceso por PANTALLA (matriz 2026-06-18). Médico (radiólogo) → SOLO Procedimientos.
        Gate::define('ver-agenda', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // AgendaQX (agenda de quirófanos): además de recepción/admin, los MÉDICOS (cirujanos)
        // que programan/consultan sus cirugías. Gateada también por el feature flag quirofano.
        Gate::define('ver-agenda-qx', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, ...$quirurgicos, $cap]));
        Gate::define('ver-worklist', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$quirurgicos, $cap]));
        Gate::define('ver-pacientes', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$quirurgicos, $cap]));
        // Captura de datos desde la foto de una identificación (IA): solo quien puede dar de alta pacientes,
        // con las reglas de las dos pantallas donde está el botón: Pacientes (`ver-pacientes` y crear en
        // `menu.pacientes`, como `patients.store`) o el alta de procedimiento con paciente nuevo de la Lista
        // de trabajo (`ver-worklist` y crear en `menu.worklist`, como `studies.store`).
        Gate::define('capturar-identificacion', fn (User $u) => (Gate::forUser($u)->allows('ver-pacientes')
                && \App\Support\ViewAccess::allowsCap($u, 'menu.pacientes', 'crear'))
            || (Gate::forUser($u)->allows('ver-worklist')
                && \App\Support\ViewAccess::allowsCap($u, 'menu.worklist', 'crear')));
        Gate::define('ver-interpretaciones', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, $cap, UserRole::DEPENDENCIA, ...$docentes, ...$quirurgicos]));

        // --- Acciones transversales (solo-agregar del capturista + candado de borrado) ---
        // Editar (PUT/PATCH de datos): todos MENOS capturista y dependencia (que solo ven/agregan).
        Gate::define('editar', fn (User $u) => ! $isAny($u, [$cap, UserRole::DEPENDENCIA]));
        // Eliminar registros: SOLO Admin + Administrativo. (Los datos clínicos núcleo —paciente,
        // estudio/procedimiento, interpretación— no tienen ruta de borrado: nadie los elimina.)
        Gate::define('eliminar', fn (User $u) => $isAny($u, $admins));

        // Ver datos de otra sucursal (consolidado): solo Admin. Los demás quedan a su branch_id.
        Gate::define('ver-todas-sucursales', fn (User $u) => $u->role === UserRole::ADMIN);

        // Cancelar un estudio (con motivo): personal administrativo/operativo — NO los médicos
        // (decisión de producto, se enteran los administradores). Admin + Administrativo + Recepción + Técnico.
        Gate::define('cancelar-estudio', fn (User $u) => $isAny($u, [...$admins, ...$recepcion]));

        // Entregar resultados (pestaña de entrega en /main): mismo personal de recepción + admin.
        Gate::define('entregar-resultados', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
    }
}
