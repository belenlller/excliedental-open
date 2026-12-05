<?php

namespace App\Http\Controllers;

use App\Models\AnesthesiaRecord;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\NursingKardex;
use App\Models\NursingRecord;
use App\Models\Prescription;
use App\Models\Study;
use App\Models\SurgicalChecklist;
use App\Models\SurgicalNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Impresión de los documentos clínicos del procedimiento sobre el membrete de la clínica
 * (pdf.clinical-layout). Cada documento se renderiza con dompdf y se transmite inline.
 * Acceso a PHI auditado (append-only) en cada generación.
 */
class ProcedureDocumentController extends Controller
{
    /** Carga el estudio con paciente/médico y registra el acceso a PHI. */
    private function study(int $id, string $action): Study
    {
        $study = Study::with(['patient', 'doctor', 'studyTypes'])->findOrFail($id);
        // IDOR: control a nivel de objeto (sucursal / médico asignado), no solo gate de rol.
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => Study::class,
            'model_id' => $study->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $study;
    }

    private function render(string $view, array $data, string $file)
    {
        // Impreso HTML (membrete de la clínica) — se imprime desde el navegador (window.print).
        return view($view, $data);
    }

    /**
     * Firma autógrafa (PNG) como data URI para empalmarla en el impreso. Null si no hay.
     * Busca en uploads_disk (firmas del personal quirúrgico) y en 'public' (firmas de User).
     */
    private function signatureDataUri(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        foreach ([config('filesystems.uploads_disk'), 'public'] as $diskName) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($path)) {
                return 'data:image/png;base64,' . base64_encode($disk->get($path));
            }
        }

        return null;
    }

    public function anesthesia(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_ANESTHESIA_PDF');
        $record = AnesthesiaRecord::where('study_id', $id)->firstOrFail();
        $study->loadMissing('surgery.anesthesiologist');
        $signer = $study->surgery?->anesthesiologist;
        // Firma autógrafa SOLO si el documento está firmado/finalizado.
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $signerName = $signer?->name;
        $signerCedula = $signer?->professional_id;
        return $this->render('print.procedure.anesthesia', compact('study', 'record', 'signature', 'signerName', 'signerCedula'), "anestesia-{$id}.pdf");
    }

    public function checklist(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CHECKLIST_PDF');
        $record = SurgicalChecklist::where('study_id', $id)->firstOrFail();
        return $this->render('print.procedure.checklist', compact('study', 'record'), "cirugia-segura-{$id}.pdf");
    }

    public function consent(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CONSENT_PDF');
        $records = ConsentForm::where('study_id', $id)->get();
        abort_if($records->isEmpty(), 404);
        return $this->render('print.procedure.consent', compact('study', 'records'), "consentimiento-{$id}.pdf");
    }

    public function surgicalNote(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_SURGICAL_NOTE_PDF');
        $record = SurgicalNote::with([
            'surgeonRef', 'assistantSurgeon', 'secondAssistantSurgeon', 'anesthesiologistRef',
            'instrumentista', 'circulante',
        ])->where('study_id', $id)->firstOrFail();
        $study->loadMissing(['surgery.surgeon', 'payer']);
        $signer = $study->surgery?->surgeon;
        // Firma autógrafa SOLO si la nota está firmada/finalizada.
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $signerName = $signer?->name ?? $record->surgeon;
        $signerCedula = $signer?->professional_id;
        $diagnoses = $study->diagnoses()->get();
        $sealHash = app(\App\Services\DocumentSealService::class)->hashFor($record);
        return $this->render('print.procedure.surgical-note', compact('study', 'record', 'signature', 'signerName', 'signerCedula', 'diagnoses', 'sealHash'), "nota-quirurgica-{$id}.pdf");
    }

    public function clinicalNotes(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CLINICAL_NOTES_PDF');
        $records = ClinicalNote::with('author')->where('study_id', $id)->where('is_current', true)->orderBy('note_group')->get();
        abort_if($records->isEmpty(), 404);
        $diagnoses = $study->diagnoses()->get();
        $sealHashes = app(\App\Services\DocumentSealService::class)->hashesFor(ClinicalNote::class, $records->pluck('id')->all());
        return $this->render('print.procedure.clinical-notes', compact('study', 'records', 'diagnoses', 'sealHashes'), "notas-clinicas-{$id}.pdf");
    }

    public function kardex(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_KARDEX_PDF');
        $record = NursingKardex::with('meds')->where('study_id', $id)->firstOrFail();
        return $this->render('print.procedure.kardex', compact('study', 'record'), "kardex-{$id}.pdf");
    }

    public function nursing(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_NURSING_PDF');
        $records = NursingRecord::with('nurse')->where('study_id', $id)->get();
        abort_if($records->isEmpty(), 404);
        return $this->render('print.procedure.nursing', compact('study', 'records'), "enfermeria-{$id}.pdf");
    }

    public function prescription(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PRESCRIPTION_PDF');
        $record = Prescription::with('prescriber')->where('study_id', $id)->where('is_current', true)->latest('id')->firstOrFail();
        $signer = $record->prescriber;
        // Firma autógrafa del prescriptor SOLO si la receta está finalizada.
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $signerName = $signer?->name;
        $signerCedula = $signer?->professional_id;
        $diagnoses = $study->diagnoses()->get();
        $sealHash = app(\App\Services\DocumentSealService::class)->hashFor($record);
        return $this->render('print.procedure.prescription', compact('study', 'record', 'signature', 'signerName', 'signerCedula', 'diagnoses', 'sealHash'), "receta-{$id}.pdf");
    }

    public function materials(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_MATERIALS_PDF');
        $records = \App\Models\StudyMaterialConsumption::with('material')->where('study_id', $id)->get();
        abort_if($records->isEmpty(), 404);
        return $this->render('print.procedure.materials', compact('study', 'records'), "insumos-{$id}.pdf");
    }

    public function implants(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_IMPLANTS_PDF');
        $records = \App\Models\Implant::where('study_id', $id)->get();
        abort_if($records->isEmpty(), 404);
        return $this->render('print.procedure.implants', compact('study', 'records'), "implantes-{$id}.pdf");
    }

    /** Hoja de Ingreso/Admisión (NOM-004 + NOM-026). */
    public function admission(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_ADMISSION_PDF');
        $record = \App\Models\AdmissionRecord::with('admitter:id,name')->where('study_id', $id)->firstOrFail();
        $study->loadMissing(['surgery.surgeon', 'currentBedAssignment.bed']);
        return $this->render('print.procedure.admission', compact('study', 'record'), "hoja-ingreso-{$id}.pdf");
    }

    /**
     * Nota de egreso/alta (NOM-004 §8.9 + NOM-026): nota estructurada vigente + Aldrete
     * del registro de anestesia + acuse de instrucciones postoperatorias por escrito.
     */
    public function discharge(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_DISCHARGE_PDF');
        $record = ClinicalNote::with('author')->where('study_id', $id)
            ->where('type', 'egreso')->where('is_current', true)->firstOrFail();
        $anesthesia = AnesthesiaRecord::where('study_id', $id)->first();
        $prescription = Prescription::where('study_id', $id)->where('is_current', true)->latest('id')->first();
        $signer = $record->author;
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $diagnoses = $study->diagnoses()->get();
        return $this->render('print.procedure.discharge',
            compact('study', 'record', 'anesthesia', 'prescription', 'signature', 'diagnoses'),
            "nota-egreso-{$id}.pdf");
    }

    public function pathology(Request $r, int $id, \App\Models\PathologyStudy $pathologyStudy)
    {
        $study = $this->study($id, 'PROC_PATHOLOGY_PDF');
        abort_unless($pathologyStudy->study_id === $study->id, 404);
        $record = $pathologyStudy->load('requestedBy');
        return $this->render('print.procedure.pathology', compact('study', 'record'), "histopatologia-{$pathologyStudy->id}.pdf");
    }

    public function pathologyLabel(Request $r, int $id, \App\Models\PathologyStudy $pathologyStudy)
    {
        $study = $this->study($id, 'PROC_PATHOLOGY_LABEL_PDF');
        abort_unless($pathologyStudy->study_id === $study->id, 404);
        $record = $pathologyStudy;
        return $this->render('print.procedure.pathology-label', compact('study', 'record'), "etiqueta-muestra-{$pathologyStudy->id}.pdf");
    }
}
