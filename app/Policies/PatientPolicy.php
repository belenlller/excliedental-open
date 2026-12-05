<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

/**
 * Autorización A NIVEL DE OBJETO para el expediente del paciente (cierre de auditoría IDOR).
 *
 *  - Roles con la pantalla Pacientes (recepción/admin/quirúrgicos/técnico) acceden al
 *    expediente: son quienes lo operan. (Los pacientes no tienen unidad en el esquema
 *    actual; si se agrega, este es el punto único donde encajar ese candado.)
 *  - Médicos sin esa pantalla: solo pacientes donde tienen un procedimiento asignado
 *    (o todos, si tienen "ver-todos-estudios", como los docentes).
 *  - Cualquier otro rol autenticado (p. ej. DEPENDENCIA, que sí pasa el gate de lectura
 *    ver-interpretaciones) queda FUERA del expediente.
 */
class PatientPolicy
{
    public function view(User $user, Patient $patient): bool
    {
        if ($user->can('ver-pacientes')) {
            return true;
        }

        if ($user->can('ver-interpretaciones') && $user->role !== \App\Enums\UserRole::DEPENDENCIA) {
            return $user->seesAllStudies()
                || $patient->studies()->where('radiologist_id', $user->id)->exists();
        }

        return false;
    }
}
