<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DocumentSeal;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Impresos financieros: el Estado de Cuenta (patient-statement) que
 * el paciente recibe FÍSICAMENTE debe portar un folio de integridad VERIFICABLE por un
 * tercero —derivado server-side del `seal_hash` real + QR escaneable a /verificar— y NO
 * el "Paciente #id" adivinable de @section('doc_folio').
 *
 * A diferencia del recibo (respaldado por una fila Payment), el estado de cuenta es un
 * SNAPSHOT derivado: se sella el ancla `Patient` con la foto financiera del corte.
 *
 * Contrato cubierto:
 *  - al imprimir, el snapshot queda sellado y el impreso lleva folio + QR + /verificar;
 *  - el folio impreso NO es el id secuencial adivinable del paciente, sino el del seal_hash;
 *  - ese folio resuelve en el verificador público /verificar (DOC_LABELS[Patient]);
 *  - idempotencia POR CONTENIDO: reimprimir el MISMO snapshot NO crea folios nuevos,
 *    pero un snapshot distinto (nuevo cargo) SÍ acuña un folio nuevo.
 */
class PatientStatementFolioTest extends TestCase
{
    use RefreshDatabase;

    /** Cajero/recepción con capacidad ver-pacientes (PatientPolicy::view). */
    private function actor(): User
    {
        $user = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true]);
        $this->actingAs($user);

        return $user;
    }

    /** Paciente con un cargo (StudyCost) → estado de cuenta con snapshot no vacío. */
    private function patientWithCharge(): Patient
    {
        $branch = Branch::create(['name' => 'Sucursal Centro']);
        $payer = Payer::create(['name' => 'Particular']);
        $patient = Patient::create([
            'first_name' => 'Ana',
            'paternal_last_name' => 'López',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
        $modality = Modality::create(['name' => 'Dental']);
        $studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Radiografía periapical']);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
        StudyCost::create([
            'study_id' => $study->id,
            'study_type_id' => $studyType->id,
            'price' => 500.00,
        ]);

        return $patient;
    }

    public function test_el_estado_de_cuenta_sella_el_snapshot_e_imprime_folio_y_qr_verificables(): void
    {
        $this->actor();
        $patient = $this->patientWithCharge();

        $resp = $this->get("/patients/{$patient->id}/statement");
        $resp->assertOk();

        $seal = DocumentSeal::where('sealable_type', Patient::class)
            ->where('sealable_id', $patient->id)
            ->first();
        $this->assertNotNull($seal, 'El estado de cuenta debe sellar el snapshot del paciente.');

        $folio = DocumentSealService::folioFor($seal->seal_hash);

        $resp->assertSee('Folio de integridad: '.$folio, false);
        $resp->assertSee('data:image/svg+xml;base64,', false);
        $resp->assertSee('/verificar', false);

        // El folio de integridad NO es el id secuencial adivinable del paciente.
        $this->assertNotSame((string) $patient->id, $folio);
    }

    public function test_el_folio_del_estado_de_cuenta_resuelve_en_el_verificador_publico(): void
    {
        $this->actor();
        $patient = $this->patientWithCharge();

        $this->get("/patients/{$patient->id}/statement")->assertOk();

        $seal = DocumentSeal::where('sealable_type', Patient::class)
            ->where('sealable_id', $patient->id)
            ->firstOrFail();
        $folio = DocumentSealService::folioFor($seal->seal_hash);

        // El verificador es público (sin sesión) y reconoce el tipo Patient (estado de cuenta).
        auth()->logout();
        $this->get('/verificar/'.$folio)
            ->assertOk()
            ->assertSee('Estado de cuenta', false); // DOC_LABELS[Patient]
    }

    public function test_reimprimir_el_mismo_snapshot_no_genera_folios_distintos(): void
    {
        $this->actor();
        $patient = $this->patientWithCharge();

        $this->get("/patients/{$patient->id}/statement")->assertOk();
        $this->get("/patients/{$patient->id}/statement")->assertOk();

        // Idempotencia por contenido: sin cambios financieros, un solo sello.
        $this->assertSame(
            1,
            DocumentSeal::where('sealable_type', Patient::class)
                ->where('sealable_id', $patient->id)
                ->count()
        );
    }

    public function test_un_snapshot_distinto_acuna_un_folio_nuevo(): void
    {
        $this->actor();
        $patient = $this->patientWithCharge();

        $this->get("/patients/{$patient->id}/statement")->assertOk();
        $primerFolio = DocumentSealService::folioFor(
            DocumentSeal::where('sealable_type', Patient::class)
                ->where('sealable_id', $patient->id)
                ->latest('id')->value('seal_hash')
        );

        // Cambia la foto financiera: nuevo cargo en un nuevo estudio.
        $study = $patient->studies()->first();
        StudyCost::create([
            'study_id' => $study->id,
            'study_type_id' => $study->costs()->value('study_type_id'),
            'price' => 250.00,
        ]);

        $this->get("/patients/{$patient->id}/statement")->assertOk();

        $sellos = DocumentSeal::where('sealable_type', Patient::class)
            ->where('sealable_id', $patient->id)
            ->count();
        $this->assertSame(2, $sellos, 'Un snapshot financiero distinto debe acuñar un folio nuevo.');

        $ultimoFolio = DocumentSealService::folioFor(
            DocumentSeal::where('sealable_type', Patient::class)
                ->where('sealable_id', $patient->id)
                ->latest('id')->value('seal_hash')
        );
        $this->assertNotSame($primerFolio, $ultimoFolio);
    }
}
