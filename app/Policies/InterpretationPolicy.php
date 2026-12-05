<?php

namespace App\Policies;

use App\Models\Interpretation;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Autorización A NIVEL DE OBJETO para una interpretación.
 *
 *  - Primero, alcanzar su procedimiento (StudyPolicy::view: unidad y médico asignado).
 *  - Quien escribe interpretaciones (`escribir-interpretacion`) ve todas las versiones, también los
 *    borradores y las prácticas de residentes.
 *  - Los demás perfiles con acceso a Procedimientos (técnico, capturista, dependencia, personal
 *    quirúrgico, administrativo) solo ven la interpretación oficial APROBADA: un borrador todavía no
 *    es resultado y una práctica de residente no es parte del expediente.
 */
class InterpretationPolicy
{
    /** Estado «Aprobado» de la interpretación (mismo valor que StudyStatus::APROBADO). */
    private const APROBADA = 11;

    public function view(User $user, Interpretation $interpretation): bool
    {
        $study = $interpretation->study;
        if ($study === null || ! Gate::forUser($user)->allows('view', $study)) {
            return false;
        }

        if (Gate::forUser($user)->allows('escribir-interpretacion')) {
            return true;
        }

        return $interpretation->kind !== 'practica' && (int) $interpretation->status === self::APROBADA;
    }
}
