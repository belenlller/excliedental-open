<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Bed;
use App\Models\Branch;
use App\Models\CrashCart;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * ALTAS DE INVENTARIO Y CARGAS DE CEYE, POR UNIDAD.
 *
 * Las altas de camas, carros rojos, entradas de existencias, traspasos, almacenes y órdenes de compra tomaban el
 * `branch_id` que mandaba el navegador sin revisarlo: quien solo ve su unidad creaba registros en otra (o sacaba
 * existencias de otra con un traspaso). Ahora la unidad pedida tiene que estar a su alcance
 * (`User::reachesBranch()`); si no, 403. En un traspaso cuenta la unidad de origen: mandar a otra unidad es el fin
 * del traspaso.
 *
 * Las cargas de CEYE no tienen unidad propia: toman la de su almacén. Su lista ya no trae las de otra unidad, y
 * registrar una carga, cambiar su estado o ligarla a un procedimiento piden alcanzar la unidad del almacén.
 *
 * Una entrada con almacén tiene que usar uno de la unidad indicada. Y la pantalla de inventario ofrece en sus
 * selectores solo las unidades al alcance (así nadie cae en un 403 por omisión); el destino de un traspaso sí
 * puede ser cualquier unidad. Datos ficticios.
 */
class UnidadEnAltasYCeyeTest extends TestCase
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

    /** Administrativo: gestiona inventario y crea, pero no ve todas las unidades. */
    private function administrativo(): User
    {
        return User::factory()->create(['role' => UserRole::ADMINISTRATIVO, 'active' => true, 'branch_id' => $this->propia->id]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->propia->id]);
    }

    private function material(): Material
    {
        return Material::create([
            'name' => 'Guantes de prueba', 'provider' => 'Proveedor Ficticio', 'measure_unit' => 'pieza',
            'presentation' => 'caja', 'cost' => 10, 'min_quantity' => 0, 'active' => true,
        ]);
    }

    private function carga(Branch $branch): SterilizationLoad
    {
        $almacen = Warehouse::create(['branch_id' => $branch->id, 'name' => "CEYE {$branch->id}", 'type' => 'ceye']);

        return SterilizationLoad::create(['warehouse_id' => $almacen->id, 'load_date' => now(), 'status' => 'pendiente']);
    }

    private function procedimiento(Branch $branch): Study
    {
        $patient = Patient::create([
            'first_name' => 'Demo', 'paternal_last_name' => 'Ficticio', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'CENTRO', 'state' => 'ESTADO', 'phone_primary' => '5550000000',
        ]);

        return Study::create([
            'patient_id' => $patient->id, 'branch_id' => $branch->id,
            'payer_id' => Payer::create(['name' => 'Particular Demo'])->id, 'study_date' => now(),
        ]);
    }

    // ── Altas con branch_id del navegador ──

    public function test_cama_y_carro_rojo_no_se_dan_de_alta_en_otra_unidad(): void
    {
        $user = $this->administrativo();

        $this->actingAs($user)->post('/ward/beds', ['branch_id' => $this->ajena->id, 'name' => 'Cama 9', 'area' => 'recuperacion'])
            ->assertForbidden();
        $this->actingAs($user)->post('/ward/crash-carts', ['branch_id' => $this->ajena->id, 'location' => 'Pasillo'])
            ->assertForbidden();

        $this->assertSame(0, Bed::count());
        $this->assertSame(0, CrashCart::count());
    }

    public function test_cama_y_carro_rojo_si_en_su_unidad(): void
    {
        $user = $this->administrativo();

        $this->actingAs($user)->post('/ward/beds', ['branch_id' => $this->propia->id, 'name' => 'Cama 9', 'area' => 'recuperacion'])
            ->assertRedirect();
        $this->actingAs($user)->post('/ward/crash-carts', ['branch_id' => $this->propia->id, 'location' => 'Pasillo'])
            ->assertRedirect();

        $this->assertSame(1, Bed::where('branch_id', $this->propia->id)->count());
        $this->assertSame(1, CrashCart::where('branch_id', $this->propia->id)->count());
    }

    public function test_entrada_de_existencias_en_otra_unidad_no(): void
    {
        $material = $this->material();
        $datos = ['material_id' => $material->id, 'quantity' => 5, 'entry_date' => now()->toDateString()];
        $user = $this->administrativo();

        $this->actingAs($user)->post('/inventory/stock', [...$datos, 'branch_id' => $this->ajena->id])->assertForbidden();
        $this->assertSame(0, MaterialEntry::count());
        $this->assertSame(0, MaterialStock::count());

        $this->actingAs($user)->post('/inventory/stock', [...$datos, 'branch_id' => $this->propia->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(5.0, (float) MaterialStock::where('branch_id', $this->propia->id)->value('quantity'));
    }

    public function test_entrada_con_almacen_de_otra_unidad_es_error_de_validacion(): void
    {
        $material = $this->material();
        $almacenAjeno = Warehouse::create(['branch_id' => $this->ajena->id, 'name' => 'Bodega Norte', 'type' => 'general']);
        $almacenPropio = Warehouse::create(['branch_id' => $this->propia->id, 'name' => 'Bodega Centro', 'type' => 'general']);
        $datos = [
            'material_id' => $material->id, 'branch_id' => $this->propia->id, 'quantity' => 5,
            'lot_number' => 'L-001', 'entry_date' => now()->toDateString(),
        ];
        $user = $this->administrativo();

        // La unidad sí es la suya, pero el almacén es de otra: error de validación. Fuera de api/* la aplicación no
        // responde JSON (bootstrap/app.php), así que es redirección con el error en sesión, como el resto del formulario.
        $this->actingAs($user)->post('/inventory/stock', [...$datos, 'warehouse_id' => $almacenAjeno->id])
            ->assertRedirect()->assertSessionHasErrors('warehouse_id');
        $this->assertSame(0, MaterialEntry::count());
        $this->assertSame(0, MaterialLot::count());

        $this->actingAs($user)->post('/inventory/stock', [...$datos, 'warehouse_id' => $almacenPropio->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($almacenPropio->id, MaterialLot::sole()->warehouse_id);
    }

    public function test_la_pantalla_solo_ofrece_las_unidades_que_alcanza_y_el_traspaso_va_a_cualquiera(): void
    {
        $this->actingAs($this->administrativo())->get('/inventory')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('branches', 1)->where('branches.0.id', $this->propia->id)
                ->has('transferBranches', 2)->where('transferBranches.1.id', $this->ajena->id));

        $this->actingAs($this->admin())->get('/inventory')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('branches', 2)->has('transferBranches', 2));
    }

    public function test_traspaso_solo_sale_de_su_unidad(): void
    {
        $material = $this->material();
        foreach ([$this->propia, $this->ajena] as $branch) {
            MaterialStock::create(['material_id' => $material->id, 'branch_id' => $branch->id, 'quantity' => 10]);
        }
        $user = $this->administrativo();

        // Sacar de otra unidad hacia la suya: 403 y nada se mueve.
        $this->actingAs($user)->post('/inventory/transfer', [
            'material_id' => $material->id, 'from_branch_id' => $this->ajena->id, 'to_branch_id' => $this->propia->id, 'quantity' => 4,
        ])->assertForbidden();
        $this->assertSame(10.0, (float) MaterialStock::where('branch_id', $this->ajena->id)->value('quantity'));
        $this->assertSame(0, MaterialEntry::count());

        // Mandar de la suya a otra unidad: es el fin del traspaso.
        $this->actingAs($user)->post('/inventory/transfer', [
            'material_id' => $material->id, 'from_branch_id' => $this->propia->id, 'to_branch_id' => $this->ajena->id, 'quantity' => 4,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(6.0, (float) MaterialStock::where('branch_id', $this->propia->id)->value('quantity'));
        $this->assertSame(14.0, (float) MaterialStock::where('branch_id', $this->ajena->id)->value('quantity'));
    }

    public function test_almacen_y_orden_de_compra_no_se_crean_en_otra_unidad(): void
    {
        Setting::set('inventario_avanzado_enabled', true);
        $material = $this->material();
        $user = $this->administrativo();

        $this->actingAs($user)->post('/inventory/warehouses', ['branch_id' => $this->ajena->id, 'name' => 'Bodega', 'type' => 'general'])
            ->assertForbidden();
        $this->actingAs($user)->post('/inventory/purchase-orders', [
            'branch_id' => $this->ajena->id, 'items' => [['material_id' => $material->id, 'quantity' => 3, 'unit_cost' => 1]],
        ])->assertForbidden();

        $this->assertSame(0, Warehouse::count());
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_almacen_y_orden_de_compra_si_en_su_unidad_y_el_administrador_en_cualquiera(): void
    {
        Setting::set('inventario_avanzado_enabled', true);
        $material = $this->material();

        $this->actingAs($this->administrativo())->post('/inventory/warehouses', ['branch_id' => $this->propia->id, 'name' => 'Bodega', 'type' => 'general'])
            ->assertRedirect();
        $this->actingAs($this->admin())->post('/inventory/purchase-orders', [
            'branch_id' => $this->ajena->id, 'items' => [['material_id' => $material->id, 'quantity' => 3, 'unit_cost' => 1]],
        ])->assertRedirect();

        $this->assertSame(1, Warehouse::where('branch_id', $this->propia->id)->count());
        $this->assertSame(1, PurchaseOrder::where('branch_id', $this->ajena->id)->count());
    }

    // ── CEYE: la unidad es la del almacén ──

    public function test_la_lista_de_cargas_solo_trae_las_de_su_unidad(): void
    {
        $propia = $this->carga($this->propia);
        $this->carga($this->ajena);

        $this->actingAs($this->administrativo())->get('/inventory')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('ceyeLoads', 1)->where('ceyeLoads.0.id', $propia->id));

        $this->actingAs($this->admin())->get('/inventory')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('ceyeLoads', 2));
    }

    public function test_carga_de_otra_unidad_no_se_registra_cambia_ni_liga(): void
    {
        $ajena = $this->carga($this->ajena);
        $estudioPropio = $this->procedimiento($this->propia);
        $user = $this->administrativo();

        $this->actingAs($user)->post('/ceye/loads', ['warehouse_id' => $ajena->warehouse_id, 'load_date' => now()->toDateString()])
            ->assertForbidden();
        $this->actingAs($user)->post("/ceye/loads/{$ajena->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])
            ->assertForbidden();
        // El procedimiento es de su unidad (StudyPolicy lo deja pasar): el 403 viene de la carga ajena.
        $this->actingAs($user)->post("/ceye/loads/{$ajena->id}/link-study", ['study_id' => $estudioPropio->id])
            ->assertForbidden();

        $this->assertSame(1, SterilizationLoad::count());
        $this->assertSame('pendiente', $ajena->fresh()->status);
        $this->assertSame(0, $ajena->studies()->count());
        $this->assertFalse(AuditLog::whereIn('action', ['CEYE_LOAD_STATUS', 'CEYE_LOAD_LINK'])->exists());
    }

    public function test_carga_de_su_unidad_si_y_el_procedimiento_ajeno_sigue_cerrado(): void
    {
        $propia = $this->carga($this->propia);
        $user = $this->administrativo();

        $this->actingAs($user)->post('/ceye/loads', ['warehouse_id' => $propia->warehouse_id, 'load_date' => now()->toDateString()])
            ->assertRedirect();
        $this->actingAs($user)->post("/ceye/loads/{$propia->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])
            ->assertRedirect();
        $this->assertSame(2, SterilizationLoad::count());
        $this->assertSame('conforme', $propia->fresh()->status);

        // Carga propia, procedimiento de otra unidad: lo sigue cerrando StudyPolicy.
        $this->actingAs($user)->post("/ceye/loads/{$propia->id}/link-study", ['study_id' => $this->procedimiento($this->ajena)->id])
            ->assertForbidden();
        $this->assertSame(0, $propia->studies()->count());
    }
}
