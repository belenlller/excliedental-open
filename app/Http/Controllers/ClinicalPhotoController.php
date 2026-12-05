<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalPhoto;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Fotografías clínicas del procedimiento (Pre-QX / Post-QX inmediato / Seguimiento).
 * Dato personal SENSIBLE (LFPDPPP): archivo en `uploads_disk` privado (GCS en nube), nunca público;
 * se sirve por este controlador con bitácora de acceso PHI. Requiere consentimiento fotográfico.
 */
class ClinicalPhotoController extends Controller
{
    /** Lista las fotos del estudio (metadatos + URL servida). */
    public function index(Study $study)
    {
        // IDOR de PHI: el estudio debe estar al alcance del usuario (unidad / médico asignado).
        Gate::authorize('view', $study);

        $photos = $study->photos()->with('uploader:id,name')->get()->map(fn (ClinicalPhoto $p) => [
            'id' => $p->id,
            'category' => $p->category,
            'category_label' => ClinicalPhoto::CATEGORIES[$p->category] ?? $p->category,
            'url' => route('photos.file', $p->id),
            'captured_at' => optional($p->captured_at)->format('d/m/Y H:i'),
            'notes' => $p->notes,
            'original_name' => $p->original_name,
            'uploaded_by' => $p->uploader?->name,
        ]);

        return response()->json(['photos' => $photos]);
    }

    /** Sube una fotografía clínica al estudio. */
    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'category' => 'required|string|in:' . implode(',', array_keys(ClinicalPhoto::CATEGORIES)),
            'file' => 'required|image|mimes:jpg,jpeg,png,webp|max:15360', // 15 MB
            'captured_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $disk = config('filesystems.uploads_disk');
        $path = $request->file('file')->store("photos/{$study->id}", $disk);

        $photo = $study->photos()->create([
            'patient_id' => $study->patient_id,
            'category' => $validated['category'],
            'path' => $path,
            'original_name' => $request->file('file')->getClientOriginalName(),
            'mime' => $request->file('file')->getClientMimeType(),
            'size' => $request->file('file')->getSize(),
            'captured_at' => $validated['captured_at'] ?? now(),
            'notes' => $validated['notes'] ?? null,
            'uploaded_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_PHOTO_UPLOAD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Foto clínica '{$photo->category}' subida al procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Fotografía agregada.');
    }

    /** Sirve la imagen INLINE (para <img>), con bitácora de acceso PHI. */
    public function file(Request $request, ClinicalPhoto $photo)
    {
        Gate::authorize('view', $photo->study);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_PHOTO_VIEW',
            'patient_id' => $photo->patient_id,
            'study_id' => $photo->study_id,
            'description' => "Foto clínica #{$photo->id} consultada (procedimiento #{$photo->study_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($photo->path), 404);

        return response($disk->get($photo->path), 200, [
            'Content-Type' => $photo->mime ?? 'image/jpeg',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** Elimina una fotografía (archivo + registro), auditado. */
    public function destroy(Request $request, ClinicalPhoto $photo)
    {
        Gate::authorize('view', $photo->study);

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        if ($disk->exists($photo->path)) {
            $disk->delete($photo->path);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_PHOTO_DELETE',
            'patient_id' => $photo->patient_id,
            'study_id' => $photo->study_id,
            'description' => "Foto clínica #{$photo->id} eliminada (procedimiento #{$photo->study_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $photo->delete();

        return back()->with('success', 'Fotografía eliminada.');
    }
}
