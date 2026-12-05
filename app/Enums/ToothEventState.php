<?php

namespace App\Enums;

/**
 * Estado de un evento del odontograma (append-only; el estado vigente por pieza/superficie
 * se DERIVA del último evento — nunca se cachea).
 */
enum ToothEventState: string
{
    case EXISTENTE = 'existente';       // condición/hallazgo ya presente en la pieza
    case PLANIFICADO = 'planificado';   // procedimiento propuesto (llega del plan/presupuesto)
    case COMPLETADO = 'completado';     // procedimiento realizado

    public function label(): string
    {
        return match ($this) {
            self::EXISTENTE => 'Existente',
            self::PLANIFICADO => 'Planificado',
            self::COMPLETADO => 'Completado',
        };
    }

    /**
     * Rol semántico para el render (colores concretos son white-label, se resuelven en UI):
     * 'todo' = por hacer (rojo por defecto), 'done' = hecho (azul por defecto), 'base' = hallazgo.
     */
    public function renderRole(): string
    {
        return match ($this) {
            self::PLANIFICADO => 'todo',
            self::COMPLETADO => 'done',
            self::EXISTENTE => 'base',
        };
    }

    /**
     * ¿Un evento en este estado admite una FASE clínica (urgencia→funcional→estética)? La fase
     * SECUENCIA el plan de tratamiento, y el plan son solo las partidas
     * PLANIFICADAS ({@see \App\Models\ToothEvent::scopePlanned()}). Una condición EXISTENTE o un
     * procedimiento COMPLETADO no se priorizan por fase: una fase ahí sería dato muerto que nunca
     * aflora en el presupuesto por fase ({@see \App\Http\Controllers\OdontogramController::budgetByPhase()}).
     *
     * Es la fuente ÚNICA de la coherencia fase↔estado, compartida por el alta del odontograma
     * ({@see \App\Http\Controllers\OdontogramController::store()}, que RECHAZA 422 una fase sobre un
     * estado que no la admite) y la referencia de la UI
     * ({@see \App\Http\Controllers\OdontogramReferenceController::teeth()}, que expone `accepts_phase`
     * por estado): así el selector de fase de la UI solo aparece donde el alta la acepta, y las dos
     * capas no pueden divergir —mismo patrón que {@see ToothEventType::allowsState()} para el
     * estado↔tipo y {@see ToothSurface::appliesToRegion()} para la superficie↔anatomía—.
     */
    public function acceptsPhase(): bool
    {
        return $this === self::PLANIFICADO;
    }
}
