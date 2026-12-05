<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\ClinicalNote;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * El folio de integridad + URL de verificación debe imprimirse
 * en TODOS los tipos de documento sellado que el verificador público soporta, no solo
 * en la Hoja de Interpretación. El impreso lo emite el partial `print.partials.integrity-folio`
 * a partir del `seal_hash` que resuelve `DocumentSealService::hashFor(...)`.
 *
 * Contrato cubierto:
 *  - `hashFor` devuelve el último seal_hash del documento (o null si no tiene sello),
 *  - `hashesFor` mapea id => seal_hash para una colección en una sola consulta,
 *  - el partial imprime folio + URL solo cuando hay sello (documento no sellado = sin folio),
 *  - COHERENCIA: el folio que imprime el partial es exactamente el que acepta /verificar.
 */
class IntegrityFolioPrintTest extends TestCase
{
    use RefreshDatabase;

    /** Sella una nota clínica finalizada y devuelve [seal, note, signer]. */
    private function sealedClinicalNote(): array
    {
        $patient = Patient::create([
            'first_name' => 'Rosa',
            'paternal_last_name' => 'Márquez',
            'maternal_last_name' => 'León',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '5550000001',
        ]);

        $note = ClinicalNote::create([
            'patient_id' => $patient->id,
            'type' => 'evolucion',
            'content' => 'Evolución sin complicaciones.',
            'note_group' => 1,
            'is_current' => true,
            'version' => 1,
            'finalized_at' => now(),
        ]);

        $signer = User::factory()->create([
            'name' => 'Dra. Lucía Peña',
            'professional_id' => '7654321',
            'active' => true,
            'role' => UserRole::MEDICO,
        ]);
        $this->actingAs($signer); // seal() usa Auth::id() para signed_by

        $seal = app(DocumentSealService::class)->seal($note, $note->only(['id', 'content', 'version']));

        auth()->logout(); // el portal de verificación es público

        return [$seal, $note, $signer];
    }

    /** El folio impreso es el prefijo de 16 caracteres del seal_hash, en mayúsculas. */
    private function folioFrom(string $sealHash): string
    {
        return strtoupper(substr($sealHash, 0, 16));
    }

    public function test_hashfor_devuelve_el_ultimo_seal_hash_y_null_sin_sello(): void
    {
        [$seal, $note] = $this->sealedClinicalNote();

        $this->assertSame($seal->seal_hash, app(DocumentSealService::class)->hashFor($note));

        $sinSello = ClinicalNote::create([
            'patient_id' => $note->patient_id,
            'type' => 'evolucion',
            'content' => 'Borrador.',
            'note_group' => 2,
            'is_current' => true,
            'version' => 1,
        ]);
        $this->assertNull(app(DocumentSealService::class)->hashFor($sinSello));
    }

    public function test_hashesfor_mapea_id_a_seal_hash_en_una_consulta(): void
    {
        [$seal, $note] = $this->sealedClinicalNote();

        $map = app(DocumentSealService::class)->hashesFor(ClinicalNote::class, [$note->id, 999999]);

        $this->assertSame($seal->seal_hash, $map[$note->id]);
        $this->assertArrayNotHasKey(999999, $map);
    }

    public function test_el_partial_imprime_folio_y_url_solo_cuando_hay_sello(): void
    {
        [$seal] = $this->sealedClinicalNote();

        $conSello = View::make('print.partials.integrity-folio', ['sealHash' => $seal->seal_hash])->render();
        $this->assertStringContainsString('Folio de integridad: '.$this->folioFrom($seal->seal_hash), $conSello);
        $this->assertStringContainsString('/verificar', $conSello);

        $sinSello = View::make('print.partials.integrity-folio', ['sealHash' => null])->render();
        $this->assertStringNotContainsString('Folio de integridad', $sinSello);
    }

    public function test_el_partial_incluye_un_qr_escaneable_solo_cuando_hay_sello(): void
    {
        [$seal] = $this->sealedClinicalNote();

        // El folio debe ser ESCANEABLE, no solo tecleable. El partial embebe
        // un QR SVG (data URI) generado server-side desde el seal_hash real.
        $conSello = View::make('print.partials.integrity-folio', ['sealHash' => $seal->seal_hash])->render();
        $this->assertStringContainsString('data:image/svg+xml;base64,', $conSello);
        $this->assertStringContainsString('<img', $conSello);

        // Documento sin sello: ni folio ni QR (mismo criterio que el texto).
        $sinSello = View::make('print.partials.integrity-folio', ['sealHash' => null])->render();
        $this->assertStringNotContainsString('data:image/svg+xml;base64,', $sinSello);
    }

    public function test_el_qr_se_deriva_del_seal_hash_y_apunta_al_folio_verificable(): void
    {
        [$seal, , $signer] = $this->sealedClinicalNote();

        // El QR se genera server-side desde el seal_hash (no un id adivinable); su
        // contenido es la URL /verificar/{folio} con el MISMO folio que imprime el texto.
        $dataUri = DocumentSealService::folioQrDataUri($seal->seal_hash);
        $this->assertNotNull($dataUri);

        // El SVG decodificado es un QR válido (bacon-qr-code emite <svg>).
        $svg = base64_decode(substr($dataUri, strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('<svg', $svg);

        // El folio que codifica el QR es exactamente el que acepta /verificar → resuelve.
        $folio = DocumentSealService::folioFor($seal->seal_hash);
        $this->get('/verificar/'.$folio)
            ->assertOk()
            ->assertSee('Nota clínica', false)
            ->assertSee($signer->name, false);

        // Sin sello no hay QR (mismo criterio que el folio de texto).
        $this->assertNull(DocumentSealService::folioQrDataUri(null));
    }

    public function test_el_folio_impreso_es_aceptado_por_el_verificador_publico(): void
    {
        [$seal, , $signer] = $this->sealedClinicalNote();

        $partial = View::make('print.partials.integrity-folio', ['sealHash' => $seal->seal_hash])->render();
        // Extrae el folio tal como quedó impreso en el documento.
        preg_match('/Folio de integridad: ([A-F0-9]+)/', $partial, $m);
        $folioImpreso = $m[1] ?? '';

        $this->assertSame($this->folioFrom($seal->seal_hash), $folioImpreso);

        $this->get('/verificar/'.$folioImpreso)
            ->assertOk()
            ->assertSee('Nota clínica', false)   // DOC_LABELS[ClinicalNote]
            ->assertSee($signer->name, false);
    }
}
