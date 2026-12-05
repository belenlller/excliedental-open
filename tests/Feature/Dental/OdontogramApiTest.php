<?php

namespace Tests\Feature\Dental;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\ToothEvent;
use App\Models\User;
use Database\Seeders\DentalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API del odontograma: lectura del estado vigente DERIVADO + alta append-only,
 * ambas con autorización a nivel de OBJETO (cierre del IDOR de PHI heredado de HIS).
 */
class OdontogramApiTest extends TestCase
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

    public function test_lectura_devuelve_el_estado_vigente_derivado_del_log(): void
    {
        $p = $this->patient();
        // Dos eventos sobre la MISMA pieza: el vigente debe ser el último (derivado, no cacheado).
        ToothEvent::create(['patient_id' => $p->id, 'tooth_fdi' => 11, 'type' => ToothEventType::CONDICION,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE, 'performed_at' => now()->subDay()]);
        ToothEvent::create(['patient_id' => $p->id, 'tooth_fdi' => 11, 'type' => ToothEventType::PROCEDIMIENTO,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::COMPLETADO, 'performed_at' => now()]);

        $res = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram");

        $res->assertOk()
            ->assertJsonCount(2, 'log')
            ->assertJsonCount(1, 'current')
            ->assertJsonPath('current.0.catalog_code', 'RESINA')
            ->assertJsonPath('current.0.state', 'completado');
    }

    public function test_lectura_expone_la_metadata_de_render_derivada_de_los_enums(): void
    {
        $p = $this->patient();
        // Procedimiento PLANIFICADO con fase: cubre rol de render + todas las etiquetas (incluida
        // superficie y fase). El Vue del odontograma consume este contrato, no re-deriva los enums.
        ToothEvent::create([
            'patient_id' => $p->id, 'tooth_fdi' => 16, 'surface' => 'O',
            'type' => ToothEventType::PROCEDIMIENTO, 'catalog_code' => 'RESINA',
            'state' => ToothEventState::PLANIFICADO, 'phase' => 'urgencia', 'performed_at' => now(),
        ]);

        $res = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram");

        // El rol semántico ('todo' para planificado) lo fija el servidor; el color es white-label en UI.
        $res->assertOk()
            ->assertJsonPath('current.0.state_role', 'todo')
            ->assertJsonPath('current.0.state_label', 'Planificado')
            ->assertJsonPath('current.0.type_label', 'Procedimiento')
            ->assertJsonPath('current.0.surface_label', 'Oclusal')
            ->assertJsonPath('current.0.phase_label', 'Urgencia');
    }

    public function test_metadata_de_render_es_nula_cuando_no_hay_superficie_ni_fase(): void
    {
        $p = $this->patient();
        // Condición EXISTENTE de toda la pieza (sin superficie ni fase): las etiquetas opcionales
        // deben venir null, no romper, y el rol de una condición es 'base'.
        ToothEvent::create([
            'patient_id' => $p->id, 'tooth_fdi' => 21, 'surface' => null,
            'type' => ToothEventType::CONDICION, 'catalog_code' => 'CARIES',
            'state' => ToothEventState::EXISTENTE, 'performed_at' => now(),
        ]);

        $res = $this->actingAs($this->user(UserRole::ADMIN))
            ->getJson("/patients/{$p->id}/odontogram");

        $res->assertOk()
            ->assertJsonPath('current.0.state_role', 'base')
            ->assertJsonPath('current.0.state_label', 'Existente')
            ->assertJsonPath('current.0.surface_label', null)
            ->assertJsonPath('current.0.phase_label', null);
    }

    public function test_idor_lectura_bloqueada_para_rol_sin_acceso_al_expediente(): void
    {
        $p = $this->patient();

        // DEPENDENCIA está autenticado y pasa el gate de lectura de interpretaciones, pero la
        // PatientPolicy lo deja FUERA del expediente → el odontograma no es alcanzable por ID.
        $this->actingAs($this->user(UserRole::DEPENDENCIA))
            ->getJson("/patients/{$p->id}/odontogram")
            ->assertForbidden();
    }

    public function test_todo_rol_que_abre_el_expediente_puede_leer_el_odontograma_y_su_plan(): void
    {
        // Contrato de la pestaña «Odontograma» del Expediente (OdontogramPanel.vue): la pestaña se
        // muestra a quien abre el expediente y consume estas DOS lecturas. Si la autorización de una
        // de ellas divergiera de la del expediente, la pestaña quedaría rota (403) para ese rol.
        $p = $this->patient();
        $abren = 0;

        foreach (UserRole::cases() as $role) {
            $u = $this->user($role);
            if ($this->actingAs($u)->get("/patients/{$p->id}/expediente")->status() !== 200) {
                continue;
            }
            $abren++;
            $this->actingAs($u)->getJson("/patients/{$p->id}/odontogram")->assertOk();
            $this->actingAs($u)->getJson("/patients/{$p->id}/odontogram/treatment-plan")
                ->assertOk()
                ->assertJsonStructure(['lines', 'by_tooth', 'by_phase', 'budget' => ['subtotal', 'iva', 'total']]);
        }

        // No vacuo: al menos un rol clínico abre el expediente.
        $this->assertGreaterThan(0, $abren);
    }

    public function test_alta_sella_paciente_y_prestador_server_side_ignorando_el_cliente(): void
    {
        $p = $this->patient();
        $other = $this->patient();
        $writer = $this->user(UserRole::ADMIN);

        $res = $this->actingAs($writer)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21,
            'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA',
            'state' => ToothEventState::PLANIFICADO->value,
            // Intentos de spoof: deben ser IGNORADOS (patient del route, provider del auth).
            'patient_id' => $other->id,
            'provider_id' => 999999,
            'performed_at' => '1999-01-01 00:00:00',
        ]);

        $res->assertCreated();
        $event = ToothEvent::firstWhere('tooth_fdi', 21);
        $this->assertSame($p->id, $event->patient_id);
        $this->assertSame($writer->id, $event->provider_id);
        $this->assertTrue($event->performed_at->isToday());
    }

    public function test_rol_sin_escritura_clinica_no_puede_agregar_eventos(): void
    {
        $p = $this->patient();

        // RECEPCIÓN ve el expediente pero NO tiene escritura clínica: el gate de ruta corta.
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->postJson("/patients/{$p->id}/odontogram/events", [
                'tooth_fdi' => 21,
                'type' => ToothEventType::PROCEDIMIENTO->value,
                'catalog_code' => 'RESINA',
                'state' => ToothEventState::PLANIFICADO->value,
            ])->assertForbidden();

        $this->assertDatabaseCount('tooth_events', 0);
    }

    public function test_la_ui_ofrece_el_alta_solo_a_quien_el_gate_de_escritura_clinica_autoriza(): void
    {
        // El botón «Registrar» del odontograma se muestra con `auth.can.nota_clinica` (solo UX). Debe
        // coincidir EXACTAMENTE con el gate que protege el POST, rol por rol: si divergen, la UI ofrece
        // un alta que termina en 403 o esconde una que el rol sí puede hacer.
        foreach (UserRole::cases() as $role) {
            $u = $this->user($role);
            $request = \Illuminate\Http\Request::create('/');
            $request->setUserResolver(fn () => $u);
            $request->setLaravelSession(app('session.store'));
            $shared = (new \App\Http\Middleware\HandleInertiaRequests)->share($request);

            $this->assertSame(
                $u->can('escribir-nota-clinica'),
                value(data_get($shared, 'auth.can.nota_clinica')),
                "Rol {$role->value}: el flag de UI diverge del gate escribir-nota-clinica."
            );
        }
    }

    public function test_la_rejilla_solo_pide_el_mapa_de_piezas_a_quien_puede_leerlo(): void
    {
        // El panel pide `GET /dental-catalog/teeth` (mapa de la rejilla) solo con `auth.can.nota_clinica`.
        // Ese flag debe coincidir rol por rol con el acceso real a la ruta: si divergen, la rejilla
        // termina en 403 (y el panel en error) o se le esconde a un rol que sí puede verla.
        foreach (UserRole::cases() as $role) {
            $u = $this->user($role);
            $request = \Illuminate\Http\Request::create('/');
            $request->setUserResolver(fn () => $u);
            $request->setLaravelSession(app('session.store'));
            $flag = value(data_get((new \App\Http\Middleware\HandleInertiaRequests)->share($request), 'auth.can.nota_clinica'));

            $status = $this->actingAs($u)->getJson('/dental-catalog/teeth')->status();

            $this->assertSame($flag ? 200 : 403, $status, "Rol {$role->value}: flag de UI y acceso al mapa de piezas divergen.");
        }
    }

    public function test_catalog_code_inexistente_o_inactivo_es_rechazado(): void
    {
        $p = $this->patient();

        $this->actingAs($this->user(UserRole::ADMIN))
            ->postJson("/patients/{$p->id}/odontogram/events", [
                'tooth_fdi' => 21,
                'type' => ToothEventType::PROCEDIMIENTO->value,
                'catalog_code' => 'NO_EXISTE',
                'state' => ToothEventState::PLANIFICADO->value,
            ])->assertJsonValidationErrors('catalog_code');
    }

    public function test_fdi_invalida_se_rechaza_salvo_supernumerario(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Pieza nominal fuera de notación FDI → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 99, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('tooth_fdi');

        // El mismo código como SUPERNUMERARIO sí se admite (usan códigos fuera de rango). Se liga a
        // una vecina nominal, exigida para todo supernumerario (ver test de más abajo).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 99, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 21,
        ])->assertCreated();
    }

    public function test_supernumerario_debe_declarar_su_pieza_vecina(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Supernumerario SIN vecina → 422: sin ancla, su clave de derivación cae al placeholder "?"
        // ("S99>?:*") y dos supernumerarios así del mismo número/superficie colisionarían, borrando
        // uno del odontograma vigente. Es el recíproco de "la vecina solo aplica a supernumerarios".
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 99, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true,
        ])->assertJsonValidationErrors('neighbor_tooth_fdi');

        // El MISMO supernumerario declarando su vecina nominal sí se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 99, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 21,
        ])->assertCreated();

        // Control: una pieza NOMINAL sin vecina se admite (la regla solo aplica a supernumerarios).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();
    }

    public function test_fase_solo_se_acepta_en_partidas_planificadas(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Fase sobre una condición EXISTENTE → 422 (la fase solo secuencia el plan).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'phase' => \App\Enums\TreatmentPhase::URGENCIA->value,
        ])->assertJsonValidationErrors('phase');

        // La MISMA fase sobre un PLANIFICADO sí se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::PLANIFICADO->value,
            'phase' => \App\Enums\TreatmentPhase::URGENCIA->value,
        ])->assertCreated();
    }

    public function test_pieza_vecina_solo_en_supernumerarios_y_debe_ser_fdi_valida(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Vecino en una pieza nominal (no supernumeraria) → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'neighbor_tooth_fdi' => 22,
        ])->assertJsonValidationErrors('neighbor_tooth_fdi');

        // Supernumerario cuyo vecino NO es una pieza FDI nominal válida → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 99, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 99,
        ])->assertJsonValidationErrors('neighbor_tooth_fdi');

        // Supernumerario ligado a una pieza vecina FDI válida → se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 99, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 21,
        ])->assertCreated();
    }

    public function test_supernumerario_no_puede_ser_su_propia_pieza_vecina(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Supernumerario cuya vecina es una pieza FDI VÁLIDA pero idéntica a sí mismo → 422.
        // La FDI 21 pasaría assertValidFdi; lo que se rechaza es el lazo reflexivo (la pieza extra
        // ligada a sí misma), no la notación. Sin esta regla el alta se aceptaría (dato incoherente).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 21,
        ])->assertJsonValidationErrors('neighbor_tooth_fdi');

        // Control: el mismo supernumerario ligado a OTRA pieza nominal válida sí se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'is_supernumerary' => true, 'neighbor_tooth_fdi' => 22,
        ])->assertCreated();
    }

    public function test_tipo_debe_corresponder_al_del_item_del_catalogo(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // CARIES es una CONDICIÓN en el catálogo; declararlo PROCEDIMIENTO es incoherente → 422.
        // La naturaleza la fija el catálogo, no el cliente (mismo principio que el precio).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('type');

        // A la inversa: RESINA es PROCEDIMIENTO; marcarlo CONDICIÓN también se rechaza.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertJsonValidationErrors('type');

        // El tipo que SÍ corresponde al código del catálogo se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();
    }

    public function test_estado_debe_corresponder_a_la_naturaleza_del_tipo(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Una CONDICIÓN es un hallazgo presente: no se "planifica" una caries → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertJsonValidationErrors('state');

        // Tampoco se "completa" una condición: el estado COMPLETADO es de procedimientos → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::COMPLETADO->value,
        ])->assertJsonValidationErrors('state');

        // Un PROCEDIMIENTO es un acto: nunca EXISTENTE (un hallazgo no es un acto) → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('state');

        // Combinaciones coherentes: condición existente y procedimiento planificado se admiten.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 22, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertCreated();
    }

    public function test_superficie_incisal_solo_en_dientes_anteriores(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Superficie INCISAL sobre un MOLAR (16, posición 6 = posterior): anatómicamente imposible,
        // los molares no tienen borde incisal → 422. Se deriva de la sola notación FDI.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 16, 'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // La MISMA superficie incisal sobre un premolar (25, posición 5 = posterior) también → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 25, 'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // Sobre un incisivo central (11, posición 1 = anterior) SÍ se admite: tiene borde incisal.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 11, 'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        // Sobre un canino (13, posición 3 = anterior) también se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 13, 'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        // Una superficie OCLUSAL sobre el mismo molar (16) NO se ve afectada por esta regla → se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 16, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();
    }

    public function test_superficie_oclusal_solo_en_dientes_posteriores(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Superficie OCLUSAL sobre un incisivo central (11, posición 1 = anterior): anatómicamente
        // imposible, los incisivos no tienen cara masticatoria oclusal (muerden con el borde incisal) → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 11, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // La MISMA superficie oclusal sobre un canino (13, posición 3 = anterior) también → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 13, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // Sobre un premolar (25, posición 5 = posterior) SÍ se admite: tiene cara masticatoria oclusal.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 25, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        // Sobre un molar (36, posición 6 = posterior) también se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        // Una superficie INCISAL sobre el mismo incisivo (11) NO se ve afectada por esta regla → se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 11, 'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();
    }

    public function test_superficie_de_mordida_del_supernumerario_sigue_la_anatomia_de_su_vecina(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Un supernumerario va FUERA de notación FDI, pero declara la pieza VECINA nominal a la que se
        // liga y de ella hereda la región anatómica (anterior/posterior). Antes quedaba EXENTO de la
        // coherencia de superficie de mordida y podía chartearse un borde incisal sobre un paramolar o
        // una cara oclusal sobre un mesiodens — hallazgos anatómicamente imposibles. Ahora se deriva de
        // la vecina, igual que en una pieza nominal.

        // Mesiodens (supernumerario ANTERIOR, vecina 11 = incisivo): con superficie OCLUSAL → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 91, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 11,
            'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // El MISMO mesiodens con superficie INCISAL (coherente con su vecina anterior) SÍ se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 91, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 11,
            'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        // Paramolar (supernumerario POSTERIOR, vecina 16 = molar): con superficie INCISAL → 422.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 92, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 16,
            'surface' => \App\Enums\ToothSurface::INCISAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // El MISMO paramolar con superficie OCLUSAL (coherente con su vecina posterior) SÍ se admite.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 92, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 16,
            'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();

        // Superficie NO de mordida (mesial) sobre un supernumerario: la regla anatómica no aplica → se
        // admite con cualquier vecina (aquí posterior). Solo incisal/oclusal se excluyen por anatomía.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 93, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => 16,
            'surface' => \App\Enums\ToothSurface::MESIAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertCreated();
    }

    public function test_la_referencia_de_la_ui_ofrece_exactamente_las_superficies_que_el_alta_acepta(): void
    {
        // Garantía de FUENTE ÚNICA ({@see \App\Enums\ToothSurface::appliesToRegion()}): la regla
        // superficie↔anatomía vivía triplicada (referencia de la UI, alta 422, ORM \LogicException) y
        // ahora las tres delegan en el enum. Este test cruza el CONTRATO de la referencia
        // (`allowed_surfaces` por pieza) con el COMPORTAMIENTO real de `store()`, superficie por
        // superficie, en un anterior (11) y un posterior (16): la UI no puede ofrecer una superficie
        // que el alta rechace (422) ni omitir una que acepte. Si alguien edita una copia y olvida las
        // otras, este test se pone rojo.
        $admin = $this->user(UserRole::ADMIN);

        $teeth = collect($this->actingAs($admin)->getJson('/dental-catalog/teeth')->json('teeth'))->keyBy('fdi');

        foreach ([11, 16] as $fdi) {
            $allowed = $teeth->get($fdi)['allowed_surfaces'];

            foreach (\App\Enums\ToothSurface::cases() as $surface) {
                // Paciente nuevo por caso: el log append-only de un caso no interfiere con el siguiente.
                $p = $this->patient();
                $res = $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
                    // CARIES es una condición NO de pieza completa: aísla la regla anatómica (no dispara
                    // la de superficie↔pieza-completa) para contrastar solo lo que decide `appliesToRegion`.
                    'tooth_fdi' => $fdi, 'surface' => $surface->value,
                    'type' => ToothEventType::CONDICION->value,
                    'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
                ]);

                if (in_array($surface->value, $allowed, true)) {
                    // La referencia la OFRECE → el alta DEBE aceptarla.
                    $res->assertCreated();
                } else {
                    // La referencia NO la ofrece → el alta DEBE rechazarla por anatomía (error en 'surface').
                    $res->assertJsonValidationErrors('surface');
                }
            }
        }
    }

    public function test_supernumerario_acepta_exactamente_las_superficies_que_la_referencia_da_a_su_vecina(): void
    {
        // El alta de la UI ofrece a un supernumerario las `allowed_surfaces` de su pieza VECINA (hereda
        // su anatomía). Este test cruza ese contrato con `store()`: ligado a un anterior (11) y a un
        // posterior (46), la UI no puede ofrecer una superficie que el alta rechace ni omitir una que
        // acepte. El número del supernumerario (99) va fuera de notación a propósito.
        $admin = $this->user(UserRole::ADMIN);

        $teeth = collect($this->actingAs($admin)->getJson('/dental-catalog/teeth')->json('teeth'))->keyBy('fdi');

        foreach ([11, 46] as $neighbor) {
            $allowed = $teeth->get($neighbor)['allowed_surfaces'];

            foreach (\App\Enums\ToothSurface::cases() as $surface) {
                $p = $this->patient();
                $res = $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
                    'tooth_fdi' => 99, 'is_supernumerary' => true, 'neighbor_tooth_fdi' => $neighbor,
                    'surface' => $surface->value, 'type' => ToothEventType::CONDICION->value,
                    'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
                ]);

                if (in_array($surface->value, $allowed, true)) {
                    $res->assertCreated();
                } else {
                    $res->assertJsonValidationErrors('surface');
                }
            }
        }
    }

    public function test_item_de_pieza_completa_no_admite_superficie(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // EXTRACCION es "de pieza completa" en el catálogo (is_whole_tooth): actúa sobre todo el
        // diente. Chartearla con una superficie (aquí OCLUSAL sobre un molar 36 — superficie que la
        // anatomía SÍ permitiría) es incoherente: una pieza extraída no tiene caras que chartear → 422
        // en 'surface'. Aísla la regla nueva (la anatómica no dispara: 36 es posterior y admite oclusal).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertJsonValidationErrors('surface');

        // También aplica a una CONDICIÓN de pieza completa (AUSENTE): un diente ausente no tiene caras.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'AUSENTE', 'state' => ToothEventState::EXISTENTE->value,
        ])->assertJsonValidationErrors('surface');

        // El MISMO ítem de pieza completa SIN superficie sí se admite (así se chartea, sobre todo el diente).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36,
            'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertCreated();

        // Control: un ítem de SUPERFICIE (RESINA, is_whole_tooth=false) con la misma superficie NO se
        // ve afectado por esta regla → se admite. La marca la define el catálogo, no el cliente.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36, 'surface' => \App\Enums\ToothSurface::OCLUSAL->value,
            'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertCreated();
    }

    public function test_cdt_code_se_sella_desde_el_catalogo_ignorando_al_cliente(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // La clínica carga el CDT del ítem en BD (el seeder genérico lo deja null, white-label).
        \App\Models\DentalCatalogItem::where('code', 'RESINA')->update(['cdt_code' => 'D2391']);

        // El cliente intenta adjuntar un CDT arbitrario: debe IGNORARSE y sellarse el del catálogo,
        // igual que el precio y la tasa (la naturaleza/código del servicio la fija el catálogo).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::PLANIFICADO->value,
            'cdt_code' => 'SPOOF9',
        ])->assertCreated();

        $this->assertSame('D2391', ToothEvent::firstWhere('tooth_fdi', 21)->cdt_code);

        // Un ítem sin CDT en el catálogo → el evento queda sin CDT aunque el cliente mande uno.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 22, 'type' => ToothEventType::CONDICION->value,
            'catalog_code' => 'CARIES', 'state' => ToothEventState::EXISTENTE->value,
            'cdt_code' => 'SPOOF9',
        ])->assertCreated();

        $this->assertNull(ToothEvent::firstWhere('tooth_fdi', 22)->cdt_code);
    }

    public function test_is_whole_tooth_se_sella_desde_el_catalogo_ignorando_al_cliente(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // EXTRACCION es de pieza completa en el catálogo (is_whole_tooth=true). El cliente intenta
        // negarlo (is_whole_tooth=false): debe IGNORARSE y sellarse el del catálogo — mismo principio
        // que el CDT/precio (la naturaleza la fija el catálogo, no el cliente).
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::PLANIFICADO->value,
            'is_whole_tooth' => false,
        ])->assertCreated()
            ->assertJsonPath('event.is_whole_tooth', true);

        $this->assertTrue(ToothEvent::firstWhere('catalog_code', 'EXTRACCION')->is_whole_tooth);

        // RESINA es de superficie (is_whole_tooth=false). El cliente intenta marcarla de pieza
        // completa: también se ignora y se sella el false del catálogo.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 21, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'RESINA', 'state' => ToothEventState::PLANIFICADO->value,
            'is_whole_tooth' => true,
        ])->assertCreated()
            ->assertJsonPath('event.is_whole_tooth', false);

        $this->assertFalse(ToothEvent::firstWhere('catalog_code', 'RESINA')->is_whole_tooth);
    }

    public function test_is_whole_tooth_del_evento_es_inmutable_ante_reclasificacion_del_catalogo(): void
    {
        $p = $this->patient();
        $admin = $this->user(UserRole::ADMIN);

        // Alta de una extracción (pieza completa) → el evento snapshotea is_whole_tooth=true.
        $this->actingAs($admin)->postJson("/patients/{$p->id}/odontogram/events", [
            'tooth_fdi' => 36, 'type' => ToothEventType::PROCEDIMIENTO->value,
            'catalog_code' => 'EXTRACCION', 'state' => ToothEventState::PLANIFICADO->value,
        ])->assertCreated();

        // La clínica RECLASIFICA el ítem del catálogo después (ya no lo trata como pieza completa).
        \App\Models\DentalCatalogItem::where('code', 'EXTRACCION')->update(['is_whole_tooth' => false]);

        // El evento HISTÓRICO conserva su naturaleza (NOM-004: no se reinterpreta el pasado). La
        // lectura del odontograma lo sirve tal como se selló, sin re-consultar el catálogo mutado.
        $this->assertTrue(ToothEvent::firstWhere('catalog_code', 'EXTRACCION')->fresh()->is_whole_tooth);

        $this->actingAs($admin)->getJson("/patients/{$p->id}/odontogram")
            ->assertOk()
            ->assertJsonPath('current.0.is_whole_tooth', true);
    }

    public function test_no_hay_ruta_de_edicion_ni_borrado_append_only(): void
    {
        // El odontograma es inmutable (NOM-004): corregir = agregar un evento. No debe existir
        // superficie de update/delete sobre los eventos.
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('odontogram.events.update'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('odontogram.events.destroy'));
    }
}
