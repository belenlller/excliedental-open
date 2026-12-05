<?php

namespace App\Enums;

/**
 * Fase clínica de una partida del plan de tratamiento: el plan se secuencia
 * por prioridad — primero lo urgente, luego lo funcional y al final lo estético. Solo aplica a
 * eventos PLANIFICADOS; una condición existente no tiene fase.
 *
 * El orden (1/2/3) lo fija el dominio, no la UI: {@see self::order()} secuencia el presupuesto
 * por fase. Los colores/etiquetas visibles son white-label y se resuelven en la UI.
 */
enum TreatmentPhase: string
{
    case URGENCIA = 'urgencia';     // fase 1: dolor/infección/control de riesgo
    case FUNCIONAL = 'funcional';   // fase 2: restaurar función masticatoria
    case ESTETICA = 'estetica';     // fase 3: estética y acabados

    public function label(): string
    {
        return match ($this) {
            self::URGENCIA => 'Urgencia',
            self::FUNCIONAL => 'Funcional',
            self::ESTETICA => 'Estética',
        };
    }

    /** Orden de ejecución del plan (1 = primero). Lo define el dominio, no el render. */
    public function order(): int
    {
        return match ($this) {
            self::URGENCIA => 1,
            self::FUNCIONAL => 2,
            self::ESTETICA => 3,
        };
    }
}
