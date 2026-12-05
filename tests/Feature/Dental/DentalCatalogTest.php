<?php

namespace Tests\Feature\Dental;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Models\DentalCatalogItem;
use App\Models\Patient;
use App\Models\ToothEvent;
use Database\Seeders\DentalCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Catálogo dental propio + su FK real con el odontograma.
 * Verdad de dominio: FK a catálogo con restrictOnDelete (nunca cascade); no se borra catálogo
 * con historial. White label: la siembra es nomenclatura genérica, sin identidad de clínica.
 */
class DentalCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Pía',
            'paternal_last_name' => 'Hernández',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
    }

    public function test_seeder_es_idempotente_y_no_duplica(): void
    {
        $this->seed(DentalCatalogSeeder::class);
        $primer = DentalCatalogItem::count();

        $this->seed(DentalCatalogSeeder::class); // segunda corrida

        $this->assertGreaterThan(0, $primer);
        $this->assertSame($primer, DentalCatalogItem::count(), 'updateOrCreate no debe duplicar');
    }

    public function test_scopes_separan_condiciones_y_procedimientos(): void
    {
        $this->seed(DentalCatalogSeeder::class);

        $this->assertGreaterThan(0, DentalCatalogItem::conditions()->count());
        $this->assertGreaterThan(0, DentalCatalogItem::procedures()->count());
        // CARIES es condición, RESINA es procedimiento (siembra base).
        $this->assertSame(ToothEventType::CONDICION, DentalCatalogItem::where('code', 'CARIES')->first()->type);
        $this->assertSame(ToothEventType::PROCEDIMIENTO, DentalCatalogItem::where('code', 'RESINA')->first()->type);
    }

    public function test_default_state_castea_a_enum(): void
    {
        $this->seed(DentalCatalogSeeder::class);

        $this->assertSame(ToothEventState::EXISTENTE, DentalCatalogItem::where('code', 'CARIES')->first()->default_state);
        $this->assertSame(ToothEventState::PLANIFICADO, DentalCatalogItem::where('code', 'RESINA')->first()->default_state);
    }

    public function test_catalogo_rechaza_default_state_incoherente_con_el_tipo(): void
    {
        // Una CONDICIÓN es un hallazgo → solo puede nacer EXISTENTE. Sembrar el catálogo con una
        // condición cuyo default sea PLANIFICADO ofrecería a la paleta un default que el alta del
        // odontograma rechaza con 422: el guard del modelo lo impide al escribir (misma regla,
        // ToothEventType::allowsState) para que catálogo y charteo no diverjan.
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'CONDICION_MAL',
            'name' => 'Condición con default incoherente',
            'type' => ToothEventType::CONDICION,
            'default_state' => ToothEventState::PLANIFICADO,
        ]);
    }

    public function test_catalogo_rechaza_procedimiento_con_default_existente(): void
    {
        // Un PROCEDIMIENTO es un acto → PLANIFICADO/COMPLETADO, nunca EXISTENTE (espejo del caso anterior).
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'PROCEDIMIENTO_MAL',
            'name' => 'Procedimiento con default incoherente',
            'type' => ToothEventType::PROCEDIMIENTO,
            'default_state' => ToothEventState::EXISTENTE,
        ]);
    }

    public function test_catalogo_admite_defaults_coherentes(): void
    {
        // Combinaciones coherentes: condición EXISTENTE y procedimiento COMPLETADO se persisten.
        $condicion = DentalCatalogItem::create([
            'code' => 'CONDICION_OK', 'name' => 'Hallazgo', 'type' => ToothEventType::CONDICION,
            'default_state' => ToothEventState::EXISTENTE,
        ]);
        $procedimiento = DentalCatalogItem::create([
            'code' => 'PROCEDIMIENTO_OK', 'name' => 'Acto', 'type' => ToothEventType::PROCEDIMIENTO,
            'default_state' => ToothEventState::COMPLETADO,
        ]);

        $this->assertTrue($condicion->exists);
        $this->assertTrue($procedimiento->exists);
    }

    public function test_catalogo_rechaza_condicion_con_precio(): void
    {
        // Una CONDICIÓN es un hallazgo, no un servicio: no se factura. Sembrar una
        // condición con precio sugiere que un hallazgo es cobrable — dato falso que el guard rechaza.
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'CONDICION_CON_PRECIO', 'name' => 'Hallazgo tarifado',
            'type' => ToothEventType::CONDICION, 'default_state' => ToothEventState::EXISTENTE,
            'unit_price' => 500.00,
        ]);
    }

    public function test_catalogo_rechaza_condicion_con_iva_declarado(): void
    {
        // Espejo del anterior: una tasa de IVA >0 declarada a mano sobre un hallazgo es incoherente
        // (no hay servicio que gravar). Se rechaza en vez de aceptar un impuesto sobre algo no facturable.
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'CONDICION_CON_IVA', 'name' => 'Hallazgo gravado',
            'type' => ToothEventType::CONDICION, 'default_state' => ToothEventState::EXISTENTE,
            'iva_rate' => 0.1600,
        ]);
    }

    public function test_condicion_sin_iva_declarado_no_hereda_el_default_16(): void
    {
        // La columna `iva_rate` tiene DEFAULT 16% en BD: una condición creada SIN tasa explícita
        // quedaría persistida con 16% —un impuesto sobre un hallazgo no facturable—. El guard la
        // normaliza a 0 para que el default de BD no aterrice sobre una condición.
        $condicion = DentalCatalogItem::create([
            'code' => 'CONDICION_SIN_IVA', 'name' => 'Hallazgo',
            'type' => ToothEventType::CONDICION, 'default_state' => ToothEventState::EXISTENTE,
        ]);

        $this->assertEquals(0.0, (float) $condicion->fresh()->iva_rate);
        $this->assertNull($condicion->fresh()->unit_price);
    }

    public function test_procedimiento_conserva_precio_e_iva(): void
    {
        // El sello es SOLO para condiciones: un procedimiento es un servicio facturable y conserva
        // su precio y su tasa (la clasificación exento/gravado la decide cada clínica).
        $procedimiento = DentalCatalogItem::create([
            'code' => 'PROC_FACTURABLE', 'name' => 'Servicio',
            'type' => ToothEventType::PROCEDIMIENTO, 'default_state' => ToothEventState::PLANIFICADO,
            'unit_price' => 800.00, 'iva_rate' => 0.1600,
        ]);

        $this->assertEquals(800.00, (float) $procedimiento->fresh()->unit_price);
        $this->assertEquals(0.16, (float) $procedimiento->fresh()->iva_rate);
    }

    public function test_catalogo_rechaza_procedimiento_con_precio_negativo(): void
    {
        // Presupuesto honesto: una tarifa de catálogo no puede ser negativa. Un precio < 0 fabricaría
        // un subtotal negativo en el plan de tratamiento (un «descuento» disfrazado de servicio) que
        // el cálculo server-side tomaría en silencio. El guard lo rechaza al escribir el catálogo.
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'PROC_PRECIO_NEG', 'name' => 'Servicio con precio negativo',
            'type' => ToothEventType::PROCEDIMIENTO, 'default_state' => ToothEventState::PLANIFICADO,
            'unit_price' => -100.00,
        ]);
    }

    public function test_catalogo_rechaza_tasa_de_iva_negativa(): void
    {
        // Una tasa de IVA negativa restaría impuesto — un absurdo fiscal. Se rechaza en vez de dejar
        // que el plan multiplique el monto por una tasa < 0.
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'PROC_IVA_NEG', 'name' => 'Servicio con IVA negativo',
            'type' => ToothEventType::PROCEDIMIENTO, 'default_state' => ToothEventState::PLANIFICADO,
            'unit_price' => 800.00, 'iva_rate' => -0.1600,
        ]);
    }

    public function test_catalogo_rechaza_tasa_de_iva_mayor_a_100_por_ciento(): void
    {
        // Error de captura clásico: teclear 16 (o 1.6) en la columna decimal(5,4) en vez de la fracción
        // 0.16. Sin cota, el plan cobraría 1600% de impuesto. Ningún régimen de IVA supera el 100%: se
        // rechaza toda tasa > 1 al escribir el catálogo.
        $this->expectException(\LogicException::class);
        DentalCatalogItem::create([
            'code' => 'PROC_IVA_ALTO', 'name' => 'Servicio con IVA imposible',
            'type' => ToothEventType::PROCEDIMIENTO, 'default_state' => ToothEventState::PLANIFICADO,
            'unit_price' => 800.00, 'iva_rate' => 16.0,
        ]);
    }

    public function test_catalogo_admite_precio_cero_y_frontera_de_tasa(): void
    {
        // Cotas INCLUSIVAS: un procedimiento de cortesía (precio 0) y la frontera de tasa (0% exento,
        // 100%) son válidos — el guard solo rechaza lo imposible (< 0 o > 100%), no el borde legítimo.
        $cortesia = DentalCatalogItem::create([
            'code' => 'PROC_CORTESIA', 'name' => 'Procedimiento sin costo',
            'type' => ToothEventType::PROCEDIMIENTO, 'default_state' => ToothEventState::PLANIFICADO,
            'unit_price' => 0.00, 'iva_rate' => 0.0000,
        ]);
        $frontera = DentalCatalogItem::create([
            'code' => 'PROC_FRONTERA', 'name' => 'Procedimiento con tasa frontera',
            'type' => ToothEventType::PROCEDIMIENTO, 'default_state' => ToothEventState::PLANIFICADO,
            'unit_price' => 800.00, 'iva_rate' => 1.0000,
        ]);

        $this->assertTrue($cortesia->exists);
        $this->assertEquals(0.0, (float) $cortesia->fresh()->unit_price);
        $this->assertTrue($frontera->exists);
        $this->assertEquals(1.0, (float) $frontera->fresh()->iva_rate);
    }

    public function test_evento_con_catalog_code_inexistente_es_rechazado_por_la_fk(): void
    {
        $this->seed(DentalCatalogSeeder::class);
        $p = $this->patient();

        $this->expectException(QueryException::class);

        ToothEvent::create([
            'patient_id' => $p->id,
            'tooth_fdi' => 11,
            'type' => ToothEventType::PROCEDIMIENTO,
            'catalog_code' => 'CODIGO_QUE_NO_EXISTE',
            'state' => ToothEventState::PLANIFICADO,
            'performed_at' => now(),
        ]);
    }

    public function test_no_se_puede_borrar_un_item_referenciado_por_un_evento(): void
    {
        $this->seed(DentalCatalogSeeder::class);
        $p = $this->patient();

        ToothEvent::create([
            'patient_id' => $p->id,
            'tooth_fdi' => 11,
            'type' => ToothEventType::PROCEDIMIENTO,
            'catalog_code' => 'RESINA',
            'state' => ToothEventState::PLANIFICADO,
            'performed_at' => now(),
        ]);

        // restrictOnDelete: el borrado del ítem con historial debe fallar (no cascade).
        $this->expectException(QueryException::class);
        DentalCatalogItem::where('code', 'RESINA')->first()->delete();
    }

    public function test_item_referenciado_se_desactiva_en_vez_de_borrarse(): void
    {
        $this->seed(DentalCatalogSeeder::class);
        $item = DentalCatalogItem::where('code', 'AMALGAMA')->first();

        $item->update(['is_active' => false]);

        $this->assertFalse($item->fresh()->is_active);
        $this->assertFalse(DentalCatalogItem::active()->where('code', 'AMALGAMA')->exists());
    }
}
