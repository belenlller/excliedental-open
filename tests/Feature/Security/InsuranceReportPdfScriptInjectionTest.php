<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\InsuranceReportService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * Inyección de código Python en `InsuranceReportService::fillPdf()`. Los valores de `fields` llegan del
 * cliente (`InsuranceReportController::generate` valida `fields` solo como `required|array`) y
 * los redacta la IA a partir de un audio. Antes se pegaban dentro del código fuente del script
 * (`json.loads('''{json}''')`): con un `'''` en un valor se cerraba el literal y el servidor ejecutaba
 * lo que viniera después. Una comilla doble o un salto de línea también rompían el JSON, y el PDF no salía.
 *
 * El test corre el script REAL con el `python3` del equipo. En lugar de pypdf y reportlab usa un
 * sustituto mínimo que solo anota lo que recibe (no hay que instalar nada). Así comprueba cuatro cosas:
 * que el payload no se ejecuta, que los valores llegan íntegros, que el código no contiene datos y que
 * los temporales (el de valores lleva datos del paciente) se borran aunque python3 falle.
 * Valores demo, sin PHI.
 */
class InsuranceReportPdfScriptInjectionTest extends TestCase
{
    private string $sandbox;

    private string $marker;

    /** @var list<string> fuente de cada script que se mandó a python3 */
    private array $scripts = [];

    /** @var list<array{script: string, values: ?string, values_json: string}> temporales vistos mientras corría python3 */
    private array $tempFiles = [];

    /** Si es true, el proceso falso responde como si python3 hubiera fallado (exit 1). */
    private bool $pythonFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        if ((new ExecutableFinder)->find('python3') === null) {
            $this->markTestSkipped('python3 no está disponible en este equipo.');
        }

        // Plantillas ficticias (el repositorio no trae formatos de aseguradoras).
        config(['services.insurance_templates.path' => base_path('tests/Fixtures/insurance-templates')]);

        $this->sandbox = sys_get_temp_dir().'/fillpdf_test_'.bin2hex(random_bytes(6));
        $this->marker = $this->sandbox.'/rce_ejecutado';
        $this->writePythonStubs($this->sandbox.'/stubs');

        // El script real corre con python3, pero pypdf y reportlab son el sustituto de abajo (PYTHONPATH).
        Process::fake(function (PendingProcess $process) {
            $command = $process->command;
            $this->scripts[] = (string) file_get_contents($command[1]);
            // Sin la corrección no hay JSON de valores en argv: se anota null para que fallen las aserciones, no el fake.
            $valuesPath = $command[4] ?? null;
            $this->tempFiles[] = [
                'script' => $command[1],
                'values' => $valuesPath,
                'values_json' => $valuesPath !== null && is_file($valuesPath) ? (string) file_get_contents($valuesPath) : '',
            ];

            if ($this->pythonFails) {
                return Process::result('', 'Traceback: fallo simulado de python3', 1);
            }

            $real = new SymfonyProcess($command, null, [
                'PYTHONPATH' => $this->sandbox.'/stubs',
                'RCE_MARKER' => $this->marker,
            ]);
            $real->run();

            return Process::result($real->getOutput(), $real->getErrorOutput(), $real->getExitCode());
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox) && is_dir($this->sandbox)) {
            (new Filesystem)->deleteDirectory($this->sandbox);
        }

        parent::tearDown();
    }

    /** Ejemplo-A es AcroForm (pypdf llena los campos). Ejemplo-D es overlay (reportlab dibuja encima). */
    public static function plantillas(): array
    {
        return [
            'acroform' => ['Ejemplo-A', ['Apellido paterno', 'Nombres']],
            'overlay' => ['Ejemplo-D', ['tratamiento', 'paciente_nombre_completo']],
        ];
    }

    #[DataProvider('plantillas')]
    public function test_un_valor_con_triple_comilla_no_ejecuta_codigo(string $key, array $campos): void
    {
        // Cierra el literal ''' del código anterior, ejecuta open(...).close() (devuelve None) y reabre el literal:
        // el JSON resultante sigue siendo válido, así que antes el ataque pasaba sin dejar error.
        $payload = "x''' + str(open(__import__('os').environ['RCE_MARKER'],'w').close()) + '''";
        $values = [$campos[0] => $payload, $campos[1] => 'Valor normal'];

        $written = $this->fill($key, $values);

        $this->assertFileDoesNotExist($this->marker, 'El servidor ejecutó código Python que venía dentro de un valor del formulario.');
        $this->assertReceived($key, $values, $written);
        $this->assertStringNotContainsString('RCE_MARKER', $this->scripts[0]);
    }

    #[DataProvider('plantillas')]
    public function test_texto_clinico_con_comillas_y_saltos_de_linea_llega_intacto(string $key, array $campos): void
    {
        // Texto clínico normal: varias líneas, comillas dobles, barra invertida, apóstrofo y acentos.
        $values = [$campos[1] => "Línea 1: dolor \"punzante\"\nLínea 2: ruta C:\\demo y d'Ángelo"];

        $written = $this->fill($key, $values);

        $this->assertReceived($key, $values, $written);
        $this->assertStringNotContainsString('punzante', $this->scripts[0]);
    }

    public function test_el_codigo_del_script_no_cambia_con_los_valores(): void
    {
        $service = app(InsuranceReportService::class);

        $a = $service->fillPdf('Ejemplo-A', ['Nombres' => 'Uno'], 999002);
        $b = $service->fillPdf('Ejemplo-A', ['Nombres' => "Dos'''\"\n", 'Apellido paterno' => 'Tres'], 999003);

        @unlink(storage_path('app/private/informes/'.$a));
        @unlink(storage_path('app/private/informes/'.$b));

        $this->assertCount(2, $this->scripts);
        $this->assertSame($this->scripts[0], $this->scripts[1], 'Los datos se están metiendo en el código Python.');
    }

    public function test_los_temporales_se_borran_al_terminar(): void
    {
        $values = ['Nombres' => 'Demo Uno', 'Apellido paterno' => 'Demo Dos'];

        $this->fill('Ejemplo-A', $values);

        $this->assertCount(1, $this->tempFiles);
        $this->assertNotNull($this->tempFiles[0]['values'], 'python3 no recibió la ruta del JSON de valores por argv.');
        // Mientras corría python3, los valores estaban en el archivo aparte (y no en el script).
        $this->assertSame($values, json_decode($this->tempFiles[0]['values_json'], true));
        $this->assertFileDoesNotExist($this->tempFiles[0]['values'], 'El JSON de valores (datos del paciente) quedó en el disco.');
        $this->assertFileDoesNotExist($this->tempFiles[0]['script']);
    }

    #[DataProvider('plantillas')]
    public function test_los_temporales_se_borran_aunque_python_falle(string $key, array $campos): void
    {
        $this->pythonFails = true;

        try {
            app(InsuranceReportService::class)->fillPdf($key, [$campos[0] => 'Demo'], 999004);
            $this->fail('fillPdf() debió lanzar AiProviderException al fallar python3.');
        } catch (AiProviderException $e) {
            $this->assertStringContainsString('No se pudo generar el PDF', $e->getMessage());
        }

        $this->assertCount(1, $this->tempFiles);
        $this->assertNotNull($this->tempFiles[0]['values'], 'python3 no recibió la ruta del JSON de valores por argv.');
        $this->assertFileDoesNotExist($this->tempFiles[0]['values'], 'El JSON de valores (datos del paciente) quedó en el disco tras el fallo.');
        $this->assertFileDoesNotExist($this->tempFiles[0]['script']);
    }

    /**
     * La clave de la plantilla llega del navegador y arma rutas de archivo: una clave que sale de la
     * carpeta de plantillas (o una que no existe) se rechaza antes de tocar el disco o python3.
     */
    public function test_una_clave_de_plantilla_fuera_de_la_carpeta_se_rechaza_sin_ejecutar_nada(): void
    {
        $service = app(InsuranceReportService::class);

        $claves = [
            '../Ejemplo-A',
            '../../tests/Fixtures/insurance-templates/Ejemplo-A',
            '../../storage/app/private/informes/generados/x',
            'Ejemplo-A/../Ejemplo-A',
            'NoExiste',
            '',
        ];
        foreach ($claves as $key) {
            try {
                $service->fillPdf($key, ['Nombres' => 'Demo'], 999005);
                $this->fail("fillPdf() aceptó la clave «{$key}».");
            } catch (AiProviderException $e) {
                $this->assertSame(404, $e->getCode(), $key);
            }
        }

        $this->assertSame([], $this->scripts, 'Se llamó a python3 con una clave inválida.');
    }

    /** Llena la plantilla con el servicio real y devuelve lo que el sustituto de pypdf anotó. */
    private function fill(string $key, array $values): array
    {
        $relative = app(InsuranceReportService::class)->fillPdf($key, $values, 999001);
        $output = storage_path('app/private/informes/'.$relative);
        $written = json_decode((string) file_get_contents($output), true);
        @unlink($output);

        $this->assertIsArray($written, 'El sustituto de pypdf no escribió el PDF.');
        $this->assertCount(1, $this->scripts);

        return $written;
    }

    private function assertReceived(string $key, array $values, array $written): void
    {
        if ($key === 'Ejemplo-A') {
            // pypdf recibió exactamente lo que mandó el cliente, sin perder comillas ni saltos de línea.
            $this->assertSame($values, $written['fields']);
        } else {
            // reportlab dibujó cada valor tal cual (son < 120 caracteres, no se recortan).
            $this->assertEqualsCanonicalizing(array_values($values), $written['drawn']);
        }
    }

    /** pypdf y reportlab mínimos: anotan lo que reciben y lo escriben como JSON en el "PDF" de salida. */
    private function writePythonStubs(string $dir): void
    {
        foreach (['pypdf', 'reportlab/pdfgen', 'reportlab/lib'] as $pkg) {
            @mkdir("{$dir}/{$pkg}", 0755, true);
        }

        file_put_contents("{$dir}/pypdf/__init__.py", <<<'PY'
        import json

        DRAWN = []

        class _Box:
            width = 612
            height = 792

        class _Page:
            mediabox = _Box()

            def merge_page(self, other):
                pass

        class PdfReader:
            def __init__(self, src):
                self.pages = [_Page()]

        class PdfWriter:
            def __init__(self):
                self.pages = [_Page()]
                self.fields = {}

            def append(self, reader):
                pass

            def add_page(self, page):
                pass

            def update_page_form_field_values(self, page, fields):
                self.fields.update(fields)

            def write(self, fh):
                fh.write(json.dumps({"fields": self.fields, "drawn": DRAWN}, ensure_ascii=False).encode("utf-8"))
        PY);
        file_put_contents("{$dir}/reportlab/__init__.py", '');
        file_put_contents("{$dir}/reportlab/lib/__init__.py", '');
        file_put_contents("{$dir}/reportlab/lib/pagesizes.py", "letter = (612, 792)\n");
        file_put_contents("{$dir}/reportlab/pdfgen/__init__.py", '');
        file_put_contents("{$dir}/reportlab/pdfgen/canvas.py", <<<'PY'
        import pypdf

        class Canvas:
            def __init__(self, buf, pagesize=None):
                pass

            def setFont(self, *args):
                pass

            def drawString(self, x, y, text):
                pypdf.DRAWN.append(text)

            def save(self):
                pass
        PY);
    }
}
