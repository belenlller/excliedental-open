<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;
use App\Models\Study;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Informe médico para aseguradora, llenado por DICTADO directo (no hay una consulta previa con
 * SOAP como en Exclie: aquí el médico dicta los datos que el formulario pide, viendo el PDF al
 * lado). Patrón: (1) transcribir + mapear a campos con Gemini en una sola llamada, (2) rellenar
 * el PDF real de la aseguradora con pypdf (AcroForm) o reportlab+pypdf (overlay de coordenadas,
 * PDFs planos) — NUNCA con DomPDF/Browsershot para formularios oficiales de terceros.
 */
class InsuranceReportService
{
    /**
     * Datos del paciente que el servidor sabe poner en un campo de identidad de la plantilla
     * (`{clave}_identity.json`: nombre exacto del campo → uno de estos tipos).
     */
    private const IDENTITY_TYPES = [
        'nombres', 'apellido_paterno', 'apellido_materno', 'apellidos',
        'nombre_completo', 'apellidos_nombre', 'fecha_nacimiento_ddmmaaaa',
    ];

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * Carpeta de plantillas. No vienen en el repositorio: cada formato pertenece a su aseguradora y
     * cada instalación pone los suyos (ver README, «Informes para aseguradoras»). Por plantilla:
     * `{clave}.pdf` (el formato en blanco), `{clave}_fields.json` (campos AcroForm en lista, o mapa de
     * coordenadas para dibujar encima) y, opcional, `{clave}_identity.json` (qué campos son la
     * identidad del paciente y los llena el servidor, nunca la IA).
     */
    private static function templatesPath(): string
    {
        return rtrim((string) (config('services.insurance_templates.path') ?: resource_path('insurance-templates')), '/');
    }

    /**
     * La clave de la plantilla llega del navegador y se usa para armar rutas de archivo: solo se
     * aceptan letras, dígitos, espacio, guion y guion bajo, y la plantilla debe existir completa
     * (PDF + campos). Cualquier otra cosa (por ejemplo `../`) se rechaza como inexistente.
     */
    private static function assertTemplateKey(string $key): void
    {
        $dir = self::templatesPath();
        if (! preg_match('/^[\pL\pN _-]{1,80}$/u', $key)
            || ! is_file("{$dir}/{$key}.pdf") || ! is_file("{$dir}/{$key}_fields.json")) {
            throw new AiProviderException("No existe la plantilla de {$key}.", 404);
        }
    }

    /** Ruta del PDF en blanco de una plantilla válida (lo sirve el panel izquierdo). */
    public function templatePdfPath(string $key): string
    {
        self::assertTemplateKey($key);

        return self::templatesPath()."/{$key}.pdf";
    }

    /** @return array<string,string> nombre del campo → tipo de dato de identidad (IDENTITY_TYPES) */
    private function identityMap(string $key): array
    {
        $path = self::templatesPath()."/{$key}_identity.json";
        if (! is_file($path)) {
            return [];
        }
        $raw = json_decode((string) file_get_contents($path), true);
        if (! is_array($raw)) {
            return [];
        }

        return array_filter($raw, fn ($type, $field) => is_string($field) && in_array($type, self::IDENTITY_TYPES, true), ARRAY_FILTER_USE_BOTH);
    }

    private static function generatedPath(): string
    {
        return storage_path('app/private/informes/generados');
    }

    /** @return array<int, array{key:string,name:string,fields_total:int,type:string}> */
    public function availableTemplates(): array
    {
        $dir = self::templatesPath();
        if (! is_dir($dir)) {
            return [];
        }

        $templates = [];
        foreach (glob($dir.'/*_fields.json') as $path) {
            $key = basename($path, '_fields.json');
            if (! file_exists($dir."/{$key}.pdf")) {
                continue;
            }
            $fields = $this->normalizeFields(json_decode(file_get_contents($path), true) ?? []);
            $templates[] = [
                'key' => $key,
                'name' => $key,
                'fields_total' => count($fields),
                'type' => $this->templateType($key),
            ];
        }

        usort($templates, fn ($a, $b) => $a['fields_total'] <=> $b['fields_total']);

        return $templates;
    }

    private function templateType(string $key): string
    {
        $raw = json_decode(file_get_contents(self::templatesPath()."/{$key}_fields.json"), true);

        return array_is_list($raw) ? 'acroform' : 'overlay';
    }

    /** @return array<int, array{name:string,type:string}> */
    private function normalizeFields(array $raw): array
    {
        if (array_is_list($raw)) {
            return array_map(fn ($f) => ['name' => $f['name'], 'type' => $f['type'] ?? 'text'], $raw);
        }

        $out = [];
        foreach ($raw as $name => $meta) {
            $out[] = ['name' => $name, 'type' => $meta['type'] ?? 'text'];
        }

        return $out;
    }

    /**
     * Dicta los datos del informe: una sola llamada a Gemini con (a) el contexto ya conocido del
     * estudio/paciente, (b) la lista de campos del formulario de la aseguradora, (c) el audio del
     * médico. Devuelve {field_name: value} solo para los campos que se pudieron determinar.
     *
     * @return array{fields:array<string,string>,transcript:string,fields_total:int,fields_filled:int,ai_model:string,input_tokens:int,output_tokens:int,balance:float}
     *
     * @throws AiProviderException
     */
    public function dictateFields(
        string $audioBinary,
        string $mime,
        string $aseguradoraKey,
        Study $study,
        ?int $userId = null,
        ?int $branchId = null,
    ): array {
        $feature = AiFeature::ESTRUCTURA_DICTADO;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        self::assertTemplateKey($aseguradoraKey);
        $fieldsPath = self::templatesPath()."/{$aseguradoraKey}_fields.json";
        $fields = $this->normalizeFields(json_decode(file_get_contents($fieldsPath), true) ?? []);

        [$audioBinary, $mime] = $this->remuxForCompat($audioBinary, $mime);

        $parts = [
            ['text' => $this->userPrompt($fields, $this->buildContext($study))],
            ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($audioBinary)]],
        ];

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                generationConfig: [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                    'maxOutputTokens' => 8192,
                ],
                systemInstruction: $this->systemPrompt(),
            );
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                userId: $userId, branchId: $branchId, context: "informe_aseguradora:{$aseguradoraKey}", isError: true,
            );
            throw $e;
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model,
            inputTokens: $result['input_tokens'],
            outputTokens: $result['output_tokens'],
            feature: $feature->value,
            userId: $userId,
            branchId: $branchId,
            context: "informe_aseguradora:{$aseguradoraKey}",
            responseMs: $result['response_ms'],
        );

        $parsed = $this->parse($result['text'], $fields);
        $parsed['fields'] = $this->fillIdentityFields($aseguradoraKey, $fields, $parsed['fields'], $study);
        $parsed['fields_filled'] = count($parsed['fields']);

        Log::info('Dictado de informe de aseguradora procesado', [
            'log_id' => $log->id,
            'aseguradora' => $aseguradoraKey,
            'fields_filled' => $parsed['fields_filled'],
        ]);

        return $parsed + [
            'fields_total' => count($fields),
            'ai_model' => $model->slug,
            'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'],
            'balance' => $this->credits->balance(),
        ];
    }

    /**
     * Contexto ya conocido que SÍ viaja a la IA (minimización, LFPDPPP 2025 + NOM-024
     * confidencialidad): sin nombre ni fecha de nacimiento del paciente; basta edad y sexo. La
     * identidad la pone el servidor DESPUÉS de la respuesta (fillIdentityFields).
     */
    private function buildContext(Study $study): array
    {
        $patient = $study->patient;

        return [
            'paciente_sexo' => $patient?->gender,
            'paciente_edad' => $patient?->age,
            'fecha_procedimiento' => optional($study->study_date)->toDateString(),
            'aseguradora_convenio' => $study->payer?->name,
            'medico_tratante' => $study->doctor?->name,
        ];
    }

    /**
     * Llena del lado del servidor los campos de identidad que traiga la plantilla. El expediente
     * manda sobre lo que haya devuelto la IA. Nada de esto se envía al proveedor.
     *
     * @param  array<int, array{name:string,type:string}>  $fields
     * @param  array<string,string>  $values
     * @return array<string,string>
     */
    private function fillIdentityFields(string $aseguradoraKey, array $fields, array $values, Study $study): array
    {
        $map = $this->identityMap($aseguradoraKey);
        $patient = $study->patient;
        if (! $patient || $map === []) {
            return $values;
        }

        $join = fn (array $parts) => trim(collect($parts)->filter()->implode(' '));
        $identity = [
            'nombres' => $join([$patient->first_name]),
            'apellido_paterno' => $join([$patient->paternal_last_name]),
            'apellido_materno' => $join([$patient->maternal_last_name]),
            'apellidos' => $join([$patient->paternal_last_name, $patient->maternal_last_name]),
            'nombre_completo' => $join([$patient->first_name, $patient->paternal_last_name, $patient->maternal_last_name]),
            'apellidos_nombre' => $join([$patient->paternal_last_name, $patient->maternal_last_name, $patient->first_name]),
            'fecha_nacimiento_ddmmaaaa' => $patient->birth_date?->format('dmY') ?? '',
        ];

        foreach (array_column($fields, 'name') as $name) {
            $value = $identity[$map[$name] ?? ''] ?? '';
            if ($value !== '') {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    private function remuxForCompat(string $audioBinary, string $mime): array
    {
        if (! Str::contains($mime, 'webm')) {
            return [$audioBinary, $mime];
        }

        $tmpIn = tempnam(sys_get_temp_dir(), 'informe_in_').'.webm';
        $tmpOut = tempnam(sys_get_temp_dir(), 'informe_out_').'.ogg';

        try {
            file_put_contents($tmpIn, $audioBinary);
            $result = Process::timeout(20)->run(['ffmpeg', '-y', '-i', $tmpIn, '-c:a', 'copy', $tmpOut]);
            if ($result->successful() && file_exists($tmpOut) && filesize($tmpOut) > 0) {
                return [file_get_contents($tmpOut), 'audio/ogg'];
            }
        } catch (\Throwable $e) {
            Log::warning('Remux de audio (informe aseguradora) falló, se envía original', ['error' => $e->getMessage()]);
        } finally {
            @unlink($tmpIn);
            @unlink($tmpOut);
        }

        return [$audioBinary, $mime];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
        Eres un asistente experto en llenar informes médicos oficiales para aseguradoras mexicanas
        (formularios de reembolso/autorización de gastos médicos), en una clínica de atención
        ambulatoria. El médico dicta en voz alta los datos clínicos del procedimiento
        mientras ve el formulario de la aseguradora. Devuelves ÚNICAMENTE un objeto JSON válido, sin
        markdown ni texto adicional.

        Reglas críticas:
        - Solo llena un campo si tienes información real (del contexto dado o del dictado). Si no hay
          dato para un campo, OMÍTELO del JSON de salida (no inventes, no pongas cadenas vacías).
        - Empareja cada dato dictado con el nombre de campo del formulario que mejor le corresponda
          semánticamente (los nombres de campo pueden estar abreviados o en mayúsculas).
        - Si el médico corrige algo a media frase, usa la versión corregida.
        - Fechas en formato DD/MM/AAAA. Redacta en español, con terminología médica formal (NOM-004).
        PROMPT;
    }

    private function userPrompt(array $fields, array $context): string
    {
        $fieldList = collect($fields)->map(fn ($f) => "- \"{$f['name']}\" (tipo: {$f['type']})")->implode("\n");
        $contextJson = json_encode(array_filter($context), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return <<<PROMPT
        Datos YA CONOCIDOS del expediente (úsalos para llenar los campos que correspondan, no hace
        falta que el médico los dicte de nuevo):
        {$contextJson}

        El nombre y la fecha de nacimiento del paciente NO se te envían: el sistema llena esos campos
        después. Omítelos del JSON de salida.

        Campos del formulario de la aseguradora que hay que llenar:
        {$fieldList}

        Escucha el audio del médico y devuelve este JSON:
        {
          "transcript": "transcripción literal completa del audio",
          "fields": { "nombre exacto del campo": "valor a escribir", ... }
        }
        Usa EXACTAMENTE los nombres de campo listados arriba como llaves de "fields".
        PROMPT;
    }

    /** @return array{fields:array<string,string>,transcript:string,fields_filled:int} */
    private function parse(string $rawText, array $fields): array
    {
        $clean = trim(preg_replace('/```(?:json)?/i', '', $rawText) ?? $rawText);
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            return ['fields' => [], 'transcript' => trim($rawText), 'fields_filled' => 0];
        }

        $validNames = array_flip(array_column($fields, 'name'));
        $out = [];
        foreach ((array) ($decoded['fields'] ?? []) as $name => $value) {
            if (! isset($validNames[$name]) || $value === null || $value === '') {
                continue;
            }
            $out[$name] = is_string($value) ? trim($value) : (string) $value;
        }

        return [
            'fields' => $out,
            'transcript' => is_string($decoded['transcript'] ?? null) ? trim($decoded['transcript']) : '',
            'fields_filled' => count($out),
        ];
    }

    /**
     * Rellena el PDF real de la aseguradora con los valores confirmados por el médico. AcroForm
     * (campos de formulario nativos) → pypdf. Overlay (PDF plano con coordenadas) → reportlab
     * dibuja el texto y pypdf lo fusiona. Nunca DomPDF/Browsershot para el documento oficial.
     */
    public function fillPdf(string $aseguradoraKey, array $fieldValues, int $studyId): string
    {
        self::assertTemplateKey($aseguradoraKey);
        $sourcePdf = self::templatesPath()."/{$aseguradoraKey}.pdf";

        $type = $this->templateType($aseguradoraKey);
        $outputName = "{$aseguradoraKey}_{$studyId}_".time().'.pdf';
        if (! is_dir(self::generatedPath())) {
            mkdir(self::generatedPath(), 0755, true);
        }
        $outputPath = self::generatedPath()."/{$outputName}";

        $fieldsPath = self::templatesPath()."/{$aseguradoraKey}_fields.json";

        // Los valores los manda el cliente y los redacta la IA: NUNCA se pegan en el código Python.
        // Antes iban dentro de json.loads('''...''') y un ''' en un valor ejecutaba código en el servidor;
        // una comilla doble o un salto de línea rompían el JSON. Ahora el script es fijo (nowdoc, sin
        // interpolación) y recibe las rutas por argv y los valores en un archivo JSON aparte.
        $valuesPath = tempnam(sys_get_temp_dir(), 'fill_pdf_values_');
        $scriptPath = tempnam(sys_get_temp_dir(), 'fill_pdf_');

        try {
            file_put_contents($valuesPath, json_encode($fieldValues, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            file_put_contents($scriptPath, $type === 'acroform' ? $this->acroFormScript() : $this->overlayScript());

            $command = ['python3', $scriptPath, $sourcePdf, $outputPath, $valuesPath];
            if ($type !== 'acroform') {
                $command[] = $fieldsPath;
            }

            $result = Process::timeout(60)->run($command);
            if (! $result->successful()) {
                Log::error('Fallo al rellenar PDF de aseguradora', ['error' => $result->errorOutput()]);
                throw new AiProviderException('No se pudo generar el PDF: '.$result->errorOutput(), 500);
            }
        } finally {
            @unlink($scriptPath);
            @unlink($valuesPath);
        }

        return "generados/{$outputName}";
    }

    /** argv: origen.pdf salida.pdf valores.json — código fijo, sin datos interpolados. */
    private function acroFormScript(): string
    {
        return <<<'PY'
        import json
        import sys
        from pypdf import PdfReader, PdfWriter

        source, output, values_path = sys.argv[1], sys.argv[2], sys.argv[3]
        with open(values_path, encoding="utf-8") as fh:
            fields = json.load(fh)
        reader = PdfReader(source)
        writer = PdfWriter()
        writer.append(reader)
        for page in writer.pages:
            writer.update_page_form_field_values(page, fields)
        with open(output, "wb") as f:
            writer.write(f)
        PY;
    }

    /** argv: origen.pdf salida.pdf valores.json campos.json — código fijo, sin datos interpolados. */
    private function overlayScript(): string
    {
        return <<<'PY'
        import json
        import io
        import sys
        from pypdf import PdfReader, PdfWriter
        from reportlab.pdfgen import canvas
        from reportlab.lib.pagesizes import letter

        source, output, values_path, meta_path = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4]
        with open(values_path, encoding="utf-8") as fh:
            values = json.load(fh)
        with open(meta_path, encoding="utf-8") as fh:
            meta = json.load(fh)
        reader = PdfReader(source)
        writer = PdfWriter()

        by_page = {}
        for name, value in values.items():
            info = meta.get(name)
            if not info:
                continue
            by_page.setdefault(info["page"], []).append((info, str(value)))

        for i, page in enumerate(reader.pages):
            box = page.mediabox
            width, height = float(box.width), float(box.height)
            buf = io.BytesIO()
            c = canvas.Canvas(buf, pagesize=(width, height))
            for info, value in by_page.get(i, []):
                c.setFont("Helvetica", 9)
                y = height - float(info["y"]) - float(info.get("height", 12))
                c.drawString(float(info["x"]) + 2, y + 2, value[:120])
            c.save()
            buf.seek(0)
            overlay = PdfReader(buf)
            page.merge_page(overlay.pages[0])
            writer.add_page(page)

        with open(output, "wb") as f:
            writer.write(f)
        PY;
    }
}
