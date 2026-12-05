<?php

namespace Tests\Feature\Dental;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\ToothSurface;
use App\Enums\TreatmentPhase;
use App\Enums\UserRole;
use App\Models\DentalCatalogItem;
use App\Models\Patient;
use App\Models\ToothEvent;
use App\Models\User;
use Database\Seeders\DentalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Plan de tratamiento del odontograma: los procedimientos PLANIFICADOS
 * derivados del log + el presupuesto recalculado SIEMPRE server-side (IVA 16% sobre montos del
 * catálogo, nunca del cliente). Autorización a nivel de OBJETO (anti-IDOR de PHI).
 */
class OdontogramTreatmentPlanTest extends TestCase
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

    private function event(Patient $p, int $fdi, string $code, ToothEventState $state, $performedAt, ?TreatmentPhase $phase = null, ?ToothSurface $surface = null): ToothEvent
    {
        return ToothEvent::create([
            'patient_id' => $p->id,
            'tooth_fdi' => $fdi,
            'surface' => $surface,
            'type' => ToothEventType::PROCEDIMIENTO,
            'catalog_code' => $code,
            'state' => $state,
            'phase' => $phase,
            'performed_at' => $performedAt,
        ]);
    }

    public function test_plan_solo_incluye_planificados_vigentes_y_presupuesta_server_side(): void
    {
        $p = $this->patient();

        // RESINA (800) planificada en 11, CORONA (5000) planificada en 12 → ambas en el plan.
        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(2));
        $this->event($p, 12, 'CORONA', ToothEventState::PLANIFICADO, now()->subDay());

        // Un planificado que LUEGO se completó en la misma pieza sale del plan (derivación del log).
        $this->event($p, 21, 'PROFILAXIS', ToothEventState::PLANIFICADO, now()->subDays(3));
        $this->event($p, 21, 'PROFILAXIS', ToothEventState::COMPLETADO, now());

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        // Solo las 2 planificadas vigentes; la pieza 21 (completada) NO aparece.
        $this->assertCount(2, $data['lines']);
        $codes = array_column($data['lines'], 'catalog_code');
        sort($codes);
        $this->assertSame(['CORONA', 'RESINA'], $codes);

        // Presupuesto recalculado server-side: subtotal 5800, IVA (por partida, 16%) = 928, total 6728.
        $this->assertEqualsWithDelta(5800, $data['budget']['subtotal'], 0.001);
        $this->assertEqualsWithDelta(928, $data['budget']['iva'], 0.001);
        $this->assertEqualsWithDelta(6728, $data['budget']['total'], 0.001);

        // El IVA viaja POR PARTIDA con la tasa del catálogo (no una tasa global en el budget).
        $lines = collect($data['lines'])->keyBy('catalog_code');
        $this->assertEqualsWithDelta(0.16, $lines['RESINA']['iva_rate'], 0.0001);
        $this->assertEqualsWithDelta(128, $lines['RESINA']['iva'], 0.001);   // 800 * 16%
        $this->assertEqualsWithDelta(800, $lines['CORONA']['iva'], 0.001);   // 5000 * 16%
    }

    public function test_iva_se_recalcula_por_partida_segun_la_tasa_del_catalogo(): void
    {
        $p = $this->patient();

        // El IVA es POR SERVICIO. Marco EXTRACCION como acto terapéutico EXENTO (0%) y dejo
        // RESINA gravada (16%). La tasa vive en el CATÁLOGO, no en el request (esto es un GET).
        DentalCatalogItem::where('code', 'EXTRACCION')->update(['iva_rate' => 0]);
        DentalCatalogItem::where('code', 'RESINA')->update(['iva_rate' => 0.16]);

        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDay());   // 800 @16%
        $this->event($p, 12, 'EXTRACCION', ToothEventState::PLANIFICADO, now());         // 900 @0%

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        $lines = collect($data['lines'])->keyBy('catalog_code');

        // Partida GRAVADA: 800 * 16% = 128.
        $this->assertEqualsWithDelta(0.16, $lines['RESINA']['iva_rate'], 0.0001);
        $this->assertEqualsWithDelta(128, $lines['RESINA']['iva'], 0.001);

        // Partida EXENTA: 900 * 0% = 0 IVA — no se fabrica impuesto sobre el acto terapéutico.
        $this->assertEqualsWithDelta(0.0, $lines['EXTRACCION']['iva_rate'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $lines['EXTRACCION']['iva'], 0.001);

        // Presupuesto global: subtotal 1700, IVA SOLO de la gravada = 128, total 1828.
        $this->assertEqualsWithDelta(1700, $data['budget']['subtotal'], 0.001);
        $this->assertEqualsWithDelta(128, $data['budget']['iva'], 0.001);
        $this->assertEqualsWithDelta(1828, $data['budget']['total'], 0.001);
    }

    public function test_procedimiento_sin_precio_cargado_no_rompe_el_presupuesto(): void
    {
        $p = $this->patient();

        // Se le quita el precio a la CORONA (ítem sin tarifa cargada): no presupuestable.
        DentalCatalogItem::where('code', 'CORONA')->update(['unit_price' => null]);

        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDay());
        $this->event($p, 12, 'CORONA', ToothEventState::PLANIFICADO, now());

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        $lines = collect($data['lines'])->keyBy('catalog_code');
        $this->assertFalse($lines['CORONA']['is_quotable']);
        $this->assertEqualsWithDelta(0, $lines['CORONA']['unit_price'], 0.001);
        $this->assertTrue($lines['RESINA']['is_quotable']);

        // Solo la RESINA (800) suma al presupuesto; el ítem sin precio no rompe el cálculo.
        $this->assertEqualsWithDelta(800, $data['budget']['subtotal'], 0.001);
        $this->assertEqualsWithDelta(128, $data['budget']['iva'], 0.001);
        $this->assertEqualsWithDelta(928, $data['budget']['total'], 0.001);
    }

    public function test_presupuesto_se_desglosa_por_fase_ordenado_por_prioridad(): void
    {
        $p = $this->patient();

        // ESTÉTICA (RESINA 800) se captura primero pero el plan la ordena AL FINAL (fase 3).
        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(3), TreatmentPhase::ESTETICA);
        // URGENCIA (CORONA 5000) va primero aunque se capturó después (fase 1).
        $this->event($p, 12, 'CORONA', ToothEventState::PLANIFICADO, now()->subDays(2), TreatmentPhase::URGENCIA);
        // Sin fase (aún sin priorizar): bloque final.
        $this->event($p, 13, 'PROFILAXIS', ToothEventState::PLANIFICADO, now()->subDay());

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        $byPhase = $data['by_phase'];

        // Orden: urgencia (1) → estética (3) → sin fase (null al final).
        $this->assertSame(['urgencia', 'estetica', null], array_column($byPhase, 'phase'));

        // Subtotal/IVA por fase recalculados server-side desde el catálogo.
        $urgencia = $byPhase[0];
        $this->assertSame('Urgencia', $urgencia['phase_label']);
        $this->assertSame(1, $urgencia['order']);
        $this->assertSame(1, $urgencia['count']);
        $this->assertEqualsWithDelta(5000, $urgencia['subtotal'], 0.001);
        $this->assertEqualsWithDelta(800, $urgencia['iva'], 0.001);
        $this->assertEqualsWithDelta(5800, $urgencia['total'], 0.001);

        // El bloque sin fase conserva phase/label/order nulos pero sí presupuesta.
        $sinFase = $byPhase[2];
        $this->assertNull($sinFase['phase']);
        $this->assertNull($sinFase['order']);
        $this->assertEqualsWithDelta(700, $sinFase['subtotal'], 0.001); // PROFILAXIS

        // La suma de los subtotales por fase = subtotal global (misma matemática server-side).
        $this->assertEqualsWithDelta(
            $data['budget']['subtotal'],
            array_sum(array_column($byPhase, 'subtotal')),
            0.001
        );

        // La fase viaja en cada partida.
        $lines = collect($data['lines'])->keyBy('catalog_code');
        $this->assertSame('urgencia', $lines['CORONA']['phase']);
        $this->assertNull($lines['PROFILAXIS']['phase']);
    }

    public function test_presupuesto_declara_las_partidas_sin_tarifa_para_no_ocultarlas(): void
    {
        $p = $this->patient();

        // CORONA sin tarifa cargada: un procedimiento que la clínica white-label aún no cotizó.
        DentalCatalogItem::where('code', 'CORONA')->update(['unit_price' => null]);

        // Dos partidas de URGENCIA (RESINA con precio, CORONA sin tarifa) + una PROFILAXIS sin fase.
        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(2), TreatmentPhase::URGENCIA);
        $this->event($p, 12, 'CORONA', ToothEventState::PLANIFICADO, now()->subDay(), TreatmentPhase::URGENCIA);
        $this->event($p, 13, 'PROFILAXIS', ToothEventState::PLANIFICADO, now());

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        // El presupuesto GLOBAL declara la partida sin tarifa: el total no la esconde.
        $this->assertSame(1, $data['budget']['non_quotable_count']);
        // El total sigue sumando SOLO lo cotizable (RESINA 800 + PROFILAXIS 700 = 1500); CORONA no suma.
        $this->assertEqualsWithDelta(1500, $data['budget']['subtotal'], 0.001);

        // La fase de URGENCIA declara 1 de sus 2 partidas sin tarifa; su subtotal es solo la RESINA.
        $urgencia = collect($data['by_phase'])->firstWhere('phase', 'urgencia');
        $this->assertSame(2, $urgencia['count']);
        $this->assertSame(1, $urgencia['non_quotable_count']);
        $this->assertEqualsWithDelta(800, $urgencia['subtotal'], 0.001);

        // La fase sin priorizar (PROFILAXIS) tiene todas sus partidas cotizables.
        $sinFase = collect($data['by_phase'])->firstWhere('phase', null);
        $this->assertSame(0, $sinFase['non_quotable_count']);
    }

    public function test_presupuesto_declara_las_partidas_descontinuadas_del_catalogo(): void
    {
        $p = $this->patient();

        // Se planifican 3 partidas mientras el catálogo las ofrece; DESPUÉS la clínica white-label
        // desactiva la CORONA (`is_active=false`) — reorganizó su catálogo y retiró ese servicio,
        // pero la pieza ya estaba planificada. `store()` exige `is_active` SOLO al chartear; una
        // desactivación posterior no borra el evento (FK `restrictOnDelete` lo protege).
        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(2), TreatmentPhase::URGENCIA);
        $this->event($p, 12, 'CORONA', ToothEventState::PLANIFICADO, now()->subDay(), TreatmentPhase::URGENCIA);
        $this->event($p, 13, 'PROFILAXIS', ToothEventState::PLANIFICADO, now());
        DentalCatalogItem::where('code', 'CORONA')->update(['is_active' => false]);

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        // La vigencia viaja POR PARTIDA: la CORONA ya no se ofrece; RESINA y PROFILAXIS sí.
        $lines = collect($data['lines'])->keyBy('catalog_code');
        $this->assertFalse($lines['CORONA']['is_offered']);
        $this->assertTrue($lines['RESINA']['is_offered']);
        $this->assertTrue($lines['PROFILAXIS']['is_offered']);

        // El presupuesto GLOBAL declara la partida descontinuada: el total no la esconde.
        $this->assertSame(1, $data['budget']['discontinued_count']);
        // Pero su tarifa SÍ sigue sumando (no se descuenta dinero ya cotizado en silencio):
        // RESINA 800 + CORONA 5000 + PROFILAXIS 700 = 6500.
        $this->assertEqualsWithDelta(6500, $data['budget']['subtotal'], 0.001);

        // La fase de URGENCIA declara 1 de sus 2 partidas descontinuada; su subtotal las suma ambas.
        $urgencia = collect($data['by_phase'])->firstWhere('phase', 'urgencia');
        $this->assertSame(2, $urgencia['count']);
        $this->assertSame(1, $urgencia['discontinued_count']);
        $this->assertEqualsWithDelta(5800, $urgencia['subtotal'], 0.001);

        // La fase sin priorizar (PROFILAXIS) no tiene partidas descontinuadas.
        $sinFase = collect($data['by_phase'])->firstWhere('phase', null);
        $this->assertSame(0, $sinFase['discontinued_count']);
    }

    public function test_presupuesto_se_desglosa_por_pieza_y_el_supernumerario_no_suma_a_la_nominal(): void
    {
        $p = $this->patient();

        // Pieza 21: RESINA mesial (800) + CORONA distal (5000) — superficies distintas, ambas
        // vigentes. Pieza 11: RESINA (800).
        $this->event($p, 21, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(3), null, ToothSurface::MESIAL);
        $this->event($p, 21, 'CORONA', ToothEventState::PLANIFICADO, now()->subDays(2), null, ToothSurface::DISTAL);
        $this->event($p, 11, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(2));

        // Supernumerario que COMPARTE el número 21 (ligado a la vecina 22): es otra pieza. Si el
        // desglose agrupara por `tooth_fdi`, su PROFILAXIS (700) inflaría el total del 21 nominal.
        ToothEvent::create([
            'patient_id' => $p->id,
            'tooth_fdi' => 21,
            'is_supernumerary' => true,
            'neighbor_tooth_fdi' => 22,
            'type' => ToothEventType::PROCEDIMIENTO,
            'catalog_code' => 'PROFILAXIS',
            'state' => ToothEventState::PLANIFICADO,
            'performed_at' => now()->subDay(),
        ]);

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        $byTooth = $data['by_tooth'];

        // Orden FDI: 11, 21 nominal y el supernumerario justo después de su número.
        $this->assertSame([11, 21, 21], array_column($byTooth, 'tooth_fdi'));
        $this->assertSame([false, false, true], array_column($byTooth, 'is_supernumerary'));

        // 21 nominal: 2 partidas, 5800 + 16% = 6728 — sin la PROFILAXIS del supernumerario.
        $this->assertSame(2, $byTooth[1]['count']);
        $this->assertEqualsWithDelta(5800, $byTooth[1]['subtotal'], 0.001);
        $this->assertEqualsWithDelta(928, $byTooth[1]['iva'], 0.001);
        $this->assertEqualsWithDelta(6728, $byTooth[1]['total'], 0.001);

        // El supernumerario es su propio renglón, identificado por su vecina.
        $this->assertSame(22, $byTooth[2]['neighbor_tooth_fdi']);
        $this->assertSame(1, $byTooth[2]['count']);
        $this->assertEqualsWithDelta(700, $byTooth[2]['subtotal'], 0.001);

        // Invariante: la suma por pieza cuadra con el presupuesto global (nada se pierde ni duplica).
        $this->assertSame(4, array_sum(array_column($byTooth, 'count')));
        $this->assertEqualsWithDelta($data['budget']['subtotal'], array_sum(array_column($byTooth, 'subtotal')), 0.001);
        $this->assertEqualsWithDelta($data['budget']['iva'], array_sum(array_column($byTooth, 'iva')), 0.001);
        $this->assertEqualsWithDelta($data['budget']['total'], array_sum(array_column($byTooth, 'total')), 0.001);
    }

    public function test_desglose_por_pieza_declara_partidas_sin_tarifa_y_descontinuadas(): void
    {
        $p = $this->patient();

        $this->event($p, 16, 'RESINA', ToothEventState::PLANIFICADO, now()->subDays(2), null, ToothSurface::MESIAL);
        $this->event($p, 16, 'CORONA', ToothEventState::PLANIFICADO, now()->subDay(), null, ToothSurface::DISTAL);

        // La clínica descontinúa la CORONA y deja la RESINA sin tarifa cargada.
        DentalCatalogItem::where('code', 'CORONA')->update(['is_active' => false]);
        DentalCatalogItem::where('code', 'RESINA')->update(['unit_price' => null]);

        $data = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertOk()
            ->json();

        $this->assertCount(1, $data['by_tooth']);
        $pieza = $data['by_tooth'][0];
        $this->assertSame(16, $pieza['tooth_fdi']);
        $this->assertSame(2, $pieza['count']);
        $this->assertSame(1, $pieza['non_quotable_count']);
        $this->assertSame(1, $pieza['discontinued_count']);
        // La RESINA sin tarifa no suma; la CORONA descontinuada sí (5000).
        $this->assertEqualsWithDelta(5000, $pieza['subtotal'], 0.001);
    }

    public function test_idor_plan_bloqueado_para_rol_sin_acceso_al_expediente(): void
    {
        $p = $this->patient();

        // DEPENDENCIA está autenticado pero la PatientPolicy lo deja fuera del expediente:
        // el plan de tratamiento es PHI y no es alcanzable solo por ID.
        $this->actingAs($this->user(UserRole::DEPENDENCIA))
            ->getJson("/patients/{$p->id}/odontogram/treatment-plan")
            ->assertForbidden();
    }
}
