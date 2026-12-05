<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClientTraces;
use Tests\TestCase;

/**
 * Marca blanca en la plantilla legal sembrada (aviso de privacidad, términos y condiciones,
 * liberación de responsabilidad y carta de derechos): NUNCA lleva el nombre de un cliente concreto.
 * La identidad del responsable sale de la marca configurable (config/branding.php), la misma fuente
 * que usan la interfaz, los impresos y los correos.
 *
 * Contrato cubierto:
 *  - al sembrar los textos por omisión, ninguno contiene un rastro de clientes reales (huellas de
 *    Tests\Support\ClientTraces, sin la lista en claro),
 *  - el contenido SÍ refleja el nombre de marca configurado (cambia por instalación sin tocar código),
 *  - el aviso de privacidad se siembra como TEXTO DE EJEMPLO: no cita artículos de una ley abrogada y
 *    avisa que, si la clínica usa IA de terceros, el aviso debe describir ese tratamiento.
 */
class LegalDocumentWhiteLabelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::ADMIN, 'active' => true]);
    }

    /** El ADMIN entra al editor de documentos legales y dispara la siembra de los defaults. */
    private function seedDefaults(): void
    {
        $this->actingAs($this->admin())
            ->get('/documentoslegales')
            ->assertOk();
    }

    public function test_la_plantilla_sembrada_no_lleva_rastros_de_clientes(): void
    {
        config(['branding.name' => 'Clínica Dental Demo']);

        $this->seedDefaults();

        foreach (LegalDocument::all() as $doc) {
            $this->assertSame([], ClientTraces::find($doc->title."\n".$doc->content), "[{$doc->code}] rastro de cliente en la plantilla");
        }
        $this->assertGreaterThanOrEqual(2, LegalDocument::count());
    }

    public function test_la_plantilla_sembrada_refleja_la_marca_configurada(): void
    {
        config(['branding.name' => 'Clínica Dental Demo']);

        $this->seedDefaults();

        $privacy = LegalDocument::where('code', 'privacy_notice')->firstOrFail();
        $terms = LegalDocument::where('code', 'terms_conditions')->firstOrFail();

        // La identidad del responsable en la plantilla sale de la marca configurable.
        $this->assertStringContainsString('Clínica Dental Demo', $privacy->content);
        $this->assertStringContainsString('Clínica Dental Demo', $terms->content);
        // Referencia posterior neutra de marca.
        $this->assertStringContainsString('el "Responsable"', $privacy->content);
    }

    public function test_una_segunda_marca_produce_una_plantilla_distinta_sin_tocar_codigo(): void
    {
        // Marca blanca real: la MISMA base de código sirve a dos clínicas con nombres distintos.
        config(['branding.name' => 'Odontología del Valle']);

        $this->seedDefaults();

        $privacy = LegalDocument::where('code', 'privacy_notice')->firstOrFail();
        $this->assertStringContainsString('Odontología del Valle', $privacy->content);
        $this->assertStringNotContainsString('Clínica Dental Demo', $privacy->content);
    }

    public function test_el_aviso_de_privacidad_es_un_ejemplo_sin_articulado_abrogado(): void
    {
        config(['branding.name' => 'Clínica Dental Demo']);

        $this->seedDefaults();

        $privacy = LegalDocument::where('code', 'privacy_notice')->firstOrFail();
        $this->assertStringStartsWith('Texto de ejemplo:', $privacy->content);
        $this->assertStringNotContainsString('artículo 37', $privacy->content);
        $this->assertStringNotContainsString('su Reglamento', $privacy->content);
        $this->assertStringContainsString('INTELIGENCIA ARTIFICIAL', $privacy->content);
    }
}
