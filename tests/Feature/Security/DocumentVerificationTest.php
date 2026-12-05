<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Portal público de verificación de integridad del folio.
 *
 * Cubre el contrato:
 *  - un folio de un documento sellado se verifica como auténtico (sin sesión),
 *  - la verificación NO expone PHI (paciente/hallazgos),
 *  - un folio inexistente o un sello manipulado devuelven la MISMA respuesta neutra (404),
 *  - el formulario se sirve sin folio,
 *  - un folio con formato inválido no lanza consulta y responde neutro.
 */
class DocumentVerificationTest extends TestCase
{
    use RefreshDatabase;

    /** Sella una interpretación aprobada y devuelve [seal, interpretation]. */
    private function sealedInterpretation(): array
    {
        $modality = Modality::create(['name' => 'Dental']);
        $studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Radiografía periapical']);
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $payer = Payer::create(['name' => 'Particular '.fake()->unique()->numberBetween(1, 9999)]);
        $patient = Patient::create([
            'first_name' => 'Pía',
            'paternal_last_name' => 'Hernández',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
        $interpretation = Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $studyType->id,
            'text' => 'Sin hallazgos patológicos en la pieza evaluada.',
            'is_current' => true,
            'version' => 1,
            'status' => 11,
            'approved_at' => now(),
        ]);

        $signer = User::factory()->create(['name' => 'Dra. Ana Solís', 'professional_id' => '1234567', 'active' => true, 'role' => UserRole::MEDICO]);
        $this->actingAs($signer); // seal() usa Auth::id() para signed_by

        $seal = app(DocumentSealService::class)->seal($interpretation, $interpretation->only(['id', 'text', 'status']));

        auth()->logout(); // el portal de verificación es público

        return [$seal, $interpretation, $signer];
    }

    /** El folio impreso es el prefijo de 16 caracteres del seal_hash, en mayúsculas. */
    private function folioFrom(string $sealHash): string
    {
        return strtoupper(substr($sealHash, 0, 16));
    }

    public function test_folio_de_documento_sellado_se_verifica_como_autentico(): void
    {
        [$seal, , $signer] = $this->sealedInterpretation();

        $this->get('/verificar/'.$this->folioFrom($seal->seal_hash))
            ->assertOk()
            ->assertSee('Documento auténtico', false)
            ->assertSee('Hoja de Interpretación', false)
            ->assertSee($signer->name, false)
            ->assertSee($signer->professional_id, false);
    }

    public function test_la_verificacion_no_expone_phi(): void
    {
        [$seal] = $this->sealedInterpretation();

        $this->get('/verificar/'.$this->folioFrom($seal->seal_hash))
            ->assertOk()
            ->assertDontSee('Sin hallazgos', false);
    }

    public function test_folio_inexistente_devuelve_respuesta_neutra_404(): void
    {
        $this->get('/verificar/ABCDEF0123456789')
            ->assertNotFound()
            ->assertSee('No verificable', false)
            ->assertDontSee('Documento auténtico', false);
    }

    public function test_sello_manipulado_no_se_declara_autentico(): void
    {
        [$seal] = $this->sealedInterpretation();

        // Se altera el contenido sellado sin recalcular seal_hash: la cadena deja de cuadrar.
        $seal->forceFill(['content_hash' => str_repeat('0', 64)])->save();

        $this->get('/verificar/'.$this->folioFrom($seal->seal_hash))
            ->assertNotFound()
            ->assertSee('No verificable', false);
    }

    public function test_sin_folio_muestra_el_formulario(): void
    {
        $this->get('/verificar')
            ->assertOk()
            ->assertSee('Verificar un documento', false)
            ->assertSee('Folio de integridad', false);
    }

    public function test_folio_con_formato_no_hexadecimal_es_neutro(): void
    {
        // 'ZZZZZZZZ' pasa el where alfanumérico de la ruta pero no es hex → respuesta neutra.
        $this->get('/verificar/ZZZZZZZZ')
            ->assertNotFound()
            ->assertSee('No verificable', false);
    }
}
