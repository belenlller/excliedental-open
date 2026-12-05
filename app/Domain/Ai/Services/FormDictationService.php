<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;
use App\Models\Patient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Dictado inteligente GENÉRICO para cualquier formulario del sistema. El médico dicta libremente y
 * la IA reparte el contenido entre los campos que se le declaran (nota de ingreso, exploración
 * física, enfermería, anestesia, evoluciones, etc.). A diferencia de DictationService (atado a las
 * secciones de la interpretación) y de InsuranceReportService (atado a los PDFs de aseguradoras),
 * este recibe el ESQUEMA de campos como parámetro, así el mismo backend sirve a todas las pantallas.
 */
class FormDictationService
{
    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @param  string  $audioBinary  audio grabado en el navegador
     * @param  array<int, array{key:string,label:string,type?:string,hint?:string}>  $fields  campos a llenar
     * @param  string|null  $context  contexto libre ("Nota de evolución. Paciente, 45 años, F") para orientar a la IA
     * @param  Patient|null  $patient  paciente del estudio ya autorizado; sin él, el contexto libre se descarta (minimizeContext)
     * @return array{transcript:string,fields:array<string,mixed>,fields_filled:int,balance:float}
     *
     * @throws AiProviderException
     */
    public function dictateForm(
        string $audioBinary,
        string $mime,
        array $fields,
        ?string $context = null,
        ?int $userId = null,
        ?int $branchId = null,
        ?Patient $patient = null,
    ): array {
        $feature = AiFeature::ESTRUCTURA_DICTADO;
        $context = $this->minimizeContext($context, $patient);
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        // Normaliza y limita los campos declarados por el cliente (defensa: no confiar en el front).
        $fields = collect($fields)
            ->filter(fn ($f) => is_array($f) && ! empty($f['key']) && ! empty($f['label']))
            ->take(80)
            ->map(fn ($f) => [
                'key' => (string) $f['key'],
                'label' => (string) $f['label'],
                'type' => in_array($f['type'] ?? 'text', ['text', 'textarea', 'number', 'date'], true) ? $f['type'] : 'text',
                'hint' => isset($f['hint']) ? (string) $f['hint'] : null,
            ])
            ->values()
            ->all();

        if (empty($fields)) {
            throw new AiProviderException('No se declararon campos para el dictado.', 422);
        }

        [$audioBinary, $mime] = $this->remuxForCompat($audioBinary, $mime);

        $parts = [
            ['text' => $this->userPrompt($fields, $context)],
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
                userId: $userId, branchId: $branchId, context: 'dictado_formulario', isError: true,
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
            context: 'dictado_formulario',
            responseMs: $result['response_ms'],
        );

        $parsed = $this->parse($result['text'], $fields);

        Log::info('Dictado de formulario procesado', [
            'log_id' => $log->id,
            'fields_declared' => count($fields),
            'fields_filled' => $parsed['fields_filled'],
        ]);

        return $parsed + ['balance' => $this->credits->balance()];
    }

    /**
     * Minimización (LFPDPPP 2025 + NOM-024 confidencialidad): el `context` lo escribe el
     * cliente, así que el servidor no lo reenvía tal cual. Sin un paciente contra el cual cotejarlo
     * (estudio autorizado) se DESCARTA completo. Con paciente, se le quitan su nombre, apellidos,
     * CURP, teléfonos y correo, y además cualquier CURP o correo de terceros.
     */
    private function minimizeContext(?string $context, ?Patient $patient): ?string
    {
        if ($patient === null || $context === null || trim($context) === '') {
            return null;
        }

        $identifiers = collect([
            $patient->first_name, $patient->paternal_last_name, $patient->maternal_last_name,
            $patient->curp, $patient->phone_primary, $patient->phone_secondary, $patient->email,
        ])
            ->flatMap(fn ($v) => preg_split('/\s+/u', trim((string) $v)) ?: [])
            // Partículas de apellido compuesto («de la Cruz»): borrarlas mutilaría la etiqueta del formulario.
            ->filter(fn ($v) => mb_strlen($v) >= 2 && ! in_array(mb_strtolower($v), ['de', 'del', 'la', 'las', 'los', 'y', 'da', 'di', 'van', 'von'], true))
            ->unique()
            ->sortByDesc(fn ($v) => mb_strlen($v))
            ->values();

        foreach ($identifiers as $identifier) {
            $context = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($identifier, '/').'(?![\p{L}\p{N}])/iu', '', $context) ?? '';
        }

        // CURP (18) y correos de cualquiera, aunque no sean del paciente del estudio.
        $context = preg_replace('/\b[A-Z]{4}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d\b/iu', '', $context) ?? '';
        $context = preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', '', $context) ?? '';
        $context = preg_replace('/\bCURP\b\s*:?/iu', '', $context) ?? '';

        // Limpieza de la puntuación que quedó huérfana ("Paciente , , 36 años" → "Paciente, 36 años").
        $context = preg_replace('/\s+([,.;:])/u', '$1', $context) ?? '';
        $context = preg_replace('/([,;:])(?:\s*[,;:])+/u', '$1', $context) ?? '';
        $context = trim(preg_replace('/\s{2,}/u', ' ', $context) ?? '', " \t\n\r\0\x0B,;:");

        return $context === '' ? null : $context;
    }

    /**
     * El navegador graba audio/webm;codecs=opus. Gemini documenta wav/mp3/ogg/flac (no webm).
     * Re-empaquetamos a Ogg/Opus con ffmpeg (copia sin recodificar, instantáneo) si está disponible;
     * si falla, se manda el webm original (Gemini suele aceptarlo igual en la práctica).
     */
    private function remuxForCompat(string $audioBinary, string $mime): array
    {
        if (! Str::contains($mime, 'webm')) {
            return [$audioBinary, $mime];
        }

        $tmpIn = tempnam(sys_get_temp_dir(), 'formdict_in_').'.webm';
        $tmpOut = tempnam(sys_get_temp_dir(), 'formdict_out_').'.ogg';

        try {
            file_put_contents($tmpIn, $audioBinary);
            $result = Process::timeout(20)->run(['ffmpeg', '-y', '-i', $tmpIn, '-c:a', 'copy', $tmpOut]);
            if ($result->successful() && file_exists($tmpOut) && filesize($tmpOut) > 0) {
                return [file_get_contents($tmpOut), 'audio/ogg'];
            }
        } catch (\Throwable $e) {
            Log::warning('Remux de audio (dictado formulario) falló, se envía original', ['error' => $e->getMessage()]);
        } finally {
            @unlink($tmpIn);
            @unlink($tmpOut);
        }

        return [$audioBinary, $mime];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
        Eres un asistente de documentación clínica para una clínica de atención ambulatoria en
        México. El personal médico dicta en voz alta y tú
        repartes el contenido entre los campos del formulario que se te indican. Respondes ÚNICAMENTE
        con un objeto JSON válido, sin markdown ni texto adicional.

        Reglas críticas:
        - Solo llena un campo si el dictado contiene información para él. Si no hay dato para un campo,
          OMÍTELO del JSON (no inventes, no pongas cadenas vacías, no pongas "N/A").
        - Empareja cada dato dictado con el campo cuyo significado le corresponda mejor.
        - Para campos de tipo "number" devuelve solo el número (sin unidades). Para "date" usa AAAA-MM-DD.
        - Si el médico corrige algo a media frase ("perdón, digo..."), usa la versión corregida.
        - Redacta en español, con terminología médica formal (NOM-004-SSA3), no como transcripción
          literal coloquial. No inventes datos clínicos que no se hayan dicho.
        PROMPT;
    }

    private function userPrompt(array $fields, ?string $context): string
    {
        $fieldList = collect($fields)->map(function ($f) {
            $line = "- \"{$f['key']}\" — {$f['label']} (tipo: {$f['type']})";
            if ($f['hint']) {
                $line .= " · {$f['hint']}";
            }

            return $line;
        })->implode("\n");

        $contextBlock = $context
            ? "Contexto: {$context}\n\n"
            : '';

        return <<<PROMPT
        {$contextBlock}Campos del formulario que debes llenar (usa EXACTAMENTE la llave entre comillas):
        {$fieldList}

        Escucha el audio y devuelve este JSON:
        {
          "transcript": "transcripción literal completa del audio",
          "fields": { "llave_del_campo": "valor a escribir", ... }
        }
        Incluye en "fields" solo los campos para los que el dictado aportó información.
        PROMPT;
    }

    /**
     * @param  array<int, array{key:string,label:string,type:string,hint:?string}>  $fields
     * @return array{transcript:string,fields:array<string,mixed>,fields_filled:int}
     */
    private function parse(string $rawText, array $fields): array
    {
        $clean = trim(preg_replace('/```(?:json)?/i', '', $rawText) ?? $rawText);
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            return ['transcript' => trim($rawText), 'fields' => [], 'fields_filled' => 0];
        }

        // Índice por llave para validar y castear según el tipo declarado.
        $byKey = collect($fields)->keyBy('key');

        $out = [];
        foreach ((array) ($decoded['fields'] ?? []) as $key => $value) {
            if (! $byKey->has($key) || $value === null || $value === '') {
                continue;
            }
            $type = $byKey->get($key)['type'];
            $out[$key] = match ($type) {
                'number' => is_numeric($value) ? 0 + $value : (is_string($value) ? trim($value) : $value),
                default => is_string($value) ? trim($value) : (string) $value,
            };
        }

        return [
            'transcript' => is_string($decoded['transcript'] ?? null) ? trim($decoded['transcript']) : '',
            'fields' => $out,
            'fields_filled' => count($out),
        ];
    }
}
