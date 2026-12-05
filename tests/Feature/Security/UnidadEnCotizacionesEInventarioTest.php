<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Bed;
use App\Models\Branch;
use App\Models\CrashCart;
use App\Models\CrashCartCheck;
use App\Models\PurchaseOrder;
use App\Models\Quote;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COTIZACIONES, CAMAS, CARROS ROJOS Y ÓRDENES DE COMPRA, POR UNIDAD.
 *
 * Cada uno de estos registros tiene `branch_id`, y las listas de camas, carros rojos y órdenes de compra ya
 * se limitaban a la unidad del usuario (InventoryController::index, `User::scopedBranch`). Pero las acciones
 * por id no lo revisaban: con el id de otra unidad se cambiaba el estatus de una cotización, se borraba o se
 * imprimía (con el nombre del cliente), se cambiaba el estado de una cama, se registraba la revisión de un
 * carro rojo o se recibía una orden de compra (sumando existencias a otra unidad). Ahora quien no ve todas
 * las unidades solo alcanza las de la suya y una ajena responde 403, como la agenda y los procedimientos;
 * la lista de cotizaciones también se limita. Datos ficticios.
 */
class UnidadEnCotizacionesEInventarioTest extends TestCase
{
    use RefreshDatabase;

    private Branch $propia;

    private Branch $ajena;

    protected function setUp(): void
    {
        parent::setUp();
        $this->propia = Branch::create(['name' => 'Sucursal Centro']);
        $this->ajena = Branch::create(['name' => 'Sucursal Norte']);
    }

    /** Administrativo: factura, gestiona inventario, edita y elimina, pero no ve todas las unidades. */
    private function administrativo(?Branch $branch = null): User
    {
        return User::factory()->create(['role' => UserRole::ADMINISTRATIVO, 'active' => true, 'branch_id' => ($branch ?? $this->propia)->id]);
    }

    private function cotizacion(Branch $branch, string $cliente): Quote
    {
        return Quote::create([
            'branch_id' => $branch->id, 'client_name' => $cliente, 'status' => 'borrador',
            'subtotal' => 100, 'tax' => 16, 'total' => 116,
        ]);
    }

    public function test_cotizacion_de_otra_unidad_no_se_cambia_borra_ni_imprime(): void
    {
        $ajena = $this->cotizacion($this->ajena, 'Cliente Ajeno Ficticio');
        $user = $this->administrativo();

        $this->actingAs($user)->post("/cotizaciones/{$ajena->id}/status", ['status' => 'aceptada'])->assertForbidden();
        $this->actingAs($user)->delete("/cotizaciones/{$ajena->id}")->assertForbidden();
        $this->actingAs($user)->get("/cotizaciones/{$ajena->id}/print")->assertForbidden();

        $this->assertSame('borrador', $ajena->fresh()->status);
    }

    public function test_la_lista_de_cotizaciones_solo_trae_las_de_su_unidad(): void
    {
        $this->cotizacion($this->propia, 'Cliente Propio Ficticio');
        $this->cotizacion($this->ajena, 'Cliente Ajeno Ficticio');

        $this->actingAs($this->administrativo())->get('/cotizaciones')
            ->assertOk()->assertSee('Cliente Propio Ficticio')->assertDontSee('Cliente Ajeno Ficticio');
    }

    public function test_cotizacion_de_su_unidad_si_y_el_administrador_las_ve_todas(): void
    {
        $propia = $this->cotizacion($this->propia, 'Cliente Propio Ficticio');
        $this->actingAs($this->administrativo())->post("/cotizaciones/{$propia->id}/status", ['status' => 'enviada'])->assertRedirect();
        $this->assertSame('enviada', $propia->fresh()->status);

        $ajena = $this->cotizacion($this->ajena, 'Cliente Ajeno Ficticio');
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->propia->id]);
        $this->actingAs($admin)->get("/cotizaciones/{$ajena->id}/print")->assertOk();
    }

    public function test_cama_y_carro_rojo_de_otra_unidad_no_se_tocan(): void
    {
        $cama = Bed::create(['branch_id' => $this->ajena->id, 'name' => 'Cama 1', 'area' => 'recuperacion', 'status' => 'limpieza', 'active' => true]);
        $carro = CrashCart::create(['branch_id' => $this->ajena->id, 'location' => 'Pasillo', 'status' => 'sellado', 'active' => true]);
        $user = $this->administrativo();

        $this->actingAs($user)->post("/ward/beds/{$cama->id}/status", ['status' => 'disponible'])->assertForbidden();
        $this->actingAs($user)->post("/ward/crash-carts/{$carro->id}/check", ['items' => []])->assertForbidden();

        $this->assertSame('limpieza', $cama->fresh()->status);
        $this->assertSame(0, CrashCartCheck::count());
    }

    public function test_cama_de_su_unidad_si(): void
    {
        $cama = Bed::create(['branch_id' => $this->propia->id, 'name' => 'Cama 1', 'area' => 'recuperacion', 'status' => 'limpieza', 'active' => true]);

        $this->actingAs($this->administrativo())->post("/ward/beds/{$cama->id}/status", ['status' => 'disponible'])->assertRedirect();
        $this->assertSame('disponible', $cama->fresh()->status);
    }

    public function test_orden_de_compra_de_otra_unidad_no_cambia_de_estado(): void
    {
        Setting::set('inventario_avanzado_enabled', true);
        $orden = PurchaseOrder::create(['folio' => 'OC-DEMO-1', 'branch_id' => $this->ajena->id, 'status' => 'borrador']);
        $propia = PurchaseOrder::create(['folio' => 'OC-DEMO-2', 'branch_id' => $this->propia->id, 'status' => 'borrador']);
        $user = $this->administrativo();

        $this->actingAs($user)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'cancelada'])->assertForbidden();
        $this->assertSame('borrador', $orden->fresh()->status);

        $this->actingAs($user)->post("/inventory/purchase-orders/{$propia->id}/status", ['status' => 'enviada'])->assertRedirect();
        $this->assertSame('enviada', $propia->fresh()->status);
    }
}
