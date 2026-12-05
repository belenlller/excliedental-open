<?php

namespace App\Models;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ítem del catálogo dental propio (condición o procedimiento).
 * Es la fuente de los `catalog_code` del odontograma; no se borra con historial (is_active).
 */
class DentalCatalogItem extends Model
{
    protected $fillable = [
        'code', 'name', 'type', 'is_whole_tooth', 'default_state', 'cdt_code', 'unit_price', 'iva_rate', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'type' => ToothEventType::class,
        // Ítem "de pieza completa" (extracción/ausencia/implante): NO admite superficie (null).
        // La marca vive en el catálogo (white label), no en códigos hardcodeados.
        'is_whole_tooth' => 'boolean',
        'default_state' => ToothEventState::class,
        // Monto SIN IVA. decimal:2 → string estable, sin errores de flotante.
        'unit_price' => 'decimal:2',
        // Tasa de IVA POR ÍTEM (IVA configurable por servicio). El presupuesto la recalcula por partida
        // server-side; NUNCA se toma del cliente.
        'iva_rate' => 'decimal:4',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Coherencia tipo↔default_state sellada al ESCRIBIR el catálogo (estados por enum).
     * El `default_state` es el estado que la paleta de charteo SUGIERE a la UI para este ítem
     * ({@see \App\Http\Controllers\DentalCatalogController::serialize()}). Si fuera incoherente con el
     * tipo (una condición con default PLANIFICADO, un procedimiento con default EXISTENTE), la UI
     * ofrecería un default que el alta del odontograma rechaza con 422
     * ({@see \App\Http\Controllers\OdontogramController::store()}) — una paleta rota en una clínica
     * white-label mal sembrada. Se valida con la MISMA regla del alta
     * ({@see \App\Enums\ToothEventType::allowsState()}) para que catálogo y charteo no puedan divergir.
     */
    protected static function booted(): void
    {
        static::saving(function (DentalCatalogItem $item): void {
            if ($item->type !== null
                && $item->default_state !== null
                && ! $item->type->allowsState($item->default_state)) {
                throw new \LogicException(
                    "Catálogo incoherente: el estado por defecto '{$item->default_state->value}' no aplica al tipo '{$item->type->value}'."
                );
            }

            // Coherencia condición↔facturación (regla que el propio seeder documenta:
            // «las condiciones no se cotizan (null)… no son servicios facturables → 0»). Una CONDICIÓN
            // es un HALLAZGO clínico, no un servicio: no lleva precio ni IVA. Solo se factura el
            // PROCEDIMIENTO que la trata. Sellarlo aquí evita dos incoherencias en una clínica
            // white-label mal sembrada:
            //   1) Un precio en una condición sugiere que un hallazgo es facturable — dato falso que
            //      podría filtrarse a un futuro camino de cobro/exportación. Se RECHAZA (intención
            //      explícita de tarifar un hallazgo).
            //   2) La columna `iva_rate` tiene DEFAULT 16% en BD (migración …000010): una condición
            //      creada sin tasa explícita quedaría persistida con 16% —un impuesto sobre algo no
            //      facturable—. Se NORMALIZA a 0 cuando no se declaró, para que el default de BD no
            //      aterrice sobre un hallazgo; una tasa >0 declarada a mano se RECHAZA por incoherente.
            if ($item->type === ToothEventType::CONDICION) {
                if ($item->unit_price !== null) {
                    throw new \LogicException(
                        'Catálogo incoherente: una condición (hallazgo) no es un servicio facturable; no puede llevar precio.'
                    );
                }

                if ($item->iva_rate === null) {
                    // El hallazgo no declaró tasa: se fija en 0 para que el DEFAULT 16% de la columna
                    // no lo grave. Así una condición jamás carga IVA aunque se cree fuera del seeder.
                    $item->iva_rate = 0;
                } elseif ((float) $item->iva_rate !== 0.0) {
                    throw new \LogicException(
                        'Catálogo incoherente: una condición (hallazgo) no es un servicio facturable; su tasa de IVA debe ser 0.'
                    );
                }
            }

            // Cotas del presupuesto honesto (mismo eje que «no fabricar impuesto»): el catálogo es la
            // fuente del monto Y la tasa que el plan recalcula POR PARTIDA server-side, nunca el cliente.
            // Sin cota, dos errores de captura de una clínica white-label mal sembrada
            // aterrizarían MUDOS en el presupuesto derivado ({@see \App\Http\Controllers\OdontogramController::treatmentPlan()}):
            //   1) Un `unit_price` NEGATIVO fabrica un subtotal negativo — un «descuento» disfrazado de
            //      servicio que ninguna línea del plan declara como tal (el descuento, si existe, es otra
            //      cosa; una tarifa de catálogo no puede ser < 0). Se rechaza al ESCRIBIR el catálogo.
            //   2) Un `iva_rate` fuera de [0,1] fabrica un impuesto imposible: negativo (resta impuesto),
            //      o > 100% — el error clásico de teclear `16`/`1.6` en la columna decimal(5,4) en vez de
            //      la fracción `0.16`, que el `whereIn(...iva_rate)` del plan multiplicaría sin chistar.
            //      Ningún régimen de IVA supera el 100%; la frontera 1.0 (inclusive) es holgada y segura.
            // Se sella el rango aquí (no se confía en que el capturista acierte), como el resto de la
            // coherencia del catálogo. La cota aplica al ítem facturable; una condición ya llegó aquí con
            // precio null e IVA 0 (sellado arriba), así que jamás la dispara.
            if ($item->unit_price !== null && (float) $item->unit_price < 0) {
                throw new \LogicException(
                    'Catálogo incoherente: el precio unitario no puede ser negativo.'
                );
            }

            if ($item->iva_rate !== null && ((float) $item->iva_rate < 0 || (float) $item->iva_rate > 1)) {
                throw new \LogicException(
                    'Catálogo incoherente: la tasa de IVA debe ser una fracción entre 0 (0%) y 1 (100%).'
                );
            }
        });
    }

    /** Eventos del odontograma que referencian este ítem (FK por `code`, no por id). */
    public function toothEvents(): HasMany
    {
        return $this->hasMany(ToothEvent::class, 'catalog_code', 'code');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    public function scopeConditions(Builder $q): Builder
    {
        return $q->where('type', ToothEventType::CONDICION->value);
    }

    public function scopeProcedures(Builder $q): Builder
    {
        return $q->where('type', ToothEventType::PROCEDIMIENTO->value);
    }
}
