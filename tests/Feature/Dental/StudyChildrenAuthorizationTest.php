<?php

namespace Tests\Feature\Dental;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ClinicalPhoto;
use App\Models\Implant;
use App\Models\PathologyStudy;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * IDOR de PHI en los hijos del procedimiento (fotos clínicas, implantes, histopatología):
 * lectura y escritura consultan StudyPolicy (unidad / médico asignado), no solo el gate de
 * rol de la ruta. ADMINISTRATIVO pasa ver-interpretaciones + editar + eliminar, así el 403
 * solo puede venir de la policy. Demo sin PHI: paciente ficticio, imagen falsa.
 */
class StudyChildrenAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function user(?int $branchId): User
    {
        return User::factory()->create(['role' => UserRole::ADMINISTRATIVO, 'active' => true, 'branch_id' => $branchId]);
    }

    /** @return array{Study, ClinicalPhoto, Implant, PathologyStudy} */
    private function fixture(): array
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $branch = Branch::create(['name' => 'Unidad Demo']);
        $payer = Payer::create(['name' => 'Particular Demo']);
        $patient = Patient::create([
            'first_name' => 'Demo',
            'paternal_last_name' => 'Ficticio',
            'birth_date' => '1990-01-01',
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
        Storage::disk(config('filesystems.uploads_disk'))->put("photos/{$study->id}/demo.jpg", 'demo');
        $photo = $study->photos()->create(['patient_id' => $patient->id, 'path' => "photos/{$study->id}/demo.jpg"]);
        $implant = $study->implants()->create(['patient_id' => $patient->id, 'description' => 'Implante demo']);
        $pathology = $study->pathologyStudies()->create(['patient_id' => $patient->id, 'specimen' => 'Demo']);

        return [$study, $photo, $implant, $pathology];
    }

    /** [método, ruta]; {s} = estudio, {f} = foto, {i} = implante, {p} = histopatología. */
    private function routes(): array
    {
        return [
            ['getJson', '/studies/{s}/photos'],
            ['post', '/studies/{s}/photos'],
            ['get', '/photos/{f}/file'],
            ['delete', '/photos/{f}'],
            ['getJson', '/studies/{s}/implants'],
            ['post', '/studies/{s}/implants'],
            ['delete', '/implants/{i}'],
            ['post', '/studies/{s}/pathology'],
            ['post', '/pathology/{p}/status'],
            ['delete', '/pathology/{p}'],
        ];
    }

    private function uri(string $uri, Study $s, ClinicalPhoto $f, Implant $i, PathologyStudy $p): string
    {
        return strtr($uri, ['{s}' => $s->id, '{f}' => $f->id, '{i}' => $i->id, '{p}' => $p->id]);
    }

    public function test_otra_unidad_no_lee_ni_escribe_fotos_implantes_ni_histopatologia(): void
    {
        [$study, $photo, $implant, $pathology] = $this->fixture();
        $otra = Branch::create(['name' => 'Otra Unidad']);
        $ajeno = $this->user($otra->id);

        foreach ($this->routes() as [$method, $uri]) {
            $this->actingAs($ajeno)
                ->{$method}($this->uri($uri, $study, $photo, $implant, $pathology), [])
                ->assertForbidden();
        }

        // Nada se borró ni cambió, y la foto no se sirvió (sin bitácora de consulta).
        $this->assertSame(1, ClinicalPhoto::count());
        $this->assertSame(1, Implant::count());
        $this->assertSame('solicitado', $pathology->fresh()->status);
        $this->assertDatabaseMissing('audit_log', ['action' => 'CLINICAL_PHOTO_VIEW']);
    }

    public function test_la_misma_unidad_sigue_pasando_la_policy(): void
    {
        [$study, $photo, $implant, $pathology] = $this->fixture();
        $propio = $this->user($study->branch_id);

        foreach ($this->routes() as [$method, $uri]) {
            $status = $this->actingAs($propio)
                ->{$method}($this->uri($uri, $study, $photo, $implant, $pathology), [])
                ->getStatusCode();
            // Payload vacío: 200/302 (éxito o validación); nunca 403 por la policy ni 500.
            $this->assertNotSame(403, $status, "{$method} {$uri}");
            $this->assertLessThan(500, $status, "{$method} {$uri}");
        }

        // Los borrados por ID del hijo sí surtieron efecto (la solicitud de histopatología
        // admite payload vacío, así que el alta del bucle deja una nueva: se verifica la original).
        $this->assertSame(0, ClinicalPhoto::count());
        $this->assertSame(0, Implant::count());
        $this->assertModelMissing($pathology);
    }
}
