<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

/**
 * Autorización A NIVEL DE OBJETO para el odontograma. Cierra el riesgo IDOR de
 * PHI heredado de HIS: el odontograma es expediente clínico y NO puede alcanzarse solo por ID.
 *
 * El candado de objeto es el MISMO que el del expediente del paciente ({@see PatientPolicy::view}):
 * quien no puede ver al paciente tampoco puede leer ni tocar su odontograma. La capacidad de
 * ESCRIBIR (agregar un evento) se controla además con el gate de escritura clínica en la ruta;
 * aquí se combina con el candado de objeto para que ambos deban cumplirse.
 */
class ToothEventPolicy
{
    /** Leer el odontograma vigente + su log: mismo candado de objeto que el expediente. */
    public function viewOdontogram(User $user, Patient $patient): bool
    {
        return app(PatientPolicy::class)->view($user, $patient);
    }

    /** Agregar un evento al odontograma: escritura clínica + acceso de objeto al expediente. */
    public function create(User $user, Patient $patient): bool
    {
        return $user->can('escribir-nota-clinica')
            && app(PatientPolicy::class)->view($user, $patient);
    }
}
