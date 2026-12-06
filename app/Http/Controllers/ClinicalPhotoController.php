<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalPhoto;
use App\Models\Study;
use App\Support\Subidas;
use App\Support\ViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Fotografías clínicas del procedimiento (Pre-QX / Post-QX inmediato / Seguimiento).
 * Dato personal SENSIBLE (LFPDPPP): archivo en `uploads_disk` privado (GCS en nube), nunca público;
 * se sirve por este controlador con bitácora de acceso PHI. Requiere consentimiento fotográfico.
 *
 * IDOR (revisión 23-nov-2026): cada acción pasa por `StudyPolicy::view` del procedimiento. Antes,
 * `/photos/{id}/file` servía la foto de cualquier paciente cambiando el número de la URL.
 *
 * Sirve a DOS pestañas sobre el mismo modelo, separadas por `purpose`:
 *  - «Fotografías clínicas» → `expediente` (documental, imprimible).
 *  - «Antes / Después»      → `comparativa` (set protocolizado, NO imprimible).
 *
 * Pestaña (6-dic-2026): cada acción exige la pestaña de su `purpose` (`exigirPestana`), la misma con
 * la que la pantalla las muestra. Antes bastaba la sesión: quien no tenía «Antes / Después» pedía
 * `?purpose=comparativa` y luego `/photos/{id}/file`.
 */
class ClinicalPhotoController extends Controller
{
    /** 404 si el usuario no tiene la pestaña de ese `purpose` (mismo criterio que `view:` y la pantalla). */
    private function exigirPestana(Request $request, ?string $purpose): void
    {
        $llave = $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA ? 'proc.antes_despues' : 'proc.fotografias';
        abort_unless(ViewAccess::allows($request->user(), $llave), 404);
    }

    /**
     * Lista las fotos del procedimiento (metadatos + URL servida).
     *
     * `?purpose=comparativa` devuelve SOLO el set protocolizado Antes/Después;
     * sin el parámetro devuelve solo las documentales del expediente. Las dos
     * pestañas comparten modelo pero NO deben mezclar contenido en pantalla:
     * la galería del expediente no es el lugar para el set de mama o abdomen.
     */
    public function index(Request $request, Study $study)
    {
        $purpose = $request->query('purpose') === ClinicalPhoto::PURPOSE_COMPARATIVA
            ? ClinicalPhoto::PURPOSE_COMPARATIVA
            : ClinicalPhoto::PURPOSE_EXPEDIENTE;
        $this->exigirPestana($request, $purpose);
        Gate::authorize('view', $study);

        $photos = $study->photos()->where('purpose', $purpose)->with('uploader:id,name')->get()
            ->map(fn (ClinicalPhoto $p) => [
                'id' => $p->id,
                'category' => $p->category,
                'category_label' => ClinicalPhoto::CATEGORIES[$p->category] ?? $p->category,
                'purpose' => $p->purpose,
                'view' => $p->view,
                'view_label' => $p->viewLabel(),
                'body_area' => $p->body_area,
                'photo_set_uid' => $p->photo_set_uid,
                'url' => route('photos.file', $p->id),
                'captured_at' => optional($p->captured_at)->format('d/m/Y H:i'),
                'notes' => $p->notes,
                'original_name' => $p->original_name,
                'uploaded_by' => $p->uploader?->name,
            ]);

        return response()->json(['photos' => $photos]);
    }

    /** Sube una fotografía clínica al procedimiento. */
    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'category' => 'required|string|in:' . implode(',', array_keys(ClinicalPhoto::CATEGORIES)),
            'file' => 'required|image|mimes:jpg,jpeg,png,webp|max:15360', // 15 MB
            'captured_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
            // Campos del set protocolizado (pestaña «Antes / Después»). Opcionales:
            // la galería documental no los manda y cae en el default `expediente`.
            'purpose' => 'nullable|string|in:' . implode(',', array_keys(ClinicalPhoto::PURPOSES)),
            'view' => 'nullable|string|in:' . implode(',', array_keys(ClinicalPhoto::VIEWS)),
            'body_area' => 'nullable|string|in:' . implode(',', array_keys(ClinicalPhoto::BODY_AREAS)),
            'photo_set_uid' => 'nullable|string|max:36',
        ]);

        $purpose = $validated['purpose'] ?? ClinicalPhoto::PURPOSE_EXPEDIENTE;
        $this->exigirPestana($request, $purpose);

        $disk = config('filesystems.uploads_disk');
        $path = $request->file('file')->store("photos/{$study->id}", $disk);

        $photo = $study->photos()->create([
            'patient_id' => $study->patient_id,
            'category' => $validated['category'],
            'purpose' => $purpose,
            // Solo el set comparativo se clasifica por vista/área/sesión; en la
            // galería documental esos campos quedan nulos y no estorban.
            'view' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA ? ($validated['view'] ?? null) : null,
            'body_area' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA ? ($validated['body_area'] ?? null) : null,
            'photo_set_uid' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA
                ? ($validated['photo_set_uid'] ?? (string) \Illuminate\Support\Str::uuid())
                : null,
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
        // Antes que la bitácora: un intento negado no es una consulta.
        $this->exigirPestana($request, $photo->purpose);
        Gate::authorize('view', $photo->study()->firstOrFail());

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

        // Tipo decidido por el servidor (Subidas::tipoEnLinea), no el que declaró el navegador.
        $tipo = Subidas::tipoEnLinea($photo->path);
        $headers = [
            'Content-Type' => $tipo ?? 'application/octet-stream',
            'Cache-Control' => 'private, max-age=300',
        ];
        if ($tipo === null) {
            $headers['Content-Disposition'] = 'attachment';
        }

        return response($disk->get($photo->path), 200, $headers);
    }

    /** Elimina una fotografía (archivo + registro), auditado. */
    public function destroy(Request $request, ClinicalPhoto $photo)
    {
        $this->exigirPestana($request, $photo->purpose);
        Gate::authorize('view', $photo->study()->firstOrFail());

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
