<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\User;

/**
 * Autorización A NIVEL DE OBJETO para el procedimiento troncal (cierre de auditoría IDOR:
 * impresos/PDF/informes eran accesibles por ID con solo un gate de rol). Espeja el scoping
 * que ya aplican las bandejas (worklist/procedimientos):
 *
 *  - Sucursal: sin el permiso "ver todas las unidades", el usuario solo alcanza estudios
 *    de SU unidad (User::scopedBranch endurece igual: sin unidad asignada → sin alcance).
 *  - Médico asignado: un médico sin "ver-todos-estudios" solo alcanza los procedimientos
 *    donde es el médico asignado (radiologist_id), igual que su bandeja.
 */
class StudyPolicy
{
    public function view(User $user, Study $study): bool
    {
        // Candado por unidad (mismo criterio que User::scopedBranch()).
        if (! $user->seesAllBranches() && $study->branch_id !== ($user->branch_id ?? -1)) {
            return false;
        }

        // Candado "solo mis asignados" de los médicos (paridad con la bandeja de Procedimientos).
        $radiologistRoles = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
            UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];
        if (in_array($user->role, $radiologistRoles, true) && ! $user->seesAllStudies()) {
            return $study->radiologist_id === $user->id;
        }

        return true;
    }

    /**
     * Alta de un procedimiento: sin "ver todas las unidades" solo se registra en SU unidad
     * (el branch_id viaja en el request; la UI ya lo fija, aquí se exige server-side).
     */
    public function create(User $user, int $branchId): bool
    {
        return $user->seesAllBranches() || $branchId === ($user->branch_id ?? -1);
    }
}
