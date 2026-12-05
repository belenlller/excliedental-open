<?php

namespace Database\Seeders;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Models\DentalCatalogItem;
use Illuminate\Database\Seeder;

/**
 * Catálogo dental base. Nomenclatura clínica GENÉRICA estándar — NO identidad de
 * clínica (white label): cada clínica activa/oculta/extiende ítems en BD sin tocar código.
 * Idempotente: updateOrCreate por `code`, no duplica ni pisa desactivaciones de códigos ajenos.
 */
class DentalCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $conditions = ToothEventType::CONDICION->value;
        $procedures = ToothEventType::PROCEDIMIENTO->value;
        $base = ToothEventState::EXISTENTE->value;      // condición: hallazgo presente
        $planned = ToothEventState::PLANIFICADO->value; // procedimiento: propuesta del plan

        // [code, name, type, whole_tooth, default_state, unit_price, iva_rate]
        // whole_tooth: ítem sobre TODA la pieza (no admite superficie; el charteo lo rechaza si trae
        // una). Se marcan solo los ANATÓMICAMENTE inequívocos: una pieza ausente,
        // extraída o sustituida por implante no tiene caras M/D/V/L/O/I sobre las que chartear. Los
        // casos discutibles (¿corona/endodoncia por pieza o por superficie?) quedan en false hasta la
        // clasificación clínica del responsable del producto — se reclasifica en BD sin tocar código (white label).
        // unit_price: monto SUGERIDO base SIN IVA. GENÉRICO/parametrizable — cada
        // clínica ajusta su tarifa en BD (white label); las condiciones no se cotizan (null).
        // iva_rate: tasa POR SERVICIO (IVA configurable por servicio). Las condiciones/hallazgos no son
        // servicios facturables → 0. Los procedimientos llevan un DEFAULT PROVISIONAL de 16%: la
        // clasificación real exento-terapéutico (0%) vs gravado-estético (16%) es input clínico-fiscal
        // del responsable del producto; cambiar solo estos valores reclasifica sin tocar código (white label).
        $items = [
            // Condiciones / hallazgos (no presupuestables, no facturables → IVA 0)
            ['CARIES', 'Caries', $conditions, false, $base, null, 0.0000],
            ['AUSENTE', 'Diente ausente', $conditions, true, $base, null, 0.0000],
            ['FRACTURA', 'Fractura', $conditions, false, $base, null, 0.0000],
            ['REST_DEFECTUOSA', 'Restauración defectuosa', $conditions, false, $base, null, 0.0000],
            ['MOVILIDAD', 'Movilidad dental', $conditions, false, $base, null, 0.0000],
            ['DESGASTE', 'Desgaste / atrición', $conditions, false, $base, null, 0.0000],

            // Procedimientos (precio base sugerido sin IVA; tasa DEFAULT 16% pendiente de clasificar)
            ['RESINA', 'Resina compuesta', $procedures, false, $planned, 800.00, 0.1600],
            ['AMALGAMA', 'Amalgama', $procedures, false, $planned, 600.00, 0.1600],
            ['EXTRACCION', 'Extracción', $procedures, true, $planned, 900.00, 0.1600],
            ['ENDODONCIA', 'Tratamiento de conducto', $procedures, false, $planned, 3500.00, 0.1600],
            ['CORONA', 'Corona', $procedures, false, $planned, 5000.00, 0.1600],
            ['PROFILAXIS', 'Profilaxis (limpieza)', $procedures, true, $planned, 700.00, 0.1600],
            ['SELLADOR', 'Sellador de fosetas y fisuras', $procedures, false, $planned, 400.00, 0.1600],
            ['IMPLANTE', 'Implante', $procedures, true, $planned, 15000.00, 0.1600],
        ];

        foreach ($items as $i => [$code, $name, $type, $wholeTooth, $defaultState, $unitPrice, $ivaRate]) {
            DentalCatalogItem::updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'type' => $type,
                    'is_whole_tooth' => $wholeTooth,
                    'default_state' => $defaultState,
                    'unit_price' => $unitPrice,
                    'iva_rate' => $ivaRate,
                    'is_active' => true,
                    'sort_order' => $i,
                ],
            );
        }
    }
}
