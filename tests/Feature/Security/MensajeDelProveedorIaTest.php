<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * EL NAVEGADOR NO RECIBE EL MENSAJE DEL PROVEEDOR DE IA.
 *
 * El Residente devolvía al navegador el texto de la excepción del proveedor («No se pudo contactar a Gemini:
 * cURL error…», «Gemini respondió 503.») y la captura por foto lo mandaba en `detail`: nombres de host,
 * estados y mensajes internos que no le sirven a quien usa la pantalla. Ahora el detalle va al registro del
 * servidor y al navegador, un mensaje genérico. Datos ficticios.
 */
class MensajeDelProveedorIaTest extends TestCase
{
    use RefreshDatabase;

    private const DETALLE = 'cURL error 6: Could not resolve host: proveedor-interno.prueba';

    /** @var list<string> */
    private array $registro = [];

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('residente_ia_enabled', true);
        $this->seed(AiModelsSeeder::class);
        config([
            'services.gemini.api_key' => 'clave-de-prueba',
            'services.gemini.base_url' => 'https://gemini.invalid/v1beta',
        ]);
        $this->mock(AiCreditService::class, function ($m) {
            $m->shouldReceive('hasBalance')->andReturnTrue();
            $m->shouldReceive('chargeUsage')->andReturn(new AiUsageLog);
            $m->shouldReceive('balance')->andReturn(100.0);
        });
        Log::listen(function ($event) {
            $this->registro[] = json_encode([$event->message, $event->context], JSON_UNESCAPED_UNICODE);
        });
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
    }

    private function estudioAsignado(User $medico): Study
    {
        $patient = Patient::create([
            'first_name' => 'Demo', 'paternal_last_name' => 'Ficticio', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'MUNICIPIO DEMO', 'state' => 'ESTADO DEMO', 'phone_primary' => '5550000000',
        ]);

        return Study::create([
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id,
            'payer_id' => Payer::create(['name' => 'Particular Demo'])->id,
            'study_date' => now(), 'radiologist_id' => $medico->id,
        ]);
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $this->branch->id]);
    }

    private function assertSoloMensajeGenerico(TestResponse $res, int $status, string $generico): void
    {
        $res->assertStatus($status)->assertExactJson(['error' => $generico]);
        $this->assertStringNotContainsString('proveedor-interno', (string) $res->getContent());
        $this->assertStringNotContainsString('Gemini', (string) $res->getContent());
    }

    private function assertDetalleEnElRegistro(string $fragmento): void
    {
        $this->assertNotEmpty(array_filter($this->registro, fn ($linea) => str_contains($linea, $fragmento)),
            'El detalle del proveedor queda en el registro del servidor.');
    }

    public function test_el_residente_no_devuelve_el_detalle_de_una_falla_de_red(): void
    {
        Http::fake(fn () => throw new ConnectionException(self::DETALLE));
        $medico = $this->user(UserRole::MEDICO);

        $res = $this->actingAs($medico)->postJson('/interpretations/resident-chat', [
            'study_id' => $this->estudioAsignado($medico)->id, 'message' => '¿Tiene procedimientos previos?',
        ]);

        $this->assertSoloMensajeGenerico($res, 502, 'El Residente no pudo responder. Intenta de nuevo.');
        $this->assertDetalleEnElRegistro('proveedor-interno');
    }

    public function test_el_residente_no_devuelve_el_estado_http_del_proveedor(): void
    {
        Http::fake(['*' => Http::response('caído', 503)]);
        $medico = $this->user(UserRole::MEDICO);

        $res = $this->actingAs($medico)->postJson('/interpretations/resident-chat', [
            'study_id' => $this->estudioAsignado($medico)->id, 'message' => '¿Tiene procedimientos previos?',
        ]);

        $this->assertSoloMensajeGenerico($res, 502, 'El Residente no pudo responder. Intenta de nuevo.');
        $this->assertStringNotContainsString('503', (string) $res->getContent());
        $this->assertDetalleEnElRegistro('503');
    }

    public function test_la_captura_desde_identificacion_no_devuelve_el_detalle(): void
    {
        Http::fake(fn () => throw new ConnectionException(self::DETALLE));

        $res = $this->actingAs($this->user(UserRole::RECEPCION))->post('/patients/scan-id', [
            'image' => UploadedFile::fake()->image('identificacion.jpg', 64, 40),
        ], ['Accept' => 'application/json']);

        $this->assertSoloMensajeGenerico($res, 422, 'No se pudo leer la identificación. Intenta con una foto más clara.');
        $this->assertDetalleEnElRegistro('proveedor-interno');
    }
}
