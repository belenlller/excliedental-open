<?php

namespace Tests\Feature\Dental;

use App\Enums\ToothEventType;
use App\Enums\UserRole;
use App\Models\DentalCatalogItem;
use App\Models\User;
use Database\Seeders\DentalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API de listado del catálogo dental: la PALETA de ítems chartables que la UI
 * del odontograma necesita para poblar sus condiciones/procedimientos. Reference data white-label,
 * no PHI; gateada con la misma capacidad de escritura clínica que el alta de eventos.
 */
class DentalCatalogApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DentalCatalogSeeder::class);
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    public function test_devuelve_los_items_activos_del_catalogo_con_metadata_de_render(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog');

        $res->assertOk()
            // El seeder siembra 14 ítems genéricos, todos activos.
            ->assertJsonCount(14, 'items')
            ->assertJsonStructure([
                'items' => [[
                    'code', 'name', 'type', 'type_label', 'is_whole_tooth',
                    'default_state', 'default_state_label', 'default_state_role',
                    'unit_price', 'iva_rate',
                ]],
            ]);
    }

    public function test_expone_naturaleza_y_estado_derivados_del_catalogo_no_del_cliente(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog');

        $items = collect($res->json('items'))->keyBy('code');

        // Una condición nace EXISTENTE (rol 'base') y no se cotiza (precio null, IVA 0).
        $caries = $items->get('CARIES');
        $this->assertSame(ToothEventType::CONDICION->value, $caries['type']);
        $this->assertSame('existente', $caries['default_state']);
        $this->assertSame('base', $caries['default_state_role']);
        $this->assertNull($caries['unit_price']);
        // JSON serializa 0.0 como 0: se compara por valor, no por tipo estricto.
        $this->assertEquals(0.0, $caries['iva_rate']);

        // Un procedimiento de pieza completa (extracción) nace PLANIFICADO (rol 'todo') y sí cotiza.
        $extraccion = $items->get('EXTRACCION');
        $this->assertSame(ToothEventType::PROCEDIMIENTO->value, $extraccion['type']);
        $this->assertTrue($extraccion['is_whole_tooth']);
        $this->assertSame('planificado', $extraccion['default_state']);
        $this->assertSame('todo', $extraccion['default_state_role']);
        $this->assertEquals(900.0, $extraccion['unit_price']);
    }

    public function test_los_items_inactivos_no_aparecen_en_la_paleta(): void
    {
        // Baja lógica white-label: el ítem existe en BD pero no debe ofrecerse para chartear.
        DentalCatalogItem::where('code', 'AMALGAMA')->update(['is_active' => false]);

        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog');

        $codes = collect($res->json('items'))->pluck('code');
        $res->assertOk()->assertJsonCount(13, 'items');
        $this->assertFalse($codes->contains('AMALGAMA'));
    }

    public function test_rol_sin_escritura_clinica_no_ve_la_paleta(): void
    {
        // RECEPCIÓN ve pacientes pero NO tiene escritura clínica: no necesita la paleta de charteo.
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->getJson('/dental-catalog')
            ->assertForbidden();
    }

    public function test_invitado_no_autenticado_es_rechazado(): void
    {
        // Ruta bajo el grupo 'auth': sin sesión el middleware redirige (302) en vez de servir.
        $this->get('/dental-catalog')->assertRedirect();
    }
}
