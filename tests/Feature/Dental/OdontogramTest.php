<?php

namespace Tests\Feature\Dental;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\ToothSurface;
use App\Enums\TreatmentPhase;
use App\Models\Patient;
use App\Models\ToothEvent;
use Database\Seeders\DentalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Odontograma append-only: el estado vigente se DERIVA del último evento
 * por (pieza, superficie) — nunca se cachea ni se edita en sitio.
 */
class OdontogramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // El evento del odontograma referencia un catálogo real (FK restrictOnDelete): sembrar
        // los ítems base (CARIES/RESINA/EXTRACCION… usados aquí) antes de crear eventos.
        $this->seed(DentalCatalogSeeder::class);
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

    private function event(Patient $p, array $attrs): ToothEvent
    {
        return ToothEvent::create(array_merge([
            'patient_id' => $p->id,
            'tooth_fdi' => 11,
            'type' => ToothEventType::PROCEDIMIENTO,
            'catalog_code' => 'RESINA',
            'state' => ToothEventState::PLANIFICADO,
            'performed_at' => now(),
        ], $attrs));
    }

    public function test_estado_vigente_es_el_ultimo_evento_por_pieza_y_superficie(): void
    {
        $p = $this->patient();

        // Caries planificada en 16 oclusal…
        $this->event($p, [
            'tooth_fdi' => 16, 'surface' => ToothSurface::OCLUSAL,
            'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
            'state' => ToothEventState::EXISTENTE, 'performed_at' => now()->subDays(3),
        ]);
        // …luego resina completada en la MISMA pieza/superficie (evento posterior gana).
        $ultimo = $this->event($p, [
            'tooth_fdi' => 16, 'surface' => ToothSurface::OCLUSAL,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::COMPLETADO,
            'performed_at' => now()->subDay(),
        ]);

        $vigente = ToothEvent::currentForPatient($p->id);

        $this->assertCount(1, $vigente, 'misma pieza+superficie ⇒ una sola entrada vigente');
        $this->assertSame($ultimo->id, $vigente->get('16:O')->id);
        $this->assertSame(ToothEventState::COMPLETADO, $vigente->get('16:O')->state);
    }

    public function test_superficies_distintas_coexisten_en_el_vigente(): void
    {
        $p = $this->patient();

        $this->event($p, ['tooth_fdi' => 21, 'surface' => ToothSurface::MESIAL]);
        $this->event($p, ['tooth_fdi' => 21, 'surface' => ToothSurface::DISTAL]);
        // Evento sin superficie (toda la pieza) sobre otra pieza.
        $this->event($p, ['tooth_fdi' => 38, 'surface' => null, 'catalog_code' => 'EXTRACCION']);

        $vigente = ToothEvent::currentForPatient($p->id);

        $this->assertCount(3, $vigente);
        $this->assertTrue($vigente->has('21:M'));
        $this->assertTrue($vigente->has('21:D'));
        $this->assertTrue($vigente->has('38:*'), 'evento de toda la pieza usa clave con "*"');
    }

    public function test_supernumerario_no_pisa_la_pieza_nominal_del_mismo_numero(): void
    {
        $p = $this->patient();

        // Pieza NOMINAL 21: caries existente (hallazgo de toda la pieza).
        $nominal = $this->event($p, [
            'tooth_fdi' => 21, 'surface' => null,
            'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
            'state' => ToothEventState::EXISTENTE, 'performed_at' => now()->subDay(),
        ]);
        // SUPERNUMERARIO charteado con el MISMO número 21 (su tooth_fdi no sigue la notación FDI y el
        // alta no lo pasa por assertValidFdi), ligado a la vecina 22. Evento POSTERIOR: sin clave
        // propia pisaría el estado vigente de la pieza nominal 21 en la derivación.
        $supernumerario = $this->event($p, [
            'tooth_fdi' => 21, 'surface' => null,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 22,
            'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::PLANIFICADO,
            'performed_at' => now(),
        ]);

        $vigente = ToothEvent::currentForPatient($p->id);

        // Ambas piezas coexisten en el vigente: el supernumerario NO sobrescribe a la nominal.
        $this->assertCount(2, $vigente, 'nominal y supernumerario del mismo número son piezas distintas');
        $this->assertSame($nominal->id, $vigente->get('21:*')->id);
        $this->assertSame($supernumerario->id, $vigente->get('S21>22:*')->id);
    }

    public function test_pieza_completa_consumada_evicta_hallazgos_por_superficie_anteriores(): void
    {
        $p = $this->patient();

        // Caries oclusal EXISTENTE en 16 (hallazgo por superficie)…
        $this->event($p, [
            'tooth_fdi' => 16, 'surface' => ToothSurface::OCLUSAL,
            'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
            'state' => ToothEventState::EXISTENTE, 'performed_at' => now()->subDays(2),
        ]);
        // …y DESPUÉS la pieza se EXTRAE (pieza completa, COMPLETADO): el diente ya no existe.
        $extraccion = $this->event($p, [
            'tooth_fdi' => 16, 'surface' => null,
            'is_whole_tooth' => true, 'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::COMPLETADO,
            'performed_at' => now(),
        ]);

        $vigente = ToothEvent::currentForPatient($p->id);

        // El vigente muestra SOLO la extracción: una pieza extraída no puede seguir con una caries
        // oclusal "vigente" (hallazgo anatómicamente imposible). El log conserva ambos eventos.
        $this->assertCount(1, $vigente, 'la pieza completa consumada colapsa la superficie anterior');
        $this->assertTrue($vigente->has('16:*'));
        $this->assertFalse($vigente->has('16:O'), 'la caries anterior a la extracción no sigue vigente');
        $this->assertSame($extraccion->id, $vigente->get('16:*')->id);
        // El log append-only sigue intacto: los dos eventos existen en la BD.
        $this->assertSame(2, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_hallazgo_por_superficie_posterior_a_la_pieza_completa_coexiste(): void
    {
        $p = $this->patient();

        // Implante colocado (pieza completa, COMPLETADO)…
        $this->event($p, [
            'tooth_fdi' => 36, 'surface' => null,
            'is_whole_tooth' => true, 'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::COMPLETADO,
            'performed_at' => now()->subDays(2),
        ]);
        // …y DESPUÉS una caries oclusal charteada sobre la corona/pieza nueva (evento posterior).
        $this->event($p, [
            'tooth_fdi' => 36, 'surface' => ToothSurface::OCLUSAL,
            'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
            'state' => ToothEventState::EXISTENTE, 'performed_at' => now(),
        ]);

        $vigente = ToothEvent::currentForPatient($p->id);

        // El hallazgo POSTERIOR es sobre la pieza nueva, no sobre la removida: coexiste.
        $this->assertCount(2, $vigente, 'un hallazgo posterior a la pieza completa no se colapsa');
        $this->assertTrue($vigente->has('36:*'));
        $this->assertTrue($vigente->has('36:O'));
    }

    public function test_pieza_completa_planificada_no_colapsa_los_hallazgos_vigentes(): void
    {
        $p = $this->patient();

        // Caries oclusal EXISTENTE en 26…
        $this->event($p, [
            'tooth_fdi' => 26, 'surface' => ToothSurface::OCLUSAL,
            'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
            'state' => ToothEventState::EXISTENTE, 'performed_at' => now()->subDays(2),
        ]);
        // …y una extracción sólo PLANIFICADA (aún no consumada): el diente sigue ahí, con su caries.
        $this->event($p, [
            'tooth_fdi' => 26, 'surface' => null,
            'is_whole_tooth' => true, 'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::PLANIFICADO,
            'performed_at' => now(),
        ]);

        $vigente = ToothEvent::currentForPatient($p->id);

        // Una pieza completa PLANIFICADA no cambia el diente todavía: la caries sigue vigente.
        $this->assertCount(2, $vigente, 'la pieza completa planificada no colapsa nada');
        $this->assertTrue($vigente->has('26:*'), 'la extracción planificada sigue en el vigente');
        $this->assertTrue($vigente->has('26:O'), 'la caries sigue vigente hasta ejecutar la extracción');
    }

    public function test_el_log_es_append_only_los_eventos_previos_no_se_modifican(): void
    {
        $p = $this->patient();

        $previo = $this->event($p, [
            'tooth_fdi' => 11, 'surface' => ToothSurface::VESTIBULAR,
            'state' => ToothEventState::PLANIFICADO, 'performed_at' => now()->subDay(),
        ]);
        $this->event($p, [
            'tooth_fdi' => 11, 'surface' => ToothSurface::VESTIBULAR,
            'state' => ToothEventState::COMPLETADO,
        ]);

        // El evento histórico sigue intacto en la BD: corregir = agregar, nunca editar.
        $this->assertDatabaseHas('tooth_events', [
            'id' => $previo->id, 'state' => ToothEventState::PLANIFICADO->value,
        ]);
        $this->assertSame(2, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_el_orm_rechaza_editar_un_evento_ya_persistido(): void
    {
        $p = $this->patient();
        $evento = $this->event($p, ['tooth_fdi' => 14, 'state' => ToothEventState::PLANIFICADO]);

        // Mutar un evento del log es fabricar un hecho clínico: la guarda append-only lo impide.
        $this->expectException(\LogicException::class);
        try {
            $evento->update(['state' => ToothEventState::COMPLETADO]);
        } finally {
            // El evento sigue intacto en la BD pese al intento de edición.
            $this->assertDatabaseHas('tooth_events', [
                'id' => $evento->id, 'state' => ToothEventState::PLANIFICADO->value,
            ]);
        }
    }

    public function test_el_orm_rechaza_borrar_un_evento_del_log(): void
    {
        $p = $this->patient();
        $evento = $this->event($p, ['tooth_fdi' => 15]);

        // Borrar un evento borraría historia clínica: corregir = agregar otro evento, nunca borrar.
        $this->expectException(\LogicException::class);
        try {
            $evento->delete();
        } finally {
            $this->assertDatabaseHas('tooth_events', ['id' => $evento->id]);
        }
    }

    public function test_el_orm_rechaza_un_evento_con_estado_incoherente_con_su_tipo(): void
    {
        $p = $this->patient();

        // Una CONDICIÓN es un HALLAZGO presente: no se "planifica" (lo que se planifica es el
        // procedimiento que la trata). El ORM sella la coherencia estado↔tipo, no solo el
        // controlador: un `create()` directo con «caries planificada» fabricaría un hecho clínico
        // incoherente que falsea el rol de render y contamina el plan.
        try {
            ToothEvent::create([
                'patient_id' => $p->id, 'tooth_fdi' => 11,
                'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
                'state' => ToothEventState::PLANIFICADO, 'performed_at' => now(),
            ]);
            $this->fail('Se esperaba LogicException por condición planificada.');
        } catch (\LogicException) {
            // esperado
        }

        // Espejo: un PROCEDIMIENTO es un ACTO (planificado/completado), nunca un hallazgo EXISTENTE.
        try {
            ToothEvent::create([
                'patient_id' => $p->id, 'tooth_fdi' => 12,
                'type' => ToothEventType::PROCEDIMIENTO, 'catalog_code' => 'RESINA',
                'state' => ToothEventState::EXISTENTE, 'performed_at' => now(),
            ]);
            $this->fail('Se esperaba LogicException por procedimiento existente.');
        } catch (\LogicException) {
            // esperado
        }

        // Ninguno de los dos eventos incoherentes se persistió: la guarda corre en `creating`,
        // antes del INSERT (misma línea de defensa que el append-only, en la escritura).
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_el_orm_rechaza_una_fase_clinica_sobre_un_estado_no_planificado(): void
    {
        $p = $this->patient();

        // La FASE CLÍNICA (urgencia/funcional/estética) SECUENCIA el plan de tratamiento y solo
        // existe en partidas PLANIFICADAS. El ORM sella la coherencia fase↔estado,
        // no solo el controlador: un `create()` directo (seeder, import, futuro controlador, prueba)
        // con una fase sobre un estado EXISTENTE o COMPLETADO persistiría DATO MUERTO — el desglose
        // por fase del presupuesto solo agrupa PLANIFICADAS, así que esa fase nunca afloraría en el
        // cálculo pero contaminaría el log inmutable con una prioridad que el dominio no reconoce.

        // (a) Fase sobre una CONDICIÓN existente (una caries no se "prioriza"): rechazada.
        try {
            $this->event($p, [
                'tooth_fdi' => 21, 'catalog_code' => 'CARIES',
                'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE,
                'phase' => TreatmentPhase::URGENCIA,
            ]);
            $this->fail('Se esperaba LogicException por fase sobre una condición existente.');
        } catch (\LogicException) {
            // esperado
        }

        // (b) Fase sobre un procedimiento ya COMPLETADO (lo hecho no se secuencia): rechazada.
        try {
            $this->event($p, [
                'tooth_fdi' => 22, 'catalog_code' => 'RESINA',
                'type' => ToothEventType::PROCEDIMIENTO, 'state' => ToothEventState::COMPLETADO,
                'phase' => TreatmentPhase::FUNCIONAL,
            ]);
            $this->fail('Se esperaba LogicException por fase sobre un procedimiento completado.');
        } catch (\LogicException) {
            // esperado
        }

        // Ninguno de los dos eventos incoherentes se persistió: la guarda corre en `creating`.
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());

        // Controles legítimos que SÍ se persisten: la MISMA fase sobre un PLANIFICADO es válida, y un
        // planificado SIN fase también (la fase es opcional, solo se restringe a estar planificado).
        $conFase = $this->event($p, [
            'tooth_fdi' => 23, 'catalog_code' => 'RESINA',
            'type' => ToothEventType::PROCEDIMIENTO, 'state' => ToothEventState::PLANIFICADO,
            'phase' => TreatmentPhase::URGENCIA,
        ]);
        $sinFase = $this->event($p, [
            'tooth_fdi' => 24, 'catalog_code' => 'RESINA',
            'type' => ToothEventType::PROCEDIMIENTO, 'state' => ToothEventState::PLANIFICADO,
            'phase' => null,
        ]);

        $this->assertTrue($conFase->exists);
        $this->assertSame(TreatmentPhase::URGENCIA, $conFase->phase);
        $this->assertTrue($sinFase->exists);
        $this->assertNull($sinFase->phase);
        $this->assertSame(2, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_el_orm_rechaza_un_evento_cuyo_tipo_no_corresponde_al_catalogo(): void
    {
        $p = $this->patient();

        // La NATURALEZA del evento (condición=hallazgo vs. procedimiento=acto) la define el ítem del
        // catálogo, no el cliente — mismo principio anti-spoof que el precio/IVA/CDT/is_whole_tooth. El
        // ORM sella la coherencia tipo↔catálogo (la ÚLTIMA puerta que vivía solo en el controlador y la
        // única que cruza el evento con el catálogo): un `create()` directo (seeder, import, futuro
        // controlador, prueba) con un `type` que contradice al del ítem persistía un evento cuyo tipo
        // falsea su propia naturaleza y el rol de render, y contamina el plan de tratamiento.

        // (a) 'procedimiento' sobre un código de CONDICIÓN (CARIES es condición): rechazado.
        try {
            ToothEvent::create([
                'patient_id' => $p->id, 'tooth_fdi' => 21,
                'type' => ToothEventType::PROCEDIMIENTO, 'catalog_code' => 'CARIES',
                'state' => ToothEventState::PLANIFICADO, 'performed_at' => now(),
            ]);
            $this->fail('Se esperaba LogicException por tipo procedimiento sobre un código de condición.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('no corresponde al del ítem', $e->getMessage());
        }

        // (b) 'condicion' sobre un código de PROCEDIMIENTO (RESINA es procedimiento): rechazado.
        try {
            ToothEvent::create([
                'patient_id' => $p->id, 'tooth_fdi' => 22,
                'type' => ToothEventType::CONDICION, 'catalog_code' => 'RESINA',
                'state' => ToothEventState::EXISTENTE, 'performed_at' => now(),
            ]);
            $this->fail('Se esperaba LogicException por tipo condición sobre un código de procedimiento.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('no corresponde al del ítem', $e->getMessage());
        }

        // Ninguno de los dos eventos incoherentes se persistió: la guarda corre en `creating`.
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());

        // Controles legítimos que SÍ se persisten: cada tipo con su código coherente del catálogo.
        $condicion = $this->event($p, [
            'tooth_fdi' => 23, 'catalog_code' => 'CARIES',
            'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE,
        ]);
        $procedimiento = $this->event($p, [
            'tooth_fdi' => 24, 'catalog_code' => 'RESINA',
            'type' => ToothEventType::PROCEDIMIENTO, 'state' => ToothEventState::PLANIFICADO,
        ]);

        $this->assertTrue($condicion->exists);
        $this->assertTrue($procedimiento->exists);
        $this->assertSame(2, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_el_orm_rechaza_un_evento_de_pieza_completa_con_superficie(): void
    {
        $p = $this->patient();

        // Un evento de PIEZA COMPLETA (extracción/ausencia/implante — is_whole_tooth) actúa sobre
        // TODO el diente y no lleva superficie. El ORM sella la coherencia superficie↔pieza-completa,
        // no solo el controlador: un `create()` directo con is_whole_tooth=true Y una superficie
        // fabricaría un hallazgo anatómicamente imposible que además PARTE en dos claves de derivación
        // ("16:*" vs "16:O") lo que es una sola pieza, escapando al colapso pieza completa.
        try {
            ToothEvent::create([
                'patient_id' => $p->id, 'tooth_fdi' => 16,
                'surface' => ToothSurface::OCLUSAL,
                'is_whole_tooth' => true,
                'type' => ToothEventType::PROCEDIMIENTO, 'catalog_code' => 'EXTRACCION',
                'state' => ToothEventState::COMPLETADO, 'performed_at' => now(),
            ]);
            $this->fail('Se esperaba LogicException por pieza completa con superficie.');
        } catch (\LogicException) {
            // esperado
        }

        // El evento incoherente no se persistió: la guarda corre en `creating`, antes del INSERT.
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());

        // Control: la MISMA pieza completa SIN superficie (null) sí se persiste — la guarda solo
        // rechaza el par incoherente, no bloquea la extracción legítima sobre toda la pieza.
        $ok = $this->event($p, [
            'tooth_fdi' => 16, 'surface' => null, 'is_whole_tooth' => true,
            'type' => ToothEventType::PROCEDIMIENTO, 'catalog_code' => 'EXTRACCION',
            'state' => ToothEventState::COMPLETADO,
        ]);
        $this->assertTrue($ok->exists);
        $this->assertNull($ok->surface);
    }

    public function test_el_orm_rechaza_una_superficie_de_mordida_incoherente_con_la_anatomia(): void
    {
        $p = $this->patient();

        // La superficie INCISAL es el borde de corte de los ANTERIORES (incisivos/caninos) y la
        // OCLUSAL la cara masticatoria de los POSTERIORES (premolares/molares). El ORM sella la
        // coherencia superficie↔anatomía, no solo el controlador: un `create()` directo (seeder,
        // import, futuro controlador, prueba) con una superficie de mordida imposible fabricaría un
        // hallazgo anatómicamente incoherente que falsea el charteo.

        // (a) INCISAL sobre un MOLAR (16, posterior): imposible.
        try {
            $this->event($p, ['tooth_fdi' => 16, 'surface' => ToothSurface::INCISAL, 'catalog_code' => 'CARIES', 'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE]);
            $this->fail('Se esperaba LogicException por incisal sobre un posterior.');
        } catch (\LogicException) {
            // esperado
        }

        // (b) OCLUSAL sobre un INCISIVO (11, anterior): imposible espejo del anterior.
        try {
            $this->event($p, ['tooth_fdi' => 11, 'surface' => ToothSurface::OCLUSAL, 'catalog_code' => 'CARIES', 'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE]);
            $this->fail('Se esperaba LogicException por oclusal sobre un anterior.');
        } catch (\LogicException) {
            // esperado
        }

        // (c) SUPERNUMERARIO ligado a un MOLAR (paramolar) con superficie INCISAL: hereda la anatomía
        // POSTERIOR de la vecina → incisal imposible. La región se toma de `neighbor_tooth_fdi`.
        try {
            $this->event($p, [
                'tooth_fdi' => 55, 'surface' => ToothSurface::INCISAL, 'catalog_code' => 'CARIES',
                'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE,
                'is_supernumerary' => true, 'neighbor_tooth_fdi' => 16,
            ]);
            $this->fail('Se esperaba LogicException por incisal en un supernumerario ligado a un posterior.');
        } catch (\LogicException) {
            // esperado
        }

        // Ninguno de los tres eventos incoherentes se persistió: la guarda corre en `creating`.
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());

        // Controles legítimos que SÍ se persisten: la guarda solo rechaza el par imposible.
        $incisalAnterior = $this->event($p, ['tooth_fdi' => 11, 'surface' => ToothSurface::INCISAL, 'catalog_code' => 'CARIES', 'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE]);
        $oclusalPosterior = $this->event($p, ['tooth_fdi' => 16, 'surface' => ToothSurface::OCLUSAL, 'catalog_code' => 'CARIES', 'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE]);
        // Superficie NO de mordida (mesial) sobre cualquier pieza: sin restricción anatómica.
        $mesialMolar = $this->event($p, ['tooth_fdi' => 16, 'surface' => ToothSurface::MESIAL, 'catalog_code' => 'CARIES', 'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE]);
        // Supernumerario ligado a un incisivo (mesiodens) con incisal: hereda anatomía ANTERIOR → válido.
        $mesiodens = $this->event($p, [
            'tooth_fdi' => 51, 'surface' => ToothSurface::INCISAL, 'catalog_code' => 'CARIES',
            'type' => ToothEventType::CONDICION, 'state' => ToothEventState::EXISTENTE,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 11,
        ]);

        $this->assertTrue($incisalAnterior->exists);
        $this->assertTrue($oclusalPosterior->exists);
        $this->assertTrue($mesialMolar->exists);
        $this->assertTrue($mesiodens->exists);
        $this->assertSame(4, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_scope_planned_solo_devuelve_pendientes(): void
    {
        $p = $this->patient();

        $this->event($p, ['tooth_fdi' => 24, 'state' => ToothEventState::PLANIFICADO]);
        $this->event($p, ['tooth_fdi' => 25, 'state' => ToothEventState::COMPLETADO]);

        $this->assertSame(1, ToothEvent::where('patient_id', $p->id)->planned()->count());
    }

    public function test_valida_notacion_fdi(): void
    {
        // Permanentes (cuadrantes 1-4, hasta 8 posiciones) y temporales (5-8, solo hasta 5) válidos.
        foreach ([11, 18, 48, 51, 55, 85] as $valido) {
            ToothEvent::assertValidFdi($valido);  // no lanza
        }
    }

    public function test_rechaza_pieza_fdi_fuera_de_rango(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::assertValidFdi(99);  // cuadrante 9 / posición 9 inexistentes
    }

    public function test_rechaza_pieza_temporal_inexistente(): void
    {
        // No hay premolares ni tercer molar de leche: 56-58, 66-68, 76-78, 86-88 no existen en FDI.
        // La validación laxa anterior (posición 1-8 en todo cuadrante) los admitía por error.
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::assertValidFdi(56);
    }

    public function test_convierte_fdi_a_numeracion_universal(): void
    {
        // Fuente única de la conversión FDI→Universal (render de notaciones): la
        // regla vive en el dominio, no re-implementada en JS. Permanentes 1-32 por su recorrido de
        // arcada; temporales A-T por el mismo recorrido. Se verifican las fronteras de cada cuadrante.
        $esperado = [
            11 => '8', 18 => '1', 21 => '9', 28 => '16',   // arcada superior permanente
            31 => '24', 38 => '17', 41 => '25', 48 => '32', // arcada inferior permanente
            51 => 'E', 55 => 'A', 61 => 'F', 65 => 'J',     // arcada superior temporal
            71 => 'O', 75 => 'K', 81 => 'P', 85 => 'T',     // arcada inferior temporal
        ];

        foreach ($esperado as $fdi => $universal) {
            $this->assertSame($universal, ToothEvent::universalNotation($fdi), "FDI {$fdi} → Universal {$universal}");
        }
    }

    public function test_numeracion_universal_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Una pieza que no existe en la notación FDI no tiene número Universal: la conversión reusa el
        // mismo validador del dominio ({@see ToothEvent::assertValidFdi()}) y lanza en vez de devolver
        // una conversión sin sentido (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::universalNotation(56);
    }

    public function test_convierte_fdi_a_simbolo_palmer(): void
    {
        // Fuente única del símbolo PALMER intra-cuadrante (tercera notación): la
        // regla vive en el dominio, no re-implementada en JS. Permanentes = posición 1-8 del cuadrante
        // (el MISMO símbolo en los cuatro cuadrantes: el corchete —render— los distingue, no el dato);
        // temporales = letras A-E por posición. El corchete de cuadrante NO es responsabilidad de este
        // método (lo dibuja la UI con el `quadrant`); aquí solo se sella el símbolo del dominio.
        $esperado = [
            // Permanentes: incisivo central (posición 1) → "1"; tercer molar (posición 8) → "8", en los
            // cuatro cuadrantes (mismo símbolo, distinto corchete).
            11 => '1', 18 => '8', 21 => '1', 28 => '8',
            31 => '1', 38 => '8', 41 => '1', 48 => '8',
            // Temporales/de leche: incisivo central (posición 1) → "A"; segundo molar (posición 5) → "E".
            51 => 'A', 55 => 'E', 61 => 'A', 65 => 'E',
            71 => 'A', 75 => 'E', 81 => 'A', 85 => 'E',
        ];

        foreach ($esperado as $fdi => $palmer) {
            $this->assertSame($palmer, ToothEvent::palmerNotation($fdi), "FDI {$fdi} → Palmer {$palmer}");
        }
    }

    public function test_simbolo_palmer_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como Universal: una pieza inexistente en FDI no tiene símbolo Palmer. Reusa el validador
        // único del dominio ({@see ToothEvent::assertValidFdi()}) y lanza (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::palmerNotation(56);
    }

    public function test_deriva_el_grupo_anatomico_del_fdi(): void
    {
        // Fuente única del GRUPO anatómico (incisivo/canino/premolar/molar): clasificación fija de la
        // anatomía dental, no re-implementada en JS. Se verifican las fronteras de cada grupo en la
        // dentición PERMANENTE (posiciones 1-2 incisivo, 3 canino, 4-5 premolar, 6-8 molar).
        $esperado = [
            11 => 'incisor', 12 => 'incisor',   // central y lateral
            13 => 'canine',                       // canino
            14 => 'premolar', 15 => 'premolar',  // 1er y 2º premolar
            16 => 'molar', 17 => 'molar', 18 => 'molar', // 1er, 2º y 3er molar
            // Otros cuadrantes permanentes: mismo mapeo por posición.
            23 => 'canine', 34 => 'premolar', 48 => 'molar',
        ];

        foreach ($esperado as $fdi => $group) {
            $this->assertSame($group, ToothEvent::toothGroup($fdi), "FDI {$fdi} → grupo {$group}");
        }
    }

    public function test_en_la_denticion_temporal_las_posiciones_4_y_5_son_molares_no_premolares(): void
    {
        // La trampa que un mapeo en JS suele equivocar: los premolares SOLO existen en la permanente.
        // En la dentición TEMPORAL (cuadrantes 5-8) las posiciones 4-5 son MOLARES de leche. El grupo
        // depende del cuadrante, no solo de la posición.
        $this->assertSame('incisor', ToothEvent::toothGroup(51));  // incisivo central primario
        $this->assertSame('incisor', ToothEvent::toothGroup(52));  // incisivo lateral primario
        $this->assertSame('canine', ToothEvent::toothGroup(53));   // canino primario
        $this->assertSame('molar', ToothEvent::toothGroup(54));    // 1er molar de leche (¡no premolar!)
        $this->assertSame('molar', ToothEvent::toothGroup(55));    // 2º molar de leche (¡no premolar!)
        // Ningún premolar en la dentición temporal: recorre las 20 piezas primarias y verifícalo.
        foreach ([5, 6, 7, 8] as $quadrant) {
            foreach ([1, 2, 3, 4, 5] as $position) {
                $this->assertNotSame(
                    'premolar',
                    ToothEvent::toothGroup($quadrant * 10 + $position),
                    "La pieza temporal {$quadrant}{$position} no puede ser premolar"
                );
            }
        }
    }

    public function test_el_grupo_anatomico_es_coherente_con_is_anterior(): void
    {
        // El grupo es más fino que is_anterior pero no puede divergir: incisivo/canino ⟺ anterior;
        // premolar/molar ⟺ posterior. Se recorren TODAS las piezas nominales para sellar la coherencia.
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;
                $group = ToothEvent::toothGroup($fdi);
                $esAnteriorPorGrupo = in_array($group, ['incisor', 'canine'], true);
                $this->assertSame(
                    ToothEvent::isAnteriorFdi($fdi),
                    $esAnteriorPorGrupo,
                    "FDI {$fdi} (grupo {$group}) debe coincidir con isAnteriorFdi"
                );
            }
        }
    }

    public function test_el_grupo_anatomico_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como Universal/Palmer: una pieza inexistente en FDI no tiene grupo. Reusa el validador único
        // del dominio ({@see ToothEvent::assertValidFdi()}) y lanza (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::toothGroup(56);
    }

    public function test_deriva_la_arcada_y_el_lado_anatomico_del_fdi(): void
    {
        // Fuente única de la LOCALIZACIÓN de la pieza en la boca: arcada (maxilar/mandibular) + lado
        // ANATÓMICO del paciente (derecho/izquierdo), ambos codificados en el cuadrante del FDI. Se
        // verifican las cuatro esquinas en ambas denticiones (el temporal replica 1-4 → 5-8).
        $esperado = [
            // Permanentes: 1 sup.der · 2 sup.izq · 3 inf.izq · 4 inf.der (perspectiva del paciente).
            11 => ['maxillary', 'right'],  18 => ['maxillary', 'right'],
            21 => ['maxillary', 'left'],   28 => ['maxillary', 'left'],
            31 => ['mandibular', 'left'],  38 => ['mandibular', 'left'],
            41 => ['mandibular', 'right'], 48 => ['mandibular', 'right'],
            // Temporales: mismo cuadrante físico de la boca (5≡1, 6≡2, 7≡3, 8≡4).
            55 => ['maxillary', 'right'],  65 => ['maxillary', 'left'],
            75 => ['mandibular', 'left'],  85 => ['mandibular', 'right'],
        ];

        foreach ($esperado as $fdi => [$arch, $side]) {
            $this->assertSame($arch, ToothEvent::toothArch($fdi), "FDI {$fdi} → arcada {$arch}");
            $this->assertSame($side, ToothEvent::toothSide($fdi), "FDI {$fdi} → lado {$side}");
        }
    }

    public function test_arcada_y_lado_particionan_toda_la_denticion_coherentes_con_el_cuadrante(): void
    {
        // Recorre TODAS las piezas nominales y sella que arcada y lado se derivan SOLO del cuadrante
        // (idéntico en permanente y temporal) y son coherentes con `dentition`: superior ⟺ cuadrantes
        // 1-2/5-6, inferior ⟺ 3-4/7-8; derecho ⟺ 1/4/5/8, izquierdo ⟺ 2/3/6/7. La regla no debe
        // divergir de la que la UI usa para maquetar los cuatro cuadrantes.
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;
                $this->assertSame(
                    in_array($quadrant, [1, 2, 5, 6], true) ? 'maxillary' : 'mandibular',
                    ToothEvent::toothArch($fdi),
                    "FDI {$fdi}: arcada según cuadrante {$quadrant}"
                );
                $this->assertSame(
                    in_array($quadrant, [1, 4, 5, 8], true) ? 'right' : 'left',
                    ToothEvent::toothSide($fdi),
                    "FDI {$fdi}: lado según cuadrante {$quadrant}"
                );
            }
        }
    }

    public function test_arcada_y_lado_rechazan_una_pieza_fdi_inexistente(): void
    {
        // Como Universal/Palmer/grupo: una pieza inexistente en FDI no tiene arcada ni lado. Ambos
        // reusan el validador único del dominio ({@see ToothEvent::assertValidFdi()}).
        $lanzoArcada = false;
        try {
            ToothEvent::toothArch(56); // molar de leche inexistente
        } catch (InvalidArgumentException) {
            $lanzoArcada = true;
        }
        $this->assertTrue($lanzoArcada, 'toothArch(56) debe lanzar: 56 no es una pieza FDI real');

        $this->expectException(InvalidArgumentException::class);
        ToothEvent::toothSide(88); // molar de leche inexistente
    }

    public function test_deriva_el_nombre_clinico_de_las_superficies_libres_del_fdi(): void
    {
        // Fuente única del NOMBRE clínico de las caras LIBRES: la VESTIBULAR es labial en anteriores y
        // buccal en posteriores (frontera = REGIÓN, {@see ToothEvent::isAnteriorFdi()}); la LINGUAL es
        // palatal en la arcada superior y lingual en la inferior (frontera = ARCADA,
        // {@see ToothEvent::toothArch()}). Ejes DISTINTOS: las dos caras NO comparten criterio.
        $esperado = [
            //         fdi   vestibular  lingual
            11 => ['labial', 'palatal'],   // incisivo central sup. der.: anterior + superior
            13 => ['labial', 'palatal'],   // canino sup. der.: anterior + superior
            16 => ['buccal', 'palatal'],   // molar sup. der.: posterior + superior (misma cara interna palatal)
            31 => ['labial', 'lingual'],   // incisivo central inf. izq.: anterior + inferior
            46 => ['buccal', 'lingual'],   // molar inf. der.: posterior + inferior
            // La dentición temporal se rige por las MISMAS fronteras (región y arcada).
            51 => ['labial', 'palatal'],   // incisivo central de leche superior
            54 => ['buccal', 'palatal'],   // 1er molar de leche superior
            85 => ['buccal', 'lingual'],   // 2º molar de leche inferior
        ];

        foreach ($esperado as $fdi => [$vestibular, $lingual]) {
            $this->assertSame($vestibular, ToothEvent::vestibularSurfaceName($fdi), "FDI {$fdi} → vestibular {$vestibular}");
            $this->assertSame($lingual, ToothEvent::lingualSurfaceName($fdi), "FDI {$fdi} → lingual {$lingual}");
        }
    }

    public function test_el_nombre_de_superficie_libre_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como arcada/lado/grupo: una pieza inexistente en FDI no tiene nombre de superficie. Ambos
        // reusan el validador único del dominio ({@see ToothEvent::assertValidFdi()}).
        $lanzoVestibular = false;
        try {
            ToothEvent::vestibularSurfaceName(56); // molar de leche inexistente
        } catch (InvalidArgumentException) {
            $lanzoVestibular = true;
        }
        $this->assertTrue($lanzoVestibular, 'vestibularSurfaceName(56) debe lanzar: 56 no es una pieza FDI real');

        $this->expectException(InvalidArgumentException::class);
        ToothEvent::lingualSurfaceName(88); // molar de leche inexistente
    }

    public function test_deriva_el_nombre_anatomico_de_la_pieza_del_fdi(): void
    {
        // Fuente única del NOMBRE anatómico de la pieza: más fino que el grupo (incisivo central vs
        // lateral, 1er vs 2º premolar, 1er/2º/3er molar). El ORDINAL se REINICIA por grupo (posición 6 =
        // primer molar, no «sexto»); los incisivos se nombran central (1) y lateral (2), no 1º/2º.
        $esperado = [
            11 => 'central_incisor', 12 => 'lateral_incisor', 13 => 'canine',
            14 => 'first_premolar', 15 => 'second_premolar',
            16 => 'first_molar', 17 => 'second_molar', 18 => 'third_molar',
            // Otros cuadrantes permanentes: mismo mapeo por posición.
            21 => 'central_incisor', 34 => 'first_premolar', 48 => 'third_molar',
        ];

        foreach ($esperado as $fdi => $name) {
            $this->assertSame($name, ToothEvent::toothName($fdi), "FDI {$fdi} → {$name}");
        }
    }

    public function test_en_la_denticion_temporal_las_posiciones_4_y_5_son_molares_de_leche_no_premolares(): void
    {
        // La MISMA trampa que el grupo, ahora en el nombre: en la dentición TEMPORAL (cuadrantes 5-8) las
        // posiciones 4-5 son el PRIMER y SEGUNDO molar de leche, NO premolares. La clave first_molar/
        // second_molar es la misma que en la permanente; `dentition` (ya expuesta) las separa.
        $this->assertSame('central_incisor', ToothEvent::toothName(51));
        $this->assertSame('lateral_incisor', ToothEvent::toothName(52));
        $this->assertSame('canine', ToothEvent::toothName(53));
        $this->assertSame('first_molar', ToothEvent::toothName(54));   // 1er molar de leche (¡no premolar!)
        $this->assertSame('second_molar', ToothEvent::toothName(55));  // 2º molar de leche (¡no premolar!)
        // Ningún premolar en la dentición temporal: recorre las 20 piezas primarias y verifícalo.
        foreach ([5, 6, 7, 8] as $quadrant) {
            foreach ([1, 2, 3, 4, 5] as $position) {
                $name = ToothEvent::toothName($quadrant * 10 + $position);
                $this->assertNotContains(
                    $name,
                    ['first_premolar', 'second_premolar'],
                    "La pieza temporal {$quadrant}{$position} no puede ser premolar"
                );
            }
        }
    }

    public function test_el_nombre_anatomico_es_coherente_con_el_grupo(): void
    {
        // INVARIANTE: el nombre no puede divergir del grupo, del que se DERIVA. El prefijo de CLASE del
        // nombre es siempre el `tooth_group` de la pieza (central_incisor⟺incisor, first_premolar⟺premolar,
        // third_molar⟺molar). Se recorren TODAS las piezas nominales para sellar la coherencia.
        $nombreAGrupo = [
            'central_incisor' => 'incisor', 'lateral_incisor' => 'incisor',
            'canine' => 'canine',
            'first_premolar' => 'premolar', 'second_premolar' => 'premolar',
            'first_molar' => 'molar', 'second_molar' => 'molar', 'third_molar' => 'molar',
        ];
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;
                $name = ToothEvent::toothName($fdi);
                $this->assertArrayHasKey($name, $nombreAGrupo, "FDI {$fdi}: nombre {$name} conocido");
                $this->assertSame(
                    ToothEvent::toothGroup($fdi),
                    $nombreAGrupo[$name],
                    "FDI {$fdi} ({$name}): el prefijo de clase del nombre es su grupo"
                );
            }
        }
    }

    public function test_el_nombre_anatomico_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como grupo/arcada/superficie: una pieza inexistente en FDI no tiene nombre. Reusa el validador
        // único del dominio vía toothGroup (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::toothName(56);
    }

    public function test_el_predecesor_temporal_es_la_inversa_exacta_del_sucesor_permanente(): void
    {
        // El predecesor de leche ({@see ToothEvent::permanentPredecessorFdi()}) es la relación INVERSA
        // del sucesor ({@see ToothEvent::permanentSuccessorFdi()}): recorre TODA la dentición y sella
        // que sucesor(predecesor(x)) == x en las permanentes que tuvieron diente de leche, y que ambos
        // extremos sin pareja son null (molares permanentes 6-8 sin predecesor; permanentes en general
        // sin sucesor; temporales sin predecesor). La regla no debe divergir de la del sucesor.
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;

                if ($quadrant <= 4 && $position <= 5) {
                    // Permanente con predecesor: apunta al temporal del mismo cuadrante físico+posición…
                    $pred = ToothEvent::permanentPredecessorFdi($fdi);
                    $this->assertSame(($quadrant + 4) * 10 + $position, $pred, "predecesor de {$fdi}");
                    // …y ese temporal tiene a la permanente como sucesor (inversa exacta).
                    $this->assertSame($fdi, ToothEvent::permanentSuccessorFdi($pred), "inversa de {$fdi}");
                } else {
                    // Molares permanentes (6-8) y todos los temporales (5-8): sin predecesor de leche.
                    $this->assertNull(ToothEvent::permanentPredecessorFdi($fdi), "sin predecesor: {$fdi}");
                }
            }
        }
    }

    public function test_el_predecesor_temporal_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como Universal/Palmer/grupo/arcada: una pieza inexistente en FDI no tiene predecesor. Reusa
        // el validador único del dominio ({@see ToothEvent::assertValidFdi()}) (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::permanentPredecessorFdi(56);
    }

    public function test_deriva_los_vecinos_mesial_y_distal_del_fdi(): void
    {
        // Fuente única de los CONTACTOS interproximales: vecino mesial (hacia la línea media) y distal
        // (hacia atrás), ambos derivados del cuadrante+posición del FDI. Se verifican los casos con
        // trampa: el cruce de la línea media en la posición 1 y el extremo distal sin vecino.
        $esperado = [
            // [fdi] => [mesial, distal]
            // LA TRAMPA: el incisivo central cruza la línea media al cuadrante pareja (11↔21, no 11→12).
            11 => [21, 12],
            21 => [11, 22],
            31 => [41, 32],
            41 => [31, 42],
            // Piezas intermedias: mesial y distal en el mismo cuadrante, una posición a cada lado.
            13 => [12, 14],
            16 => [15, 17],
            // Extremo distal permanente (3er molar): sin vecino distal.
            18 => [17, null],
            28 => [27, null],
            // Temporales: mismo cruce de línea media y mismo tope por cuadrante (5 en vez de 8).
            51 => [61, 52],
            61 => [51, 62],
            54 => [53, 55],
            55 => [54, null],   // 2º molar de leche: la pieza temporal más posterior, sin vecino distal
            85 => [84, null],
        ];

        foreach ($esperado as $fdi => [$mesial, $distal]) {
            $this->assertSame($mesial, ToothEvent::mesialNeighborFdi($fdi), "FDI {$fdi} → vecino mesial");
            $this->assertSame($distal, ToothEvent::distalNeighborFdi($fdi), "FDI {$fdi} → vecino distal");
        }
    }

    public function test_los_vecinos_mesial_y_distal_son_coherentes_en_toda_la_denticion(): void
    {
        // Recorre TODAS las piezas nominales y sella las relaciones recíprocas de la adyacencia:
        //  - dentro del cuadrante (posición > 1) la relación es INVERSA: distal(mesial(x)) == x.
        //  - en la línea media (posición 1) la relación es SIMÉTRICA: los dos centrales son mutuamente
        //    mesiales, así que mesial(mesial(x)) == x (no inversa: cruzar dos veces vuelve al origen).
        //  - salvo el extremo distal (sin vecino), mesial(distal(x)) == x.
        //  - solo la pieza más posterior de cada cuadrante tiene distal == null.
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;

                $mesial = ToothEvent::mesialNeighborFdi($fdi);
                $distal = ToothEvent::distalNeighborFdi($fdi);

                // La mesial nunca es null y siempre es una pieza FDI válida.
                ToothEvent::assertValidFdi($mesial);

                if ($position === 1) {
                    // Línea media: mutuamente mesiales (mesial↔mesial), no mesial↔distal.
                    $this->assertSame($fdi, ToothEvent::mesialNeighborFdi($mesial), "línea media {$fdi}");
                    // El cruce queda en la MISMA dentición (permanente↔permanente, temporal↔temporal).
                    $this->assertSame($quadrant <= 4, intdiv($mesial, 10) <= 4, "misma dentición {$fdi}");
                } else {
                    // Dentro del cuadrante: inversa exacta.
                    $this->assertSame($fdi, ToothEvent::distalNeighborFdi($mesial), "inversa mesial de {$fdi}");
                }

                if ($position >= $maxPosition) {
                    $this->assertNull($distal, "extremo distal sin vecino: {$fdi}");
                } else {
                    $this->assertSame($fdi, ToothEvent::mesialNeighborFdi($distal), "inversa distal de {$fdi}");
                }
            }
        }
    }

    public function test_los_vecinos_mesial_y_distal_rechazan_una_pieza_fdi_inexistente(): void
    {
        // Como el resto de derivaciones FDI: una pieza inexistente no tiene vecinos. Ambos reusan el
        // validador único del dominio ({@see ToothEvent::assertValidFdi()}).
        $lanzoMesial = false;
        try {
            ToothEvent::mesialNeighborFdi(56); // molar de leche inexistente
        } catch (InvalidArgumentException) {
            $lanzoMesial = true;
        }
        $this->assertTrue($lanzoMesial, 'mesialNeighborFdi(56) debe lanzar: 56 no es una pieza FDI real');

        $this->expectException(InvalidArgumentException::class);
        ToothEvent::distalNeighborFdi(88); // molar de leche inexistente
    }

    public function test_deriva_la_pieza_homologa_contralateral_del_fdi(): void
    {
        // Fuente única del «diente espejo»: el mismo diente del OTRO lado de la MISMA arcada, derivado
        // del cuadrante pareja conservando la posición. Se verifican los casos con trampa (conserva
        // arcada, voltea lado) en ambas denticiones.
        $esperado = [
            // Permanentes: cuadrante pareja de la arcada, misma posición.
            11 => 21, 21 => 11,     // incisivos centrales superiores
            31 => 41, 41 => 31,     // incisivos centrales inferiores
            16 => 26, 26 => 16,     // primeros molares superiores
            48 => 38, 38 => 48,     // terceros molares inferiores
            // Temporales/de leche: mismo reflejo (5↔6, 7↔8), misma posición.
            51 => 61, 61 => 51,
            55 => 65, 85 => 75,
        ];

        foreach ($esperado as $fdi => $contra) {
            $this->assertSame($contra, ToothEvent::contralateralFdi($fdi), "FDI {$fdi} → homóloga contralateral");
        }
    }

    public function test_la_homologa_contralateral_es_coherente_en_toda_la_denticion(): void
    {
        // Recorre TODAS las piezas nominales y sella las propiedades de la relación:
        //  - SIMÉTRICA (su propia inversa): contralateral(contralateral(x)) == x.
        //  - conserva la ARCADA y voltea el LADO (misma arcada, lado opuesto).
        //  - conserva el GRUPO anatómico y la dentición (permanente/temporal); nunca es null.
        //  - para el incisivo central (posición 1) coincide con el vecino mesial; en el resto difiere.
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;

                $contra = ToothEvent::contralateralFdi($fdi);

                // Siempre una pieza FDI válida (nunca null) y distinta de la original.
                ToothEvent::assertValidFdi($contra);
                $this->assertNotSame($fdi, $contra, "la homóloga de {$fdi} es otra pieza");

                // Simétrica: cruzar dos veces la línea media vuelve al origen.
                $this->assertSame($fdi, ToothEvent::contralateralFdi($contra), "simétrica {$fdi}");

                // Misma arcada, lado opuesto, mismo grupo y misma dentición.
                $this->assertSame(ToothEvent::toothArch($fdi), ToothEvent::toothArch($contra), "misma arcada {$fdi}");
                $this->assertNotSame(ToothEvent::toothSide($fdi), ToothEvent::toothSide($contra), "lado opuesto {$fdi}");
                $this->assertSame(ToothEvent::toothGroup($fdi), ToothEvent::toothGroup($contra), "mismo grupo {$fdi}");
                $this->assertSame($quadrant <= 4, intdiv($contra, 10) <= 4, "misma dentición {$fdi}");
                $this->assertSame($position, $contra % 10, "misma posición {$fdi}");

                // El incisivo central se contacta con su homóloga por la línea media → mesial == contralateral.
                if ($position === 1) {
                    $this->assertSame($contra, ToothEvent::mesialNeighborFdi($fdi), "central: mesial == contralateral {$fdi}");
                } else {
                    $this->assertNotSame($contra, ToothEvent::mesialNeighborFdi($fdi), "no central: mesial != contralateral {$fdi}");
                }
            }
        }
    }

    public function test_la_homologa_contralateral_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como el resto de derivaciones FDI: una pieza inexistente no tiene homóloga. Reusa el
        // validador único del dominio ({@see ToothEvent::assertValidFdi()}) (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::contralateralFdi(56);
    }

    public function test_deriva_la_pieza_antagonista_del_fdi(): void
    {
        // Fuente única del «diente que ocluye de enfrente»: la pieza de la arcada OPUESTA del MISMO
        // lado, derivada del cuadrante opuesto conservando la posición. Se verifican los casos con
        // trampa (conserva lado, voltea arcada) en ambas denticiones.
        $esperado = [
            // Permanentes: cuadrante de la arcada opuesta del mismo lado (1↔4, 2↔3), misma posición.
            11 => 41, 41 => 11,     // incisivos centrales derechos (sup.↔inf.)
            21 => 31, 31 => 21,     // incisivos centrales izquierdos
            26 => 36, 36 => 26,     // primeros molares izquierdos
            18 => 48, 48 => 18,     // terceros molares derechos
            // Temporales/de leche: mismo emparejamiento (5↔8, 6↔7), misma posición.
            51 => 81, 81 => 51,
            65 => 75, 85 => 55,
        ];

        foreach ($esperado as $fdi => $antag) {
            $this->assertSame($antag, ToothEvent::antagonistFdi($fdi), "FDI {$fdi} → antagonista");
        }
    }

    public function test_el_antagonista_es_coherente_en_toda_la_denticion(): void
    {
        // Recorre TODAS las piezas nominales y sella las propiedades de la relación:
        //  - SIMÉTRICA (su propia inversa): antagonista(antagonista(x)) == x.
        //  - conserva el LADO y voltea la ARCADA (el ESPEJO del contralateral); nunca es null.
        //  - conserva el GRUPO anatómico, la dentición y la posición.
        //  - SIEMPRE difiere del contralateral (uno voltea el lado, el otro la arcada).
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            $maxPosition = $quadrant <= 4 ? 8 : 5;
            foreach (range(1, $maxPosition) as $position) {
                $fdi = $quadrant * 10 + $position;

                $antag = ToothEvent::antagonistFdi($fdi);

                // Siempre una pieza FDI válida (nunca null) y distinta de la original.
                ToothEvent::assertValidFdi($antag);
                $this->assertNotSame($fdi, $antag, "el antagonista de {$fdi} es otra pieza");

                // Simétrica: enfrentar dos veces vuelve al origen.
                $this->assertSame($fdi, ToothEvent::antagonistFdi($antag), "simétrica {$fdi}");

                // Mismo lado, arcada opuesta, mismo grupo, misma dentición y misma posición.
                $this->assertSame(ToothEvent::toothSide($fdi), ToothEvent::toothSide($antag), "mismo lado {$fdi}");
                $this->assertNotSame(ToothEvent::toothArch($fdi), ToothEvent::toothArch($antag), "arcada opuesta {$fdi}");
                $this->assertSame(ToothEvent::toothGroup($fdi), ToothEvent::toothGroup($antag), "mismo grupo {$fdi}");
                $this->assertSame($quadrant <= 4, intdiv($antag, 10) <= 4, "misma dentición {$fdi}");
                $this->assertSame($position, $antag % 10, "misma posición {$fdi}");

                // ESPEJO del contralateral: nunca son la misma pieza (uno voltea lado, el otro arcada).
                $this->assertNotSame(ToothEvent::contralateralFdi($fdi), $antag, "antagonista != contralateral {$fdi}");
            }
        }
    }

    public function test_el_antagonista_rechaza_una_pieza_fdi_inexistente(): void
    {
        // Como el resto de derivaciones FDI: una pieza inexistente no tiene antagonista. Reusa el
        // validador único del dominio ({@see ToothEvent::assertValidFdi()}) (56 = molar de leche inexistente).
        $this->expectException(InvalidArgumentException::class);
        ToothEvent::antagonistFdi(56);
    }

    public function test_el_orm_sella_la_notacion_fdi_no_solo_el_controlador(): void
    {
        $p = $this->patient();

        // La validez de la notación FDI se sella en el ORM (`creating`), no solo en el controlador:
        // un `create()` directo (seeder, import, futuro controlador, prueba) con una pieza que no
        // existe en la notación fabricaría un diente imposible que falsea el charteo y la derivación.

        // (a) Pieza NOMINAL fuera de rango (99): rechazada.
        try {
            $this->event($p, ['tooth_fdi' => 99]);
            $this->fail('Se esperaba InvalidArgumentException por FDI nominal fuera de rango.');
        } catch (InvalidArgumentException) {
            // esperado
        }

        // (b) Molar de leche inexistente (56, no hay premolares temporales): rechazado.
        try {
            $this->event($p, ['tooth_fdi' => 56]);
            $this->fail('Se esperaba InvalidArgumentException por pieza temporal inexistente.');
        } catch (InvalidArgumentException) {
            // esperado
        }

        // (c) SUPERNUMERARIO con pieza VECINA inexistente (99): la vecina SÍ es nominal y debe
        // existir (de ella se hereda la anatomía y la identidad de derivación). El propio
        // `tooth_fdi` del supernumerario (91, fuera de notación) NO se valida: es una pieza extra.
        try {
            $this->event($p, [
                'tooth_fdi' => 91, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 99,
            ]);
            $this->fail('Se esperaba InvalidArgumentException por vecina de supernumerario inexistente.');
        } catch (InvalidArgumentException) {
            // esperado
        }

        // Ninguno de los tres se persistió: la guarda corre en `creating`.
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());

        // Controles legítimos que SÍ se persisten:
        // - pieza nominal válida (permanente 48 y temporal 85),
        $nominal = $this->event($p, ['tooth_fdi' => 48]);
        $temporal = $this->event($p, ['tooth_fdi' => 85]);
        // - supernumerario fuera de notación (91) ligado a una vecina nominal válida (11): su propio
        //   número no se valida, la vecina sí.
        $supernumerario = $this->event($p, [
            'tooth_fdi' => 91, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 11,
        ]);

        $this->assertTrue($nominal->exists);
        $this->assertTrue($temporal->exists);
        $this->assertTrue($supernumerario->exists);
        $this->assertSame(3, ToothEvent::where('patient_id', $p->id)->count());
    }

    public function test_el_orm_sella_la_coherencia_vecino_supernumerario_no_solo_el_controlador(): void
    {
        $p = $this->patient();

        // La relación vecino↔supernumerario se sella en el ORM (`creating`), no solo en el
        // controlador. Un `create()` directo (seeder, import, futuro controlador, prueba) que la
        // evada corrompe la derivación del vigente ({@see ToothEvent::currentKey()}) y la anatomía.

        // (a) SUPERNUMERARIO SIN vecina: rechazado. Su clave colapsaría a "S{fdi}>?:{surface}" y dos
        // supernumerarios así del mismo número/superficie colisionarían borrando uno del vigente.
        try {
            $this->event($p, ['tooth_fdi' => 91, 'is_supernumerary' => true]);
            $this->fail('Se esperaba LogicException: un supernumerario debe declarar su vecina.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('debe declarar la pieza vecina', $e->getMessage());
        }

        // (b) Pieza NOMINAL CON vecina: rechazada. La vecina (12, FDI válida) solo tiene sentido para
        // un supernumerario; una nominal ligada a otra es un dato sin significado en el modelo.
        try {
            $this->event($p, ['tooth_fdi' => 11, 'neighbor_tooth_fdi' => 12]);
            $this->fail('Se esperaba LogicException: la vecina solo aplica a un supernumerario.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('solo aplica a un supernumerario', $e->getMessage());
        }

        // (c) SUPERNUMERARIO que es su PROPIA vecina: rechazado. El supernumerario 21 (comparte número
        // con la nominal 21, permitido) apuntando a la vecina 21 (FDI válida, pasa assertValidFdi) se
        // ligaría a sí mismo en vez de a otra pieza nominal contigua.
        try {
            $this->event($p, ['tooth_fdi' => 21, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 21]);
            $this->fail('Se esperaba LogicException: un supernumerario no puede ser su propia vecina.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('no puede ser su propia pieza vecina', $e->getMessage());
        }

        // Ninguno de los tres se persistió: la guarda corre en `creating`.
        $this->assertSame(0, ToothEvent::where('patient_id', $p->id)->count());

        // Controles legítimos que SÍ se persisten: nominal sin vecina, y supernumerario ligado a una
        // vecina nominal DISTINTA y válida.
        $nominal = $this->event($p, ['tooth_fdi' => 21]);
        $supernumerario = $this->event($p, [
            'tooth_fdi' => 21, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 22,
        ]);

        $this->assertTrue($nominal->exists);
        $this->assertTrue($supernumerario->exists);
        $this->assertSame(2, ToothEvent::where('patient_id', $p->id)->count());
    }
}
