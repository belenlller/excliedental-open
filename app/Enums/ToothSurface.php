<?php

namespace App\Enums;

/**
 * Superficie dental afectada (nomenclatura clínica estándar). Un evento sobre toda la pieza
 * (p. ej. extracción, ausencia) no lleva superficie (null). Multi-superficie = varios eventos.
 */
enum ToothSurface: string
{
    case OCLUSAL = 'O';    // cara masticatoria de premolares y molares (posteriores); los anteriores usan INCISAL
    case MESIAL = 'M';
    case DISTAL = 'D';
    case VESTIBULAR = 'V'; // vestibular / bucal / labial
    case LINGUAL = 'L';    // lingual / palatino
    case INCISAL = 'I';

    public function label(): string
    {
        return match ($this) {
            self::OCLUSAL => 'Oclusal',
            self::MESIAL => 'Mesial',
            self::DISTAL => 'Distal',
            self::VESTIBULAR => 'Vestibular',
            self::LINGUAL => 'Lingual',
            self::INCISAL => 'Incisal',
        };
    }

    /**
     * ¿Esta superficie de MORDIDA aplica a una pieza de esta región anatómica? Es la ÚNICA
     * definición de la regla superficie↔anatomía del dominio: la INCISAL (borde de corte) es
     * exclusiva de los dientes ANTERIORES (incisivos y caninos) y la OCLUSAL (cara masticatoria)
     * de los POSTERIORES (premolares y molares); las demás superficies (mesial/distal/vestibular/
     * lingual) aplican a cualquier pieza. La región anatómica se deriva de la sola notación FDI
     * ({@see \App\Models\ToothEvent::isAnteriorFdi()}).
     *
     * TRES puntos del código deciden esta misma regla y hasta ahora la re-implementaban por
     * separado —el alta valida (422) ({@see \App\Http\Controllers\OdontogramController::store()}),
     * el ORM sella (\LogicException) ({@see \App\Models\ToothEvent}) y la referencia de la UI ofrece
     * solo lo válido ({@see \App\Http\Controllers\OdontogramReferenceController::allowedSurfaces()})—.
     * Tres copias de una misma regla pueden DIVERGIR: editar una y olvidar las otras haría que la UI
     * ofrezca una superficie que el alta rechaza (422), o que el ORM selle algo que el alta acepta.
     * Se centraliza aquí (una sola fuente de verdad, como el rol de render o el orden de fases) para
     * que las tres puertas no puedan discrepar.
     */
    public function appliesToRegion(bool $isAnterior): bool
    {
        return match ($this) {
            self::INCISAL => $isAnterior,
            self::OCLUSAL => ! $isAnterior,
            default => true,
        };
    }
}
