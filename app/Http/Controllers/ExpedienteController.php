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
use Inertia\Inertia;
use Inertia\Response;

/**
 * Expediente clínico del paciente (CR multimodal, patrón Exclie):
 * resumen + antecedentes/alergias + notas NOM-004 versionadas + adjuntos de
 * laboratorio e imagen + historial de estudios. Todo acceso a PHI queda en
 * audit_log (append-only).
 */
class ExpedienteController extends Controller
{
    /** Respuesta cuando alguien que no es el autor toca un borrador (revisión 28-nov-2026). */
    private const SOLO_EL_AUTOR = 'Este borrador es de otro autor: solo quien lo escribió lo edita o lo finaliza. Escriba su propia nota.';

    public function show(Request $request, int $id, \App\Domain\Loyalty\Services\LoyaltyService $loyalty): Response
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

        // IDOR: control a nivel de objeto (PatientPolicy), además del gate de rol de la ruta.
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
            // Escribir pide además la regla de escritura del expediente (PatientPolicy::write):
            // el médico que no atiende a este paciente lo ve en solo lectura.
            'canWriteNotes' => Gate::allows('escribir-nota-clinica') && Gate::allows('write', $patient),
            // Entregar el plástico es mover el programa de puntos: mismo gate que la ruta.
            'canCharge' => Gate::allows('cobrar'),
            // M6 · Estado de cuenta de la Tarjeta Cliente Frecuente: cuánto, cuándo, por
            // qué y en qué se gastó. El saldo corriente sale del acumulado cronológico.
            'loyalty' => $loyalty->statementFor($patient),
            // «¿Qué me cobraron?» — la pregunta más común del mostrador. Antes había que
            // salirse del expediente a buscar el cobro, con el paciente enfrente.
            'purchases' => $this->purchasesFor($patient),
            // pin propio de este paciente (o null) para el botón «Fijar».
            'pin' => $request->user()->pinnedPatients()->where('patient_id', $patient->id)
                ->first(['id', 'status', 'reason']),
            'pinStatuses' => \App\Models\UserPinnedPatient::STATUSES,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Histórico de COMPRAS del paciente: un renglón por cobro, desplegable a los
     * servicios que lo formaron.
     *
     * Las formas de pago salen de `tenders`, NO de `payments.payment_method`: un cobro
     * mixto (efectivo + tarjeta, o efectivo + puntos) tiene varias y leer la columna
     * suelta enseñaría solo la primera. Hay prueba que lo amarra.
     *
     * El desglose de TODOS los cobros se trae en dos consultas más (`whereIn`), no una
     * por renglón: un paciente frecuente puede traer decenas de cobros y el expediente
     * se abre en cada consulta.
     *
     * @return list<array<string,mixed>>
     */
    private function purchasesFor(Patient $patient): array
    {
        $payments = \App\Models\Payment::query()
            ->whereHas('studies', fn ($q) => $q->where('studies.patient_id', $patient->id))
            ->with([
                'tenders:id,payment_id,method,amount',
                'branch:id,name',
                'collectedBy:id,name',
            ])
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $ids = $payments->pluck('id')->all();

        $lines = \App\Models\PaymentCategory::query()
            ->whereIn('payment_id', $ids)
            ->with('studyType:id,name')
            ->get()
            ->groupBy('payment_id');

        // Puntos ganados y canjeados por cobro, de un jalón.
        $points = \App\Models\LoyaltyPointMovement::query()
            ->whereIn('payment_id', $ids)
            ->get()
            ->groupBy('payment_id');

        return $payments->map(function (\App\Models\Payment $p) use ($lines, $points) {
            $movs = $points->get($p->id, collect());

            return [
                'id' => $p->id,
                // Fecha formateada en SERVIDOR: Eloquent serializa a UTC y un cobro de
                // las 21:00 se pintaría con la fecha del día siguiente.
                'date' => $p->created_at?->toDateString(),
                'time' => $p->created_at?->format('H:i'),
                'folio' => $p->receipt_folio,
                'billing_folio' => $p->billing_folio,
                'total' => round((float) $p->total, 2),
                'discount' => round((float) $p->discount_amount, 2),
                'branch' => $p->branch?->name,
                'collected_by' => $p->collectedBy?->name,
                // Una forma de pago por renglón: un cobro mixto trae varias.
                'tenders' => $p->tenders->map(fn ($t) => [
                    'method' => $t->method,
                    'label' => \App\Enums\PaymentMethod::tryFrom($t->method)?->label() ?? $t->method,
                    'amount' => round((float) $t->amount, 2),
                ])->values()->all(),
                'points_earned' => round((float) $movs->where('type', \App\Models\LoyaltyPointMovement::TYPE_EARN)->sum('points'), 2),
                'points_redeemed' => round(abs((float) $movs->where('type', \App\Models\LoyaltyPointMovement::TYPE_REDEEM)->sum('points')), 2),
                'services' => ($lines->get($p->id, collect()))->map(fn ($l) => [
                    'name' => $l->studyType?->name ?? '(servicio)',
                    'amount' => round((float) $l->amount, 2),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * M6 · Alta EXPLÍCITA de la Tarjeta Cliente Frecuente desde el expediente.
     *
     * Normalmente no hace falta: la tarjeta se da de alta sola en el primer movimiento
     * de caja. Este botón existe para el paciente que la pide antes de su primer cobro.
     */
    public function enrollLoyaltyCard(Request $request, int $id, \App\Domain\Loyalty\Services\LoyaltyService $loyalty)
    {
        $patient = Patient::findOrFail($id);

        // Mismo control de objeto que el expediente: la tarjeta es PHI del paciente.
        Gate::authorize('view', $patient);

        if ($loyalty->cardFor($patient)) {
            return redirect()->back()->with('success', 'El paciente ya tiene Tarjeta Cliente Frecuente.');
        }

        $loyalty->ensureCard($patient, 'expediente');

        return redirect()->back()->with('success', 'Tarjeta Cliente Frecuente dada de alta.');
    }

    /**
     * Tarjeta Cliente Frecuente IMPRIMIBLE (CR-80, 85.6 × 54 mm).
     *
     * Se imprime DESDE el expediente a propósito: es donde recepción ya tiene al paciente
     * enfrente. En el legacy esta pantalla colgaba suelta del menú y nadie se acordaba de
     * entrar — en un año no se imprimió una sola tarjeta.
     *
     * Abrir la impresión **da de alta la tarjeta si no existe**, porque abrirla ya
     * significa que se le va a entregar una; el «dar de alta» como paso previo era justo
     * el que se olvidaba. Una tarjeta sin movimientos no representa saldo alguno, así que
     * crearla de más no cuesta nada.
     *
     * La impresión queda registrada en la bitácora del plástico
     * (`LoyaltyAdminService::registerPrint`, que además incrementa `print_count`): abrir
     * esta vista ES el acto de entregar. Si el usuario cancela el diálogo queda una
     * impresión de más en la bitácora — preferible a una entrega sin rastro.
     */
    public function printLoyaltyCard(
        Request $request,
        int $id,
        \App\Domain\Loyalty\Services\LoyaltyService $loyalty,
        \App\Domain\Loyalty\Services\LoyaltyAdminService $admin,
        \App\Domain\Loyalty\Services\Code128SvgService $barcode,
    ) {
        $patient = Patient::findOrFail($id);

        // IDOR: mismo control de objeto que el expediente (la tarjeta es del paciente).
        Gate::authorize('view', $patient);

        $card = $loyalty->ensureCard($patient, 'expediente');
        $admin->registerPrint($card);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_PRINT',
            'patient_id' => $patient->id,
            'description' => "Impresión de la Tarjeta Cliente Frecuente #{$card->id} del paciente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Identidad del ESTABLECIMIENTO, la misma fuente que la hoja membretada:
        // `ClinicIdentity` (Configuración → Datos de la empresa, con el emisor fiscal de
        // respaldo). En TEXTO y sin logo — un logo impreso en plástico no se corrige después.
        $org = \App\Support\ClinicIdentity::current();

        return response()
            ->view('print.loyalty-card', [
                'patient' => $patient,
                'card' => $card,
                'balance' => $loyalty->balanceFor($patient),
                'orgName' => $org->name,
                'orgPhone' => $org->phone,
                // El código de barras ES el expediente: lo que ventanilla pistolea.
                'barcode' => $barcode->dataUri((string) $patient->id, height: 70, moduleW: 2),
                // QR al portal público. La URL PÚBLICA y sólo esa: un QR con token
                // no puede ir impreso — la tarjeta vive en una cartera, se fotografía y se
                // pierde, y un impreso no caduca. Desde el portal la paciente pide su propio
                // enlace con su correo. Mientras el portal no exista, no hay a dónde apuntar.
                'portalQr' => \Illuminate\Support\Facades\Route::has('results.portal')
                    ? app(\App\Services\QrCodeService::class)->dataUri(route('results.portal'), 160)
                    : null,
                'portalUrl' => \Illuminate\Support\Facades\Route::has('results.portal') ? route('results.portal') : null,
            ])
            // Lleva el nombre del paciente impreso: no se cachea en proxies.
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    // ── Alergias y antecedentes (los captura recepción o el médico) ──────────
    // IDOR (revisiones 23 y 28-nov-2026): toda escritura en el expediente pasa por
    // PatientPolicy::write (abrirlo y, para el médico limitado a sus asignados, atender a la
    // paciente). El gate de la ruta solo dice qué rol entra.

    public function storeAllergy(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        Gate::authorize('write', $patient);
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
        $allergy = PatientAllergy::findOrFail($id);
        Gate::authorize('write', $allergy->patient()->firstOrFail());
        $allergy->delete();

        return redirect()->back()->with('success', 'Alergia eliminada.');
    }

    public function storeAntecedent(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        Gate::authorize('write', $patient);
        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(PatientAntecedent::TYPES)),
            'description' => 'required|string',
        ]);

        $patient->antecedents()->create($validated);

        return redirect()->back()->with('success', 'Antecedente registrado.');
    }

    public function destroyAntecedent(int $id)
    {
        $antecedent = PatientAntecedent::findOrFail($id);
        Gate::authorize('write', $antecedent->patient()->firstOrFail());
        $antecedent->delete();

        return redirect()->back()->with('success', 'Antecedente eliminado.');
    }

    // ── Notas clínicas NOM-004 (solo médicos/admin; gate en la ruta) ─────────

    public function storeNote(Request $request, int $id)
    {
        $patient = Patient::findOrFail($id);
        // La ruta va fuera del grupo ver-pacientes (el médico escribe desde Procedimientos):
        // sin esto, cualquier médico escribía en el expediente de cualquier paciente. Escribir
        // pide `write` (revisión 28-nov-2026): con la pantalla Pacientes, `view` deja pasar a todos.
        Gate::authorize('write', $patient);
        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(ClinicalNote::TYPES)),
            'content' => 'required|string',
            // El procedimiento tiene que ser de ESTE paciente: si no, la nota de uno saldría en
            // los impresos del procedimiento de otro.
            'study_id' => ['nullable', \Illuminate\Validation\Rule::exists('studies', 'id')->where('patient_id', $patient->id)],
            // Si viene note_id se trata de EDITAR esa nota (versiona si está finalizada).
            'note_id' => 'nullable|exists:clinical_notes,id',
        ]);

        DB::transaction(function () use ($patient, $validated, $request) {
            if (! empty($validated['note_id'])) {
                $existing = ClinicalNote::where('id', $validated['note_id'])
                    ->where('patient_id', $patient->id)
                    ->firstOrFail();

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
                    // Borrador: se edita en sitio, y solo su AUTOR (revisión 28-nov-2026).
                    // Antes lo reescribía cualquiera que pudiera escribir en el
                    // expediente: el texto se pisaba sin versión y la autoría pasaba a quien
                    // editó. Quien no es el autor escribe su propia nota.
                    abort_unless((int) $existing->user_id === (int) Auth::id(), 403, self::SOLO_EL_AUTOR);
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
        Gate::authorize('write', $note->patient()->firstOrFail());

        if ($note->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'La nota ya está finalizada.']);
        }

        // Finalizar es firmar y sellar (NOM-004): solo el autor del borrador (revisión
        // 28-nov-2026). Antes otro médico lo sellaba con su nombre.
        abort_unless((int) $note->user_id === (int) Auth::id(), 403, self::SOLO_EL_AUTOR);

        $note->update(['finalized_at' => Carbon::now(), 'approved_by' => Auth::id()]);

        // Sello criptográfico de la nota finalizada.
        app(\App\Services\DocumentSealService::class)->sealDocument($note);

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
        Gate::authorize('write', $patient);
        $requisitosValidos = \App\Support\ChecklistPreoperatorio::requisitosConDocumento();
        $validated = $request->validate([
            'kind' => 'required|string|in:' . implode(',', array_keys(ClinicalFile::KINDS)),
            'title' => 'required|string|max:255',
            // Mismo candado que las notas (storeNote): el procedimiento tiene que ser de ESTE
            // paciente, o el adjunto de uno saldría en la pestaña Archivos del procedimiento de otro.
            'study_id' => ['nullable', \Illuminate\Validation\Rule::exists('studies', 'id')->where('patient_id', $patient->id)],
            // PDF/imagenes/DICOM, hasta el tope de config/subidas.php.
            'file' => 'required|file|max:'.\App\Support\Subidas::maxKb().'|mimes:pdf,jpg,jpeg,png,webp,dcm,dicom',
            // Requisitos del checklist preoperatorio que este documento cumple (opcional, explícito:
            // no se deduce del título). Solo los que admiten documento.
            'preop_requirements' => 'nullable|array|max:'.count($requisitosValidos),
            'preop_requirements.*' => ['string', 'distinct', \Illuminate\Validation\Rule::in(array_keys($requisitosValidos))],
        ], \App\Support\Subidas::mensajes() + [
            'preop_requirements.*.in' => 'Ese requisito del checklist no admite documento.',
        ]);

        // El procedimiento tiene que ser de ESTE paciente: con un id ajeno el documento quedaba
        // colgado del procedimiento de otra persona (y, con requisito, le marcaba su checklist).
        $study = ! empty($validated['study_id']) ? \App\Models\Study::find($validated['study_id']) : null;
        if ($study && (int) $study->patient_id !== (int) $patient->id) {
            return back()->withErrors(['study_id' => 'Ese procedimiento no es de este paciente.']);
        }

        $requisitos = array_values(array_unique($validated['preop_requirements'] ?? []));
        if ($requisitos) {
            if (! $study) {
                return back()->withErrors(['preop_requirements' => 'Un requisito del checklist se marca subiendo el documento desde su procedimiento.']);
            }
            // Marcar un requisito es afirmar algo del expediente de ESE procedimiento: lo hace quien
            // puede verlo (unidad y «solo mis asignados») y escribir (no dependencia/convenio).
            Gate::authorize('view', $study);
            abort_unless(Gate::allows('editar'), 403);
        }

        $path = \App\Support\Subidas::guardar($request->file('file'), "expedientes/{$patient->id}");

        $file = DB::transaction(function () use ($patient, $validated, $request, $path, $study, $requisitos, $requisitosValidos) {
            $file = $patient->clinicalFiles()->create([
                'study_id' => $study?->id,
                'uploaded_by' => Auth::id(),
                'kind' => $validated['kind'],
                'preop_requirements' => $requisitos ?: null,
                'title' => $validated['title'],
                'file_path' => $path,
                'mime' => $request->file('file')->getClientMimeType(),
                'size' => $request->file('file')->getSize(),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'CLINICAL_FILE_UPLOAD',
                'patient_id' => $patient->id,
                'study_id' => $study?->id,
                'description' => "Adjunto '{$file->title}' ({$file->kind}) subido al expediente #{$patient->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            // Quién marcó cada requisito y con qué documento.
            foreach ($requisitos as $clave) {
                AuditLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'PREOP_REQUIREMENT_BY_DOCUMENT',
                    'patient_id' => $patient->id,
                    'study_id' => $study->id,
                    'model_type' => ClinicalFile::class,
                    'model_id' => $file->id,
                    'description' => "Checklist preoperatorio del procedimiento #{$study->id}: «{$requisitosValidos[$clave]}» "
                        ."marcado como cumplido con el documento #{$file->id} ('{$file->title}').",
                    'new_values' => ['requisito' => $clave, 'clinical_file_id' => $file->id],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return $file;
        });

        $aviso = 'Archivo adjuntado al expediente.';
        if ($requisitos) {
            $aviso .= ' Cuenta en el checklist preoperatorio como: '
                .implode(', ', array_map(fn ($c) => $requisitosValidos[$c], $requisitos)).'.';
        }

        return redirect()->back()->with('success', $aviso);
    }

    /** Descarga/visualización autenticada del adjunto, con bitácora de acceso PHI. */
    public function downloadFile(Request $request, int $fileId)
    {
        $file = ClinicalFile::findOrFail($fileId);

        // IDOR: el adjunto hereda la autorización del expediente de su paciente.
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

        // Por partes (readStream), nunca `get()`: con archivos de cientos de MB, cargarlo entero
        // rebasa el memory_limit de PHP y la descarga muere a medias.
        return $disk->download($file->file_path, basename($file->file_path), [
            'Content-Type' => $file->mime ?? 'application/octet-stream',
        ]);
    }

    /**
     * Archivos del paciente para la pestaña "Archivos" de Procedimientos (JSON).
     * Lista TODOS los adjuntos del expediente del paciente del estudio (no solo los
     * de este procedimiento): enfermería necesita ver labs previos y documentos externos.
     */
    public function studyFiles(Request $request, \App\Models\Study $study)
    {
        // IDOR: la lista es de TODO el expediente del paciente; se alcanza por el procedimiento.
        Gate::authorize('view', $study);

        $files = ClinicalFile::with('uploader:id,name')
            ->where('patient_id', $study->patient_id)
            ->latest('id')->get()
            ->map(fn (ClinicalFile $f) => [
                'id' => $f->id,
                'kind' => $f->kind,
                'kind_label' => ClinicalFile::KINDS[$f->kind] ?? ucfirst((string) $f->kind),
                'title' => $f->title,
                'mime' => $f->mime,
                'size' => $f->size,
                'study_id' => $f->study_id,
                'uploaded_by' => $f->uploader?->name,
                'created_at' => optional($f->created_at)->toIso8601String(),
            ]);

        return response()->json(['files' => $files]);
    }

    /**
     * Adjuntar archivo al expediente desde la estación de Procedimientos.
     * Mismo contrato que storeFile(), pero resuelve el paciente desde el estudio y
     * asocia el adjunto al procedimiento; el gate es ver-interpretaciones + editar
     * (enfermería anexa labs/documentos sin necesitar ver-pacientes).
     */
    public function storeStudyFile(Request $request, \App\Models\Study $study)
    {
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'kind' => 'required|string|in:' . implode(',', array_keys(ClinicalFile::KINDS)),
            'title' => 'required|string|max:255',
            // PDF/imagenes/DICOM, mismo tope que storeFile().
            'file' => 'required|file|max:'.\App\Support\Subidas::maxKb().'|mimes:pdf,jpg,jpeg,png,webp,dcm,dicom',
        ], \App\Support\Subidas::mensajes());

        $disk = config('filesystems.uploads_disk');
        $path = \App\Support\Subidas::guardar($request->file('file'), "expedientes/{$study->patient_id}");

        $file = ClinicalFile::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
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
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Adjunto '{$file->title}' ({$file->kind}) anexado desde el procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['ok' => true, 'id' => $file->id], 201);
    }

    /** Eliminar un adjunto (gate eliminar). El borrado queda en audit_log. */
    public function destroyFile(Request $request, int $fileId)
    {
        $file = ClinicalFile::findOrFail($fileId);
        // Borrar es escribir en el expediente (PatientPolicy::write, revisión 28-nov-2026).
        Gate::authorize('write', $file->patient()->firstOrFail());
        // Revisión 28-nov-2026: el paciente no tiene unidad, el procedimiento sí. Si el adjunto
        // cuelga de uno, borrarlo es tocar ese procedimiento y lo decide StudyPolicy (unidad y
        // asignación), como el borrado de fotos, implantes y muestras.
        if ($file->study_id !== null) {
            Gate::authorize('view', $file->study()->firstOrFail());
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_FILE_DELETE',
            'patient_id' => $file->patient_id,
            'study_id' => $file->study_id,
            'description' => "Adjunto '{$file->title}' ({$file->kind}) eliminado del expediente #{$file->patient_id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        Storage::disk(config('filesystems.uploads_disk'))->delete($file->file_path);
        $file->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Impreso de una nota del expediente (historia clínica, referencia/traslado,
     * interconsulta, etc.) sobre el membrete de la clínica. Acceso a PHI auditado.
     */
    public function printNote(Request $request, int $noteId)
    {
        $note = ClinicalNote::with(['author', 'patient', 'study.doctor'])->findOrFail($noteId);

        // IDOR: el autor siempre puede imprimir su nota; cualquier otro debe alcanzar al paciente.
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

        // Historia clínica estructurada: sale en el formato de la clínica (p. 8-9), igual que
        // desde el menú Imprimir del procedimiento.
        if ($note->type === 'historia_clinica' && is_array($note->structured) && $note->structured) {
            return view('print.procedure.clinical-history', [
                'study' => $note->study, 'patient' => $note->patient, 'note' => $note,
                'schema' => \App\Support\Clinical\NoteSchema::fields('historia_clinica'), 'isBlank' => false,
            ]);
        }

        return view('print.expediente.note', [
            'note' => $note,
            'patient' => $note->patient,
            'typeLabel' => ClinicalNote::TYPES[$note->type] ?? ucfirst($note->type),
        ]);
    }
}
