<?php

namespace App\Http\Controllers;

use App\Models\DentalCatalogItem;
use Illuminate\Http\JsonResponse;

/**
 * Catálogo dental propio: la PALETA de ítems chartables del odontograma.
 *
 * El alta de eventos ({@see OdontogramController::store()}) consume un `catalog_code`, pero hasta
 * ahora nada exponía al cliente los códigos VÁLIDOS: la UI Vue de charteo (siguiente rebanada) no
 * tenía de dónde poblar su paleta de condiciones/procedimientos. Este endpoint la sirve.
 *
 * NO es PHI: es nomenclatura clínica GENÉRICA del catálogo (white label — el `name` es un término
 * dental estándar, no la identidad de la clínica). Devuelve solo los ítems ACTIVOS (`is_active`),
 * respetando la baja lógica del catálogo. Incluye la misma metadata de RENDER derivada de los
 * enums que la API del odontograma ({@see OdontogramController::serialize()}) — rol semántico y
 * etiquetas clínicas— para que el cliente Vue (que no puede importar los enums PHP) no duplique la
 * fuente de verdad del dominio.
 */
class DentalCatalogController extends Controller
{
    /** Ítems ACTIVOS del catálogo dental, ordenados para la paleta de charteo. */
    public function index(): JsonResponse
    {
        $items = DentalCatalogItem::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->map(fn (DentalCatalogItem $item) => $this->serialize($item))
            ->values();

        return response()->json(['items' => $items]);
    }

    /**
     * Proyección segura de un ítem del catálogo para la paleta. El precio y la tasa de IVA son del
     * catálogo (fuente de verdad server-side); el presupuesto real se recalcula SIEMPRE en el
     * servidor por partida ({@see OdontogramController::treatmentPlan()}), nunca desde estos valores
     * del cliente. El `default_state` orienta a la UI sobre el estado natural del ítem (una condición
     * nace EXISTENTE; un procedimiento, PLANIFICADO), pero el estado real lo valida el alta.
     *
     * @return array<string,mixed>
     */
    private function serialize(DentalCatalogItem $item): array
    {
        $unitPrice = $item->unit_price;

        return [
            'code' => $item->code,
            'name' => $item->name,
            'type' => $item->type->value,
            'type_label' => $item->type->label(),
            // Ítem sobre TODA la pieza (extracción/ausencia/implante): la UI no ofrece superficie y
            // el alta la rechaza si llega una ({@see OdontogramController::store()}).
            'is_whole_tooth' => $item->is_whole_tooth,
            'default_state' => $item->default_state->value,
            'default_state_label' => $item->default_state->label(),
            // Rol semántico del render (no color): la UI white-label mapea rol→color por marca.
            'default_state_role' => $item->default_state->renderRole(),
            // Monto SIN IVA (nullable: las condiciones no se cotizan). El total se deriva server-side.
            'unit_price' => $unitPrice !== null ? round((float) $unitPrice, 2) : null,
            'iva_rate' => (float) $item->iva_rate,
        ];
    }
}
