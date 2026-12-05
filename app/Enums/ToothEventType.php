<?php

namespace App\Enums;

/** Naturaleza de un evento del odontograma: hallazgo (condición) vs. acto (procedimiento). */
enum ToothEventType: string
{
    case CONDICION = 'condicion';         // caries, fractura, ausencia… (catálogo de condiciones)
    case PROCEDIMIENTO = 'procedimiento'; // resina, endodoncia, extracción… (catálogo propio)

    public function label(): string
    {
        return match ($this) {
            self::CONDICION => 'Condición',
            self::PROCEDIMIENTO => 'Procedimiento',
        };
    }

    /**
     * ¿La máquina de estados del odontograma admite este estado para esta naturaleza de evento?
     * (Estados por enum: la máquina no es libre.)
     *
     *  - CONDICION: un HALLAZGO presente → solo EXISTENTE. No se "planifica" ni se "completa" una
     *    caries; lo que se planifica/completa es el PROCEDIMIENTO que la trata.
     *  - PROCEDIMIENTO: un ACTO → PLANIFICADO o COMPLETADO, nunca EXISTENTE (un acto no es un hallazgo).
     *
     * Es la fuente ÚNICA de la coherencia estado↔tipo, compartida por el alta del odontograma
     * ({@see \App\Http\Controllers\OdontogramController::store()}) y el guard del catálogo
     * ({@see \App\Models\DentalCatalogItem::booted()}): así el default que la paleta SUGIERE nunca
     * puede ser uno que el alta rechace, y las dos capas no pueden divergir.
     */
    public function allowsState(ToothEventState $state): bool
    {
        return match ($this) {
            self::CONDICION => $state === ToothEventState::EXISTENTE,
            self::PROCEDIMIENTO => $state !== ToothEventState::EXISTENTE,
        };
    }
}
