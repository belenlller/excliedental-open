<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;
use App\Models\Interpretation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * "El Residente": asistente clínico que responde preguntas sobre el HISTÓRICO de un paciente (no
 * solo el estudio abierto): antecedentes, alergias y sus procedimientos previos con sus
 * notas/diagnósticos/recetas. Vive en el tab "Residente IA" de Procedimientos.
 *
 * Al contexto solo entra lo que quien pregunta puede ver: el procedimiento abierto (el controlador
 * ya revisó StudyPolicy::view), los procedimientos previos que esa persona alcanza con la misma
 * regla (unidad y médico asignado) y, de cada uno, solo una interpretación que InterpretationPolicy
 * le deja ver: los borradores y las prácticas, solo para quien escribe interpretaciones.
 */
class ResidentChatService
{
    /** Máximo de procedimientos previos a incluir en el contexto (evita reventar tokens). */
    private const MAX_STUDIES = 20;

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @param  array<int, array{role:string,text:string}>  $history
     * @return array{reply:string,balance:float}
     *
     * @throws AiProviderException
     */
    public function reply(Study $currentStudy, string $message, array $history, ?int $userId = null, ?int $branchId = null, ?User $viewer = null): array
    {
        $feature = AiFeature::RESIDENTE_CHAT;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        $parts = [
            ['text' => $this->userPrompt($currentStudy, $message, $history, $viewer)],
        ];

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                // maxOutputTokens alto a propósito: Gemini 2.5 Pro consume parte del presupuesto en
                // "thinking" interno antes de la respuesta visible; con 2048 la respuesta se cortaba
                // a media palabra en historiales con varios procedimientos (confirmado en pruebas).
                generationConfig: ['temperature' => 0.3, 'maxOutputTokens' => 8192],
                systemInstruction: $this->systemPrompt(),
            );
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                userId: $userId, branchId: $branchId, context: 'residente_chat', isError: true,
            );
            throw $e;
        }

        $this->credits->chargeUsage(
            aiModel: $model,
            inputTokens: $result['input_tokens'],
            outputTokens: $result['output_tokens'],
            feature: $feature->value,
            userId: $userId,
            branchId: $branchId,
            context: 'residente_chat',
            responseMs: $result['response_ms'],
        );

        return [
            'reply' => trim($result['text']) ?: '(sin respuesta)',
            'balance' => $this->credits->balance(),
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
        Eres "El Residente", un asistente clínico dentro del expediente de una clínica de atención
        ambulatoria en México. Tu única función es
        ayudar al equipo médico a consultar el HISTÓRICO COMPLETO de UN paciente específico: sus
        antecedentes, alergias, y todos sus procedimientos previos (diagnósticos, notas quirúrgicas,
        anestesia, recetas, evolución).

        Reglas:
        - Responde SOLO con base en la información del expediente que se te da abajo. Nunca inventes
          datos clínicos que no estén ahí.
        - Si la pregunta no se puede responder con la información disponible, dilo explícitamente
          ("El expediente no registra eso") en vez de adivinar.
        - Sé conciso y clínico (como residente presentando un caso a su adscrito), no coloquial.
        - Si comparas procedimientos, cita fechas/folios para que el médico pueda verificarlo.
        - Responde en español.
        PROMPT;
    }

    private function userPrompt(Study $currentStudy, string $message, array $history, ?User $viewer): string
    {
        $expediente = $this->buildPatientContext($currentStudy, $viewer);

        $historyText = collect($history)
            ->map(fn ($h) => (($h['role'] ?? '') === 'assistant' ? 'Residente' : 'Médico').': '.($h['text'] ?? ''))
            ->implode("\n");

        return <<<PROMPT
        EXPEDIENTE DEL PACIENTE:
        {$expediente}

        CONVERSACIÓN PREVIA:
        {$historyText}

        PREGUNTA ACTUAL DEL MÉDICO:
        {$message}
        PROMPT;
    }

    private function buildPatientContext(Study $currentStudy, ?User $viewer): string
    {
        $patient = $currentStudy->patient;

        // Minimización (LFPDPPP): al proveedor de IA solo van sexo, edad y datos clínicos.
        // Nada de nombre, CURP, estado civil, ocupación, teléfono, correo ni domicilio: el
        // razonamiento clínico no los necesita y el paciente se nombra con la etiqueta neutra.
        $lines = [];
        $lines[] = 'Paciente: '.($patient->gender ?? 'sexo no registrado')
            .', '.($patient->age !== null ? $patient->age.' años' : 'edad no registrada');

        $allergies = $patient->allergies()->get();
        $lines[] = '';
        $lines[] = 'ALERGIAS: '.($allergies->isEmpty() ? 'sin alergias registradas' : $allergies
            ->map(fn ($a) => $a->substance.($a->severity ? " ({$a->severity})" : '').($a->reaction ? " — {$a->reaction}" : ''))
            ->implode('; '));

        $antecedents = $patient->antecedents()->get()->groupBy('type');
        $lines[] = '';
        $lines[] = 'ANTECEDENTES:';
        if ($antecedents->isEmpty()) {
            $lines[] = '  Sin antecedentes registrados.';
        } else {
            foreach ($antecedents as $type => $items) {
                $label = \App\Models\PatientAntecedent::TYPES[$type] ?? $type;
                $lines[] = "  {$label}: ".$items->pluck('description')->implode('; ');
            }
        }

        $studies = $this->visibleStudies($currentStudy, $viewer);

        $lines[] = '';
        $lines[] = 'PROCEDIMIENTOS ('.$studies->count().' en el expediente, más reciente primero):';

        foreach ($studies as $study) {
            $marker = $study->id === $currentStudy->id ? ' [ESTE ES EL PROCEDIMIENTO ABIERTO AHORA]' : '';
            $lines[] = '';
            $lines[] = "— Folio #{$study->id}{$marker} · ".optional($study->study_date)->format('d/m/Y')
                .' · '.($study->studyTypes->pluck('name')->implode(', ') ?: 'Sin tipo')
                .' · Estado: '.$study->status?->label();

            if ($study->diagnoses->isNotEmpty()) {
                $lines[] = '  Diagnósticos: '.$study->diagnoses
                    ->map(fn ($d) => trim(($d->cie_code ? "{$d->cie_code} " : '').$d->cie_title).' ('.$d->kind.')')
                    ->implode('; ');
            }

            $interp = $this->visibleInterpretation($study, $viewer);
            if ($interp === null && $study->interpretations->isNotEmpty()) {
                $lines[] = '  Interpretación: (sin interpretación aprobada)';
            }
            if ($interp) {
                if ($interp->impresion) {
                    $lines[] = '  Impresión diagnóstica: '.Str::limit($interp->impresion, 400);
                }
                if ($interp->text) {
                    $lines[] = '  Hallazgos: '.Str::limit($interp->text, 400);
                }
            }

            $note = $study->surgicalNote;
            if ($note) {
                if ($note->diagnosis_pre_op || $note->diagnosis_post_op) {
                    $lines[] = '  Dx quirúrgico: pre-op '.($note->diagnosis_pre_op ?: '—').' / post-op '.($note->diagnosis_post_op ?: '—');
                }
                if ($note->operacion_realizada) {
                    $lines[] = '  Operación realizada: '.Str::limit($note->operacion_realizada, 300);
                }
                if ($note->findings) {
                    $lines[] = '  Hallazgos quirúrgicos: '.Str::limit($note->findings, 300);
                }
                if ($note->incidents) {
                    $lines[] = '  Incidentes/complicaciones: '.Str::limit($note->incidents, 300);
                }
            }

            $anes = $study->anesthesiaRecord;
            if ($anes && ($anes->asa || $anes->pre_assessment)) {
                $lines[] = '  Anestesia: ASA '.($anes->asa ?: '—')
                    .($anes->pre_assessment ? ' — '.Str::limit($anes->pre_assessment, 200) : '');
            }

            foreach ($study->prescriptions as $rx) {
                $meds = collect($rx->items ?? [])->pluck('medication')->filter()->implode(', ');
                if ($meds) {
                    $lines[] = '  Receta: '.$meds.($rx->diagnosis ? " (dx: {$rx->diagnosis})" : '');
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * El procedimiento abierto y hasta MAX_STUDIES − 1 procedimientos previos del paciente, del más
     * reciente al más antiguo, que quien pregunta puede abrir con la misma regla que el abierto
     * (StudyPolicy::view: unidad y médico asignado). Para quien ve todos, son los más recientes, como
     * antes. Sin usuario, solo el abierto.
     */
    private function visibleStudies(Study $currentStudy, ?User $viewer): Collection
    {
        $visible = new Collection([$currentStudy]);

        if ($viewer !== null) {
            $candidates = Study::where('patient_id', $currentStudy->patient_id)
                ->where('id', '!=', $currentStudy->id)
                ->orderByDesc('study_date')
                ->orderByDesc('id') // desempate estable: lazy() pagina y con fechas iguales podía saltar o repetir
                ->lazy(50);
            foreach ($candidates as $candidate) {
                if ($visible->count() >= self::MAX_STUDIES) {
                    break;
                }
                if (Gate::forUser($viewer)->allows('view', $candidate)) {
                    $visible->push($candidate);
                }
            }
        }

        $visible = $visible->sortByDesc(fn (Study $s) => [optional($s->study_date)->timestamp ?? 0, $s->id])->values();

        return $visible->load([
            'studyTypes:id,name', 'diagnoses', 'surgicalNote', 'anesthesiaRecord',
            'prescriptions' => fn ($q) => $q->where('is_current', true),
            // Solo interpretaciones oficiales: una práctica de residente no es parte del expediente.
            'interpretations' => fn ($q) => $q->where('kind', 'oficial'),
        ]);
    }

    /**
     * La interpretación de un procedimiento que entra al contexto: la vigente o, si no, la de versión más
     * alta, pero solo entre las que quien pregunta puede ver (InterpretationPolicy::view). Un borrador no es
     * resultado oficial y solo lo ve quien escribe interpretaciones; para los demás cuenta la última
     * aprobada, y si no hay ninguna, ninguna. Sin usuario, ninguna.
     */
    private function visibleInterpretation(Study $study, ?User $viewer): ?Interpretation
    {
        if ($viewer === null) {
            return null;
        }
        $gate = Gate::forUser($viewer);
        $visible = $study->interpretations
            ->each(fn (Interpretation $i) => $i->setRelation('study', $study))
            ->filter(fn (Interpretation $i) => $gate->allows('view', $i));

        return $visible->firstWhere('is_current', true) ?? $visible->sortByDesc('version')->first();
    }
}
