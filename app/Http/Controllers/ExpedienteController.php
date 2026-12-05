<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\ClinicalNote;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientAntecedent;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Expediente clínico del paciente (multimodal, patrón Exclie):
 * resumen + antecedentes/alergias + notas NOM-004 versionadas + adjuntos de
 * laboratorio e imagen + historial de estudios. Todo acceso a PHI queda en
 * audit_log (append-only).
 */
class ExpedienteController extends Controller
{
    public function show(Request $request, int $id): Response
    {
        $patient = Patient::with([
            'allergies',
            'antecedents',
            'clinicalNotes' => fn ($q) => $q->where('is_current', true)
                ->with('author:id,name')->orderByDesc('created_at'),
            'clinicalFiles' => fn ($q) => $q->with('uploader:id,name')->orderByDesc('created_at'),
            'studies' => fn ($q) => $q->with(['branch:id,name', 'studyTypes:id,name'])
                ->orderByDesc('study_date'),
        ])->findOrFail($id);

        // IDOR: control a nivel de objeto además del gate de pantalla.
        Gate::authorize('view', $patient);

        // Bitácora de acceso a PHI (NOM-004 / LFPDPPP).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'EXPEDIENTE_VIEW',
            'patient_id' => $patient->id,
            'description' => "Consulta del expediente clínico del paciente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return Inertia::render('Expediente', [
            'patient' => $patient,
            'noteTypes' => ClinicalNote::TYPES,
            'antecedentTypes' => PatientAntecedent::TYPES,
            'fileKinds' => ClinicalFile::KINDS,
            'canWriteNotes' => Gate::allows('escribir-nota-clinica'),
            'successMessage' => session('success'),
        ]);
    }

    // ── Alergias y antecedentes (los captura recepción o el médico) ──────────

    public function storeAllergy(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        $validated = $request->validate([
            'substance' => 'required|string|max:255',
            'severity' => 'nullable|string|max:50',
            'reaction' => 'nullable|string|max:255',
        ]);

        $patient->allergies()->create($validated);

        return redirect()->back()->with('success', 'Alergia registrada.');
    }

    public function destroyAllergy(int $id)
    {
        PatientAllergy::findOrFail($id)->delete();

        return redirect()->back()->with('success', 'Alergia eliminada.');
    }

    public function storeAntecedent(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(PatientAntecedent::TYPES)),
            'description' => 'required|string',
        ]);

        $patient->antecedents()->create($validated);

        return redirect()->back()->with('success', 'Antecedente registrado.');
    }

    public function destroyAntecedent(int $id)
    {
        PatientAntecedent::findOrFail($id)->delete();

        return redirect()->back()->with('success', 'Antecedente eliminado.');
    }

    // ── Notas clínicas NOM-004 (solo médicos/admin; gate en la ruta) ─────────

    public function storeNote(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        // IDOR: escribir en el expediente exige alcanzarlo, igual que verlo (show).
        Gate::authorize('view', $patient);
        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(ClinicalNote::TYPES)),
            'content' => 'required|string',
            // El procedimiento ligado debe ser DE ESTE paciente (no cruzar PHI entre expedientes).
            'study_id' => ['nullable', Rule::exists('studies', 'id')->where('patient_id', $patient->id)],
            // Si viene note_id se trata de EDITAR esa nota (versiona si está finalizada).
            'note_id' => 'nullable|exists:clinical_notes,id',
        ]);
        $this->authorizeLinkedStudy($validated['study_id'] ?? null);

        DB::transaction(function () use ($patient, $validated, $request) {
            if (! empty($validated['note_id'])) {
                $existing = ClinicalNote::where('id', $validated['note_id'])
                    ->where('patient_id', $patient->id)
                    ->firstOrFail();
                $this->authorizeLinkedStudy($existing->study_id);

                if ($existing->finalized_at) {
                    // NOM-004: finalizada = inmutable → nueva versión en el mismo grupo.
                    $existing->update(['is_current' => null]);
                    $patient->clinicalNotes()->create([
                        'study_id' => $existing->study_id,
                        'user_id' => Auth::id(),
                        'type' => $existing->type,
                        'content' => $validated['content'],
                        'note_group' => $existing->note_group,
                        'is_current' => true,
                        'version' => $existing->version + 1,
                    ]);
                    $action = 'NOTE_NEW_VERSION';
                } else {
                    // Borrador: se edita en sitio.
                    $existing->update(['content' => $validated['content'], 'user_id' => Auth::id()]);
                    $action = 'NOTE_UPDATE_DRAFT';
                }
            } else {
                $patient->clinicalNotes()->create([
                    'study_id' => $validated['study_id'] ?? null,
                    'user_id' => Auth::id(),
                    'type' => $validated['type'],
                    'content' => $validated['content'],
                    'note_group' => (string) Str::uuid(),
                    'is_current' => true,
                    'version' => 1,
                ]);
                $action = 'NOTE_CREATE';
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'patient_id' => $patient->id,
                'description' => "Nota clínica ({$validated['type']}) del paciente #{$patient->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Nota guardada.');
    }

    public function finalizeNote(Request $request, int $noteId)
    {
        $note = ClinicalNote::findOrFail($noteId);
        // IDOR: finalizar (sellar e inmovilizar, NOM-004) exige alcanzar el expediente y,
        // si la nota cuelga de un procedimiento, ese procedimiento. Mismo criterio que printNote.
        if ($note->user_id !== $request->user()->id) {
            Gate::authorize('view', $note->patient()->firstOrFail());
        }
        $this->authorizeLinkedStudy($note->study_id);

        if ($note->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'La nota ya está finalizada.']);
        }

        $note->update(['finalized_at' => Carbon::now(), 'approved_by' => Auth::id()]);

        // Sello criptográfico de la nota finalizada.
        app(\App\Services\DocumentSealService::class)->seal($note, $note->only([
            'patient_id', 'study_id', 'user_id', 'type', 'content', 'version', 'approved_by',
        ]));

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'NOTE_FINALIZE',
            'patient_id' => $note->patient_id,
            'description' => "Nota clínica #{$note->id} finalizada (inmutable NOM-004)",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Nota finalizada: ahora es inmutable; correcciones crearán una nueva versión.');
    }

    // ── Adjuntos de laboratorio e imagen ─────────────────────────────────────

    public function storeFile(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        // IDOR: subir al expediente exige alcanzarlo (la descarga ya lo exige).
        Gate::authorize('view', $patient);
        $validated = $request->validate([
            'kind' => 'required|string|in:' . implode(',', array_keys(ClinicalFile::KINDS)),
            'title' => 'required|string|max:255',
            'study_id' => ['nullable', Rule::exists('studies', 'id')->where('patient_id', $patient->id)],
            // PDF/imagenes/DICOM; 25 MB máx.
            'file' => 'required|file|max:25600|mimes:pdf,jpg,jpeg,png,webp,dcm,dicom',
        ]);
        $this->authorizeLinkedStudy($validated['study_id'] ?? null);

        $disk = config('filesystems.uploads_disk');
        $path = $request->file('file')->store("expedientes/{$patient->id}", $disk);

        $file = $patient->clinicalFiles()->create([
            'study_id' => $validated['study_id'] ?? null,
            'uploaded_by' => Auth::id(),
            'kind' => $validated['kind'],
            'title' => $validated['title'],
            'file_path' => $path,
            'mime' => $request->file('file')->getClientMimeType(),
            'size' => $request->file('file')->getSize(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_FILE_UPLOAD',
            'patient_id' => $patient->id,
            'description' => "Adjunto '{$file->title}' ({$file->kind}) subido al expediente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Archivo adjuntado al expediente.');
    }

    /** Descarga/visualización autenticada del adjunto, con bitácora de acceso PHI. */
    public function downloadFile(Request $request, int $fileId)
    {
        $file = ClinicalFile::findOrFail($fileId);
        // IDOR: el adjunto clínico hereda la autorización del expediente del paciente.
        Gate::authorize('view', $file->patient()->firstOrFail());

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_FILE_VIEW',
            'patient_id' => $file->patient_id,
            'description' => "Adjunto '{$file->title}' consultado (expediente #{$file->patient_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $disk = Storage::disk(config('filesystems.uploads_disk'));

        return response()->streamDownload(
            fn () => print($disk->get($file->file_path)),
            basename($file->file_path),
            ['Content-Type' => $file->mime ?? 'application/octet-stream'],
        );
    }

    /** Si la nota/adjunto cuelga de un procedimiento, el usuario debe alcanzarlo (unidad / médico asignado). */
    private function authorizeLinkedStudy(?int $studyId): void
    {
        if ($studyId) {
            Gate::authorize('view', \App\Models\Study::findOrFail($studyId));
        }
    }

    /**
     * Impreso de una nota del expediente (historia clínica, referencia/traslado,
     * interconsulta, etc.) sobre el membrete de la clínica. Acceso a PHI auditado.
     */
    public function printNote(Request $request, int $noteId)
    {
        $note = ClinicalNote::with(['author', 'patient', 'study.doctor'])->findOrFail($noteId);
        // IDOR: imprimir una nota exige alcanzar el expediente (el autor siempre se alcanza a sí mismo).
        if ($note->user_id !== $request->user()->id) {
            Gate::authorize('view', $note->patient);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'NOTE_PRINT',
            'patient_id' => $note->patient_id,
            'study_id' => $note->study_id,
            'description' => "Impresión de nota '{$note->type}' v{$note->version} (expediente #{$note->patient_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.expediente.note', [
            'note' => $note,
            'patient' => $note->patient,
            'typeLabel' => ClinicalNote::TYPES[$note->type] ?? ucfirst($note->type),
            'sealHash' => app(\App\Services\DocumentSealService::class)->hashFor($note),
        ]);
    }
}
