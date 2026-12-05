<?php

namespace App\Http\Controllers;

use App\Models\AnesthesiaRecord;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\NursingRecord;
use App\Models\MaterialEntry;
use App\Models\MaterialStock;
use App\Models\Prescription;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\SurgicalChecklist;
use App\Support\Clinical\NoteSchema;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Documentación clínica del procedimiento (CR multimodal): anestesia,
 * checklist de cirugía segura, consentimientos y enfermería. Endpoints
 * upsert (autosave-friendly); todo queda en audit_log.
 */
class ProcedureClinicalController extends Controller
{
    /**
     * Candado de OBJETO para toda escritura de este controlador (§B-7 / familia).
     *
     * El gate de la ruta dice QUÉ puede hacer el puesto; la policy dice EN QUÉ procedimiento.
     * Sin esto, cualquiera con la pestaña podía escribir en el procedimiento de otra unidad,
     * o un médico en el de otro, con solo cambiar el número en la URL — lo que su bandeja ya
     * le oculta. Es la misma `StudyPolicy::view` que ya aplican enfermería, indicaciones y
     * recuperación: se escribe solo donde se alcanza a ver.
     */
    private function studyFor(int $studyId): Study
    {
        $study = Study::findOrFail($studyId);
        Gate::authorize('view', $study);

        return $study;
    }

    /** Upsert del registro de anestesia (uno por estudio). */
    public function upsertAnesthesia(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'asa' => 'nullable|string|max:10',
            'mallampati' => 'nullable|string|max:10',
            'fasting_hours' => 'nullable|numeric|min:0|max:99',
            'pre_assessment' => 'nullable|string',
            // NOM-006: técnica, premedicación, balance de líquidos y complicaciones.
            'technique' => 'nullable|string|in:' . implode(',', array_keys(AnesthesiaRecord::TECHNIQUES)),
            'premedication' => 'nullable|string',
            'trans_events' => 'nullable|array',
            'fluids_ml' => 'nullable|integer|min:0|max:100000',
            'blood_loss_ml' => 'nullable|integer|min:0|max:100000',
            'urine_ml' => 'nullable|integer|min:0|max:100000',
            'aldrete' => 'nullable|array',
            // Corta estancia: Caprini (tromboprofilaxis ASPS) y PADSS (alta a domicilio).
            'caprini_score' => 'nullable|integer|min:0|max:40',
            'padss' => 'nullable|array',
            'post_notes' => 'nullable|string',
            'complications' => 'nullable|string',
            // Captura estructurada (formatos de la clínica p.10 y p.19): la forma la valida
            // AnesthesiaCapture contra AnesthesiaRecord::CATALOG.
            'pre_eval' => 'nullable|array',
            'trans_setup' => 'nullable|array',
            'vitals' => 'nullable|array',
            'agents' => 'nullable|array',
            'balance' => 'nullable|array',
            'finalize' => 'nullable|boolean',
        ]);

        $record = AnesthesiaRecord::firstOrNew(['study_id' => $study->id]);

        if ($record->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'El registro de anestesia ya está finalizado (inmutable).']);
        }

        // Solo se tocan las secciones que vienen en la petición: un cliente viejo que no las
        // manda no borra lo capturado.
        $capture = new \App\Domain\Clinical\AnesthesiaCapture();
        $structured = [];
        foreach ([
            'pre_eval' => fn () => $capture::preEvalSchema(),
            'trans_setup' => fn () => $capture::transSetupSchema(),
            'vitals' => fn () => ['list', $capture::vitalsRowSchema(), 300],
            'agents' => fn () => ['list', $capture::agentRowSchema(), 200],
            'balance' => fn () => $capture::balanceSchema(),
        ] as $field => $schema) {
            if ($request->has($field)) {
                $structured[$field] = $capture->clean($request->input($field), $schema(), $field);
            }
        }
        // La gráfica es una serie de tiempo: cada renglón necesita su hora, y se guarda ordenada.
        // Un renglón que solo trae la hora («Toma +5 min» sin llenar) no es una toma.
        foreach (['vitals', 'agents'] as $series) {
            if (isset($structured[$series])) {
                $structured[$series] = array_values(array_filter($structured[$series],
                    fn ($row) => array_filter(\Illuminate\Support\Arr::except($row, ['t', 'kind']), fn ($v) => $v !== null && $v !== '')));
            }
            foreach ($structured[$series] ?? [] as $i => $row) {
                if (empty($row['t'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(["{$series}.{$i}.t" => 'Cada renglón necesita su hora.']);
                }
            }
            if (isset($structured[$series])) {
                usort($structured[$series], fn ($a, $b) => strcmp($a['t'], $b['t']));
            }
        }
        $capture->throwIfInvalid();

        // Aldrete: total server-side (5 rubros 0-2). Apto para egreso con el mínimo configurable
        // (`aldrete_alta_minimo`, 8 por omisión como pide el formato de la clínica). La serie
        // completa por intervalos vive en RecoveryRecord.
        $aldrete = $validated['aldrete'] ?? $record->aldrete;
        $aldreteTotal = null;
        if (is_array($aldrete)) {
            $aldreteTotal = (int) collect($aldrete)->only([
                'actividad', 'respiracion', 'circulacion', 'conciencia', 'saturacion',
            ])->sum(fn ($v) => max(0, min(2, (int) $v)));
        }

        // PADSS: total server-side (6 rubros 0-2; alta a domicilio con >= 9 y sin rubro en 0).
        $padss = $validated['padss'] ?? $record->padss;
        $padssTotal = null;
        if (is_array($padss)) {
            $padssTotal = (int) collect($padss)->only([
                'signos_vitales', 'deambulacion', 'nausea_vomito', 'dolor', 'sangrado', 'miccion',
            ])->sum(fn ($v) => max(0, min(2, (int) $v)));
        }

        $record->fill([
            ...collect($validated)->except(['finalize', 'aldrete', 'padss',
                'pre_eval', 'trans_setup', 'vitals', 'agents', 'balance'])->all(),
            ...$structured,
            'aldrete' => $aldrete,
            'aldrete_total' => $aldreteTotal,
            'padss' => $padss,
            'padss_total' => $padssTotal,
            'discharge_fit' => $aldreteTotal !== null ? $aldreteTotal >= \App\Models\RecoveryRecord::minScore() : null,
            'anesthesiologist_id' => $record->anesthesiologist_id ?? Auth::id(),
        ]);

        if (! empty($validated['finalize'])) {
            $record->finalized_at = Carbon::now();
            $record->approved_by = Auth::id(); // quien valida el registro
        }

        $record->save();

        if (! empty($validated['finalize'])) {
            // Los campos estructurados entran al hash: AnesthesiaRecord::SEALED_FIELDS.
            app(\App\Services\DocumentSealService::class)->sealDocument($record);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => ! empty($validated['finalize']) ? 'ANESTHESIA_FINALIZE' : 'ANESTHESIA_SAVE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => 'Registro de anestesia del estudio #' . $study->id
                . ($aldreteTotal !== null ? " (Aldrete {$aldreteTotal})" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // §B-8: ASA alto (umbral `asa_alerta_minima`, III por omisión) avisa al equipo.
        app(\App\Services\ClinicalAlertService::class)->asaHigh($study, $record->asa, Auth::id());

        return redirect()->back()->with('success', ! empty($validated['finalize'])
            ? 'Registro de anestesia finalizado.'
            : 'Registro de anestesia guardado.');
    }

    /**
     * Upsert de la Hoja de Ingreso/Admisión (una por estudio; finalizada = inmutable).
     * NOM-004 + NOM-026: responsable legal, adulto acompañante para el egreso ambulatorio
     * y constancia de entrega de Carta de Derechos y Aviso de Privacidad.
     */
    public function upsertAdmission(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'admitted_at' => 'nullable|date',
            'admission_type' => 'nullable|in:' . implode(',', array_keys(\App\Models\AdmissionRecord::ADMISSION_TYPES)),
            'service' => 'nullable|string|max:255',
            'referring_doctor' => 'nullable|string|max:255',
            'responsible_name' => 'nullable|string|max:255',
            'responsible_relationship' => 'nullable|string|max:255',
            'responsible_phone' => 'nullable|string|max:30',
            'responsible_address' => 'nullable|string|max:255',
            'companion_name' => 'nullable|string|max:255',
            'companion_phone' => 'nullable|string|max:30',
            'emergency_contact_name' => 'nullable|string|max:255',
            'emergency_contact_phone' => 'nullable|string|max:30',
            'belongings' => 'nullable|string',
            'observations' => 'nullable|string',
            'rights_card_given' => 'nullable|boolean',
            'privacy_notice_given' => 'nullable|boolean',
            'finalize' => 'nullable|boolean',
        ]);

        $record = \App\Models\AdmissionRecord::firstOrNew(['study_id' => $study->id]);

        if ($record->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'La hoja de ingreso ya está finalizada (inmutable).']);
        }

        $record->fill([
            ...collect($validated)->except('finalize')->all(),
            'patient_id' => $study->patient_id,
            'admitted_by' => $record->admitted_by ?? Auth::id(),
        ]);

        // M-010 (LFPDPPP): al marcar «entregado», la hoja queda ligada a la versión EXACTA del
        // Aviso de Privacidad / Carta de Derechos vigente en ese momento; desmarcar la suelta.
        foreach (['privacy_notice' => 'privacy_notice', 'rights_card' => 'patient_rights'] as $field => $code) {
            if (! $record->{"{$field}_given"}) {
                $record->{"{$field}_version_id"} = null;
            } elseif (! $record->{"{$field}_version_id"}) {
                $record->{"{$field}_version_id"} = \App\Models\LegalDocument::where('code', $code)
                    ->first()?->currentVersion()->id;
            }
        }

        if (! empty($validated['finalize'])) {
            $record->finalized_at = Carbon::now();
        }

        $record->save();

        if (! empty($validated['finalize'])) {
            app(\App\Services\DocumentSealService::class)->sealDocument($record);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => ! empty($validated['finalize']) ? 'ADMISSION_FINALIZE' : 'ADMISSION_SAVE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => 'Hoja de ingreso del estudio #' . $study->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', ! empty($validated['finalize'])
            ? 'Hoja de ingreso finalizada.'
            : 'Hoja de ingreso guardada.');
    }

    /**
     * Upsert del checklist de cirugía segura. Cada check guarda quién y cuándo.
     *
     * ── DESMARCAR BORRABA EL RASTRO ──────────────────────────────────────────────
     * Antes, quitar un «Sí» hacía `unset($current[$key])`: el ítem volvía al estado inicial y la
     * leyenda de autor y hora **desaparecía**. No quedaba evidencia de que estuvo marcado, ni de
     * quién lo quitó, ni cuándo.
     *
     * El checklist de la OMS es el documento que una revisión de cirugía segura pide ver, y la
     * NOM-004 exige que las correcciones en el expediente dejen constancia. Un ítem que se puede
     * desmarcar sin rastro convierte la evidencia en editable — que es exactamente lo contrario
     * de para lo que existe.
     *
     * Ahora nada se borra: cada cambio empuja el estado anterior a `history`, y quitar una
     * respuesta deja el ítem con `answer = null` y su historia intacta. El conteo de completitud
     * mira la RESPUESTA, no la existencia de la clave, para que un ítem vaciado no cuente como
     * respondido (de eso cuelga el hard-stop de la incisión).
     */
    public function upsertChecklist(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'phase' => 'required|in:sign_in,time_out,sign_out',
            'items' => 'required|array', // {clave: 'si'|'no'|'na'|null}
            'items.*' => 'nullable|in:si,no,na',
        ]);

        $checklist = SurgicalChecklist::firstOrNew(['study_id' => $study->id]);
        $phase = $validated['phase'];
        $current = $checklist->{$phase} ?? [];
        $cambios = [];

        foreach ($validated['items'] as $key => $answer) {
            if (! array_key_exists($key, SurgicalChecklist::ITEMS[$phase])) {
                continue; // solo ítems canónicos
            }
            $wasAnswer = $current[$key]['answer'] ?? null;

            if ($answer === $wasAnswer) {
                continue;
            }

            // El estado anterior no se pierde: se archiva antes de escribir el nuevo.
            $historia = $current[$key]['history'] ?? [];
            if ($wasAnswer !== null) {
                $historia[] = [
                    'answer' => $wasAnswer,
                    'by' => $current[$key]['by'] ?? null,
                    'at' => $current[$key]['at'] ?? null,
                ];
                $cambios[] = sprintf('%s: %s → %s', $key, $wasAnswer, $answer ?? 'sin respuesta');
            } else {
                $cambios[] = sprintf('%s: %s', $key, $answer ?? 'sin respuesta');
            }

            // "No" se registra igual que "Sí"/"N/A": queda respondido y auditado, pero no
            // cuenta como "done" para el hard-stop de conteo de gasas (ver Vue isChecked()).
            $current[$key] = [
                'answer' => $answer,
                'done' => $answer !== null && $answer !== 'no',
                'by' => Auth::user()?->name,
                'at' => Carbon::now()->toIso8601String(),
                'history' => $historia,
            ];
        }

        $checklist->{$phase} = $current;

        // Completo cuando los 3 momentos tienen todos sus ítems.
        $allDone = collect(['sign_in', 'time_out', 'sign_out'])->every(function ($p) use ($checklist) {
            $items = $checklist->{$p} ?? [];
            $respondidos = collect($items)->filter(fn ($i) => ($i['answer'] ?? null) !== null)->count();

            return $respondidos === count(SurgicalChecklist::ITEMS[$p]);
        });
        $checklist->completed_at = $allDone ? ($checklist->completed_at ?? Carbon::now()) : null;
        $checklist->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'SURGICAL_CHECKLIST_UPDATE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Checklist de cirugía segura ({$phase}) del estudio #{$study->id}"
                .($cambios ? ' — '.implode('; ', $cambios) : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Checklist actualizado.');
    }

    /** Crear consentimiento informado (pendiente de firma). */
    public function storeConsent(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'type' => 'required|in:' . implode(',', array_keys(ConsentForm::TYPES)),
            'content' => 'required|string',
            // Campos del formato de procedimiento invasivo de la clínica (solo ese tipo).
            'details' => 'nullable|array',
            'details.granted_by' => 'nullable|string|max:255',
            'details.urgency' => 'nullable|in:' . implode(',', array_keys(ConsentForm::URGENCIES)),
            'details.previous_diagnosis' => 'nullable|string|max:2000',
            'details.planned_procedure' => 'nullable|string|max:2000',
            'details.risks' => 'nullable|string|max:5000',
            'details.benefits' => 'nullable|string|max:5000',
            'details.alternatives' => 'nullable|string|max:5000',
        ]);

        $details = $validated['type'] === 'procedimiento'
            ? array_filter(
                array_intersect_key($validated['details'] ?? [], ConsentForm::PROCEDURE_DETAIL_FIELDS),
                fn ($v) => $v !== null && $v !== '',
            )
            : [];

        // NOM-004: el texto se COPIA al consentimiento y se anota la versión de la plantilla
        // vigente; editar la plantilla después no altera los ya emitidos.
        ConsentForm::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'created_by' => Auth::id(),
            'type' => $validated['type'],
            'content' => $validated['content'],
            'details' => $details ?: null,
            'template_version_id' => \App\Support\ConsentTemplates::currentVersion($validated['type'])?->id,
        ]);

        return redirect()->back()->with('success', 'Consentimiento generado (pendiente de firma).');
    }

    /** Marcar consentimiento como firmado (con testigo opcional). */
    public function signConsent(Request $request, int $consentId)
    {
        $consent = ConsentForm::findOrFail($consentId);
        Gate::authorize('view', $consent->study);

        if ($consent->signed_at) {
            return redirect()->back()->withErrors(['error' => 'Este consentimiento ya está firmado.']);
        }

        // NOM-004 §10.1.1: las cartas de consentimiento llevan DOS testigos.
        $validated = $request->validate([
            'witness' => 'nullable|string|max:255',
            'witness2' => 'nullable|string|max:255',
        ]);

        $consent->update([
            'signed_at' => Carbon::now(),
            'witness' => $validated['witness'] ?? null,
            'witness2' => $validated['witness2'] ?? null,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CONSENT_SIGNED',
            'patient_id' => $consent->patient_id,
            'study_id' => $consent->study_id,
            'description' => "Consentimiento '{$consent->type}' firmado" . ($consent->witness ? " (testigo: {$consent->witness})" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Consentimiento firmado.');
    }

    /**
     * Upsert de la nota quirúrgica ESTRUCTURADA (una por estudio; finalizada
     * = inmutable, patrón anestesia).
     */
    public function upsertSurgicalNote(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            // Equipo quirúrgico como FK a catálogos (hereda de AgendaQX); editable si cambió.
            'surgeon_id' => 'nullable|exists:surgeons,id',
            'assistant_surgeon_id' => 'nullable|exists:surgeons,id',
            'second_assistant_surgeon_id' => 'nullable|exists:surgeons,id',
            'anesthesiologist_id' => 'nullable|exists:anesthesiologists,id',
            'instrumentista_id' => 'nullable|exists:nurses,id',
            'circulante_id' => 'nullable|exists:nurses,id',
            'diagnosis_pre_op' => 'nullable|string|max:255',
            'diagnosis_post_op' => 'nullable|string|max:255',
            'operacion_planeada' => 'nullable|string|max:255',
            'operacion_realizada' => 'nullable|string|max:255',
            // Tiempo Qx: solo override justificado; por defecto se deriva de incisión→cierre.
            'surgery_time' => 'nullable|integer|min:0|max:5000',
            'findings' => 'nullable|string',
            'procedure_description' => 'nullable|string',
            // Hoja Médica Quirúrgica B — clasificación de herida (NOM-004).
            'wound_classification' => 'nullable|in:limpia,limpia_contaminada,contaminada',
            'smoking' => 'nullable|boolean',
            'alcoholism' => 'nullable|boolean',
            'bleeding_ml' => 'nullable|integer|min:0',
            'pathology_specimens' => 'nullable|string',
            'incidents' => 'nullable|string',
            'plan_postoperatorio' => 'nullable|string',
            'pronostico' => 'nullable|string|max:255',
            // Nota postquirúrgica (p. 21).
            'surgery_urgency' => 'nullable|in:' . implode(',', array_keys(\App\Models\SurgicalNote::URGENCY)),
            'vitals' => 'nullable|array',
            'vitals.*' => 'nullable|string|max:20',
            'instrument_count_complete' => 'nullable|boolean',
            'instrument_count_detail' => 'nullable|string|max:255',
            'trans_studies' => 'nullable|boolean',
            'trans_studies_detail' => 'nullable|string|max:255',
            'finalize' => 'nullable|boolean',
        ]);
        if (array_key_exists('vitals', $validated)) {
            $validated['vitals'] = collect($validated['vitals'] ?? [])
                ->only(array_keys(self::VITALS_FIELDS))->map(fn ($v) => trim((string) $v))->filter(fn ($v) => $v !== '')->all() ?: null;
        }

        $note = \App\Models\SurgicalNote::firstOrNew(['study_id' => $study->id]);

        if ($note->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'La nota quirúrgica ya está finalizada (inmutable).']);
        }

        // Conteo de gasas e instrumental: FUENTE ÚNICA = checklist de cirugía segura (Fase 3 / salida).
        $checklist = SurgicalChecklist::where('study_id', $study->id)->first();
        $conteoOk = isset(($checklist->sign_out ?? [])['conteo']);
        $gauzeDerived = $checklist ? ($conteoOk ? 'completo' : 'incompleto') : null;

        $note->fill([
            ...collect($validated)->except('finalize')->all(),
            'gauze_count' => $gauzeDerived,
            'created_by' => $note->created_by ?? Auth::id(),
        ]);

        if (! empty($validated['finalize'])) {
            $note->finalized_at = Carbon::now();
            $note->approved_by = Auth::id(); // quien valida la nota
        }

        $note->save();

        if (! empty($validated['finalize'])) {
            app(\App\Services\DocumentSealService::class)->sealDocument($note);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => ! empty($validated['finalize']) ? 'SURGICAL_NOTE_FINALIZE' : 'SURGICAL_NOTE_SAVE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Nota quirúrgica del estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', ! empty($validated['finalize'])
            ? 'Nota quirúrgica finalizada.'
            : 'Nota quirúrgica guardada.');
    }

    /**
     * Sincronizar el consumo REAL de insumos del estudio (persistencia del tab
     * Insumos).
     *
     * La mecánica (línea de consumo + baja de material_stock + movimiento en
     * material_entries + baja FEFO del lote) ya NO vive aquí: vive en
     * `MaterialConsumptionService`, que es la única puerta por la que se registra
     * consumo. Estaba escrita dentro de este método, así que cualquier otro
     * camino que creara consumos —un seeder, por ejemplo— dejaba el expediente
     * diciendo que se gastaron piezas mientras Inventarios seguía con las de
     * antes y la bitácora en cero. Y la baja por LOTE no existía en ninguna
     * parte: `material_lots` solo crecía con las entradas.
     *
     * Lo que SÍ se queda aquí es la bitácora de auditoría: necesita IP y user
     * agent de la petición, que son cosa de quien atiende al usuario.
     */
    public function syncMaterials(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'items' => 'present|array',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            // 19-oct: «avance» guarda sin mover inventario; «terminado» descuenta y cierra.
            // Sin `mode` se comporta como siempre (sincroniza sin cerrar).
            'mode' => 'nullable|in:avance,terminado',
        ]);
        $mode = $validated['mode'] ?? null;

        // 5-dic-2026: la hoja cerrada no se toca, venga o no `mode`. La revisión vive en
        // `exigirHojaAbierta()`, dentro de cada transacción que escribe y con el estudio bloqueado.

        if ($mode === 'avance') {
            // AVANCE: solo se guarda lo capturado. Ni almacén, ni cuenta del paciente, ni
            // bitácora de inventario: el procedimiento sigue y las cantidades pueden cambiar.
            DB::transaction(function () use ($study, $validated, $request) {
                $this->exigirHojaAbierta($study);
                $study->update(['materials_draft' => array_values(array_map(fn ($i) => [
                    'material_id' => (int) $i['material_id'], 'quantity' => (float) $i['quantity'],
                ], $validated['items']))]);
                AuditLog::create([
                    'user_id' => Auth::id(), 'action' => 'STUDY_MATERIALS_DRAFT',
                    'patient_id' => $study->patient_id, 'study_id' => $study->id,
                    'description' => 'Avance de consumo guardado (sin descontar) en estudio #'.$study->id.' ('.count($validated['items']).' insumos)',
                    'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                ]);
            });

            return redirect()->back()->with('success', 'Avance guardado. El inventario se descuenta al marcar «Procedimiento terminado».');
        }

        $resultado = ['movidos' => 0, 'caducados' => []];

        // Existencia insuficiente: el servicio RECHAZA en vez de recortar en
        // silencio. Se traduce a un error de formulario para que el usuario lea
        // qué falta y cuánto hay. Nada quedó guardado: el servicio valida todos
        // los renglones antes de escribir el primero.
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($study, $validated, $request, $mode, &$resultado) {
                // Primero el candado del estudio y la revisión del cierre; sin esto, un PUT
                // sin `mode` (o con `items: []`) sobre una hoja cerrada volvía a mover almacén y cuenta.
                $this->exigirHojaAbierta($study);

                $resultado = app(\App\Services\MaterialConsumptionService::class)
                    ->sync($study, $validated['items'], Auth::id());

                // F2 · El consumo se refleja en la CUENTA DESGLOSADA del procedimiento (cargo
                // por material; devolver o quitar la línea anula su cargo). En la misma
                // transacción: o quedan inventario y cuenta, o ninguno. No hace nada si el
                // estudio ya se pagó o se cobra en paquete (StudyAccountService).
                app(\App\Services\StudyAccountService::class)->syncFromConsumption($study, Auth::id());

                // Consumo de producto CADUCADO: se avisa y queda en bitácora, pero NO
                // se bloquea. El procedimiento ya ocurrió; frenar el registro por un
                // dato de caducidad mal capturado deja el expediente incompleto, que
                // es peor. Lo que no puede pasar es que nadie se entere.
                foreach ($resultado['caducados'] as $caducado) {
                    AuditLog::create([
                        'user_id' => Auth::id(),
                        'action' => 'STUDY_MATERIALS_EXPIRED_USE',
                        'patient_id' => $study->patient_id,
                        'study_id' => $study->id,
                        'description' => "Consumo de producto CADUCADO en estudio #{$study->id}: "
                            . "{$caducado['name']} (caducó {$caducado['expiry']})",
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                    ]);
                }

                AuditLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'STUDY_MATERIALS_SYNC',
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'description' => 'Consumo de insumos del estudio #' . $study->id
                        . ' (' . count($validated['items']) . ' insumos)',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                if ($mode === 'terminado') {
                    // Cierre: lo capturado ya es lo realmente usado. Las charolas en uso pasan a «por
                    // esterilizar» (vuelven a CEYE); cada una deja su movimiento «procedimiento
                    // terminado» en la bitácora (18-nov-2026). Va en la MISMA transacción que el
                    // consumo: antes iba en otra y, entre las dos, otra petición podía
                    // volver a sincronizar una hoja que estaba por cerrarse.
                    $study->update(['materials_draft' => null, 'materials_closed_at' => now(), 'materials_closed_by' => Auth::id()]);
                    \App\Models\SurgicalTray::whereIn('id', $study->trays()->pluck('surgical_trays.id'))
                        ->where('status', 'en_uso')->get()
                        ->each(fn ($tray) => $tray->changeStatus('por_esterilizar', 'uso_terminado', ['study_id' => $study->id]));
                }
            });
        } catch (\App\Exceptions\InsufficientStockException $e) {
            // Queda constancia del intento: un consumo que no cuadra con la
            // existencia casi siempre significa una entrada sin capturar, y esa
            // señal se pierde si el rechazo solo se ve en pantalla.
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_MATERIALS_REJECTED',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => 'Consumo RECHAZADO por existencia insuficiente en estudio #'
                    . $study->id . ': ' . $e->getMessage(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->back()->withErrors(['items' => $e->getMessage()]);
        }

        if ($mode === 'terminado') {
            AuditLog::create([
                'user_id' => Auth::id(), 'action' => 'STUDY_MATERIALS_CLOSED',
                'patient_id' => $study->patient_id, 'study_id' => $study->id,
                'description' => 'Procedimiento terminado: consumo cerrado en estudio #'.$study->id,
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }

        $aviso = $resultado['caducados'] === []
            ? ''
            : ' ATENCIÓN: se registró consumo de producto CADUCADO ('
                . implode(', ', array_column($resultado['caducados'], 'name')) . '). Quedó en bitácora.';

        // Reposición automática: el consumo es EL momento en que la existencia
        // cruza el mínimo, así que es el momento de proponer la compra. Fuera de
        // la transacción del expediente y sin propagar fallos: la nota clínica ya
        // está guardada y no se tira por una orden de compra.
        $ordenes = $resultado['movidos'] > 0
            ? app(\App\Services\PurchaseOrderAutomationService::class)
                ->generarSiProcede((int) $study->branch_id, Auth::id())
            : 0;

        $reposicion = $ordenes > 0
            ? ' Se generaron ' . $ordenes . ' orden(es) de compra en borrador por mínimo de existencias.'
            : '';

        return redirect()->back()->with('success', ($mode === 'terminado'
            ? 'Procedimiento terminado: consumo cerrado y stock actualizado.'
            : 'Consumo de insumos guardado y stock actualizado.') . $aviso . $reposicion);
    }

    /**
     * 5-dic-2026: una hoja de insumos cerrada es inmutable hasta «Reabrir consumo» con
     * motivo. Se llama DENTRO de la transacción que va a escribir: bloquea la fila del estudio
     * (`lockForUpdate`) y lee el cierre de la base, no del modelo que se cargó al inicio de la
     * petición, para que un cierre o una sincronización simultáneos no se crucen. Si está cerrada,
     * la excepción deshace la transacción y Laravel regresa a la pantalla con el error en `items`.
     */
    private function exigirHojaAbierta(Study $study): void
    {
        $actual = Study::whereKey($study->id)->lockForUpdate()->firstOrFail(['id', 'materials_closed_at']);

        if ($actual->materials_closed_at) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'items' => 'El consumo de este procedimiento ya se cerró el '.$actual->materials_closed_at->format('d/m/Y H:i')
                    .'. Para corregirlo, primero «Reabrir consumo».',
            ]);
        }
    }

    /**
     * Insumo o medicamento ADICIONAL de recuperación o piso (04-nov-2026): descuenta del almacén y
     * entra a la cuenta en el acto, con su área y quién lo indicó. Se puede aunque el consumo del
     * quirófano ya esté cerrado (es justo para lo que pasa después).
     */
    public function storeSupplyAddition(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);
        $data = $request->validate([
            'material_id' => 'required|integer|exists:materials,id',
            'quantity' => 'required|numeric|min:0.01|max:9999',
            'area' => 'required|in:'.implode(',', array_keys(\App\Models\StudySupplyAddition::AREAS)),
            'ordered_by' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:255',
        ], [], ['material_id' => 'insumo', 'quantity' => 'cantidad', 'area' => 'área', 'ordered_by' => 'quién lo indicó']);

        try {
            app(\App\Services\StudySupplyService::class)->registrar($study, \App\Models\Material::findOrFail($data['material_id']),
                (float) $data['quantity'], $data['area'], $data['ordered_by'] ?? null, $data['notes'] ?? null, Auth::id());
        } catch (\App\Exceptions\InsufficientStockException $e) {
            return redirect()->back()->withErrors(['adicional' => $e->getMessage()]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->withErrors(['adicional' => collect($e->errors())->flatten()->first()]);
        }

        return redirect()->back()->with('success', 'Adicional registrado: se descontó del almacén y se cargó a la cuenta.');
    }

    /** Anular un adicional (devuelve la existencia y anula su cargo; no se borra). */
    public function voidSupplyAddition(Request $request, \App\Models\StudySupplyAddition $addition)
    {
        $this->studyFor((int) $addition->study_id);
        $data = $request->validate(['reason' => 'required|string|min:3|max:255'], ['reason.required' => 'Escribe el motivo: un adicional no se borra, se anula.']);

        try {
            app(\App\Services\StudySupplyService::class)->anular($addition, $data['reason'], Auth::id());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->withErrors(['adicional' => collect($e->errors())->flatten()->first()]);
        }

        return redirect()->back()->with('success', 'Adicional anulado: la existencia regresó al almacén y su cargo quedó anulado.');
    }

    /** Reabrir un consumo cerrado para corregirlo (queda en bitácora). */
    public function reopenMaterials(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);
        $data = $request->validate(['reason' => 'required|string|min:3|max:255'], ['reason.required' => 'Escribe por qué se reabre.']);
        if (! $study->materials_closed_at) {
            return redirect()->back();
        }
        $study->update(['materials_closed_at' => null, 'materials_closed_by' => null]);
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'STUDY_MATERIALS_REOPENED',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => 'Consumo REABIERTO en estudio #'.$study->id.': '.$data['reason'],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Consumo reabierto. Al terminar, vuelve a marcar «Procedimiento terminado».');
    }

    /**
     * Ligar una charola a la cirugía. Queda fija la carga de esterilización con que salió
     * (trazabilidad paciente ↔ carga) y la charola pasa a «en uso». Sus consumibles los agrega
     * la pantalla como renglones editables del consumo.
     */
    public function attachTray(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);
        $data = $request->validate(['tray_id' => 'required|exists:surgical_trays,id']);
        $tray = \App\Models\SurgicalTray::findOrFail($data['tray_id']);

        if ($study->materials_closed_at) {
            return redirect()->back()->withErrors(['items' => 'El consumo ya se cerró: reábrelo para agregar charolas.']);
        }
        if ($tray->status !== 'disponible' || ! $tray->active) {
            return redirect()->back()->withErrors(['items' => "La charola {$tray->code} no está disponible (".(\App\Models\SurgicalTray::STATUSES[$tray->status] ?? $tray->status).').']);
        }
        if ($tray->isExpired()) {
            // Vigencia por método (vapor 30 días, plasma 365): petición de CEYE del 18-nov-2026.
            return redirect()->back()->withErrors(['items' => "La charola {$tray->code} caducó el "
                .$tray->sterile_until->format('d/m/Y H:i')
                .' ('.($tray->sterilization_method ?? 'vapor').', '.\App\Models\SterilizationLoad::shelfLifeDays($tray->sterilization_method)
                .' días de vigencia): no está disponible, hay que esterilizarla de nuevo.']);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($study, $tray) {
            $study->trays()->syncWithoutDetaching([$tray->id => ['sterilization_load_id' => $tray->last_sterilization_load_id, 'added_by' => Auth::id()]]);
            if ($tray->last_sterilization_load_id) {
                // La trazabilidad carga → procedimiento que CEYE ya usaba.
                \App\Models\SterilizationLoad::find($tray->last_sterilization_load_id)?->studies()->syncWithoutDetaching([$study->id]);
            }
            $tray->changeStatus('en_uso', 'asignada', [
                'study_id' => $study->id, 'sterilization_load_id' => $tray->last_sterilization_load_id,
                'method' => $tray->sterilization_method, 'sterile_until' => $tray->sterile_until,
            ]);
        });
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'STUDY_TRAY_ATTACHED', 'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Charola {$tray->code} ligada al procedimiento #{$study->id}".($tray->last_sterilization_load_id ? " (carga #{$tray->last_sterilization_load_id})" : ' (sin carga registrada)'),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Charola {$tray->code} agregada. Ajusta las cantidades de lo que realmente se use.");
    }

    /** Quitar una charola ligada por error (antes de cerrar el consumo): vuelve a disponible. */
    public function detachTray(Request $request, int $studyId, int $trayId)
    {
        $study = $this->studyFor($studyId);
        if ($study->materials_closed_at) {
            return redirect()->back()->withErrors(['items' => 'El consumo ya se cerró: reábrelo para quitar charolas.']);
        }
        $tray = \App\Models\SurgicalTray::findOrFail($trayId);
        \Illuminate\Support\Facades\DB::transaction(function () use ($study, $tray) {
            $study->trays()->detach($tray->id);
            if ($tray->status === 'en_uso') {
                $tray->changeStatus('disponible', 'liberada', ['study_id' => $study->id]);
            }
        });
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'STUDY_TRAY_DETACHED', 'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Charola {$tray->code} retirada del procedimiento #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Charola {$tray->code} quitada.");
    }

    /** Agregar diagnóstico CIE al procedimiento (patrón Exclie: código+título). */
    public function storeDiagnosis(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);
        $validated = $request->validate([
            'cie_code' => 'nullable|string|max:20',
            'cie_title' => 'required|string|max:255',
            'kind' => 'required|in:' . implode(',', array_keys(\App\Models\StudyDiagnosis::KINDS)),
            'is_primary' => 'nullable|boolean',
        ]);

        $study->diagnoses()->create([...$validated, 'created_by' => Auth::id()]);

        return redirect()->back()->with('success', 'Diagnóstico agregado.');
    }

    public function destroyDiagnosis(int $id)
    {
        $diagnosis = \App\Models\StudyDiagnosis::findOrFail($id);
        Gate::authorize('view', $diagnosis->study);
        $diagnosis->delete();

        return redirect()->back()->with('success', 'Diagnóstico eliminado.');
    }

    /** Asignar cama al paciente del estudio (libera la anterior si la hay). */
    public function assignBed(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);
        $validated = $request->validate(['bed_id' => 'required|exists:beds,id']);

        $bed = \App\Models\Bed::findOrFail($validated['bed_id']);
        if ($bed->status !== 'disponible') {
            return redirect()->back()->withErrors(['error' => "La cama {$bed->name} no está disponible."]);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($study, $bed) {
            // Liberar cama previa del estudio (si existe).
            $current = $study->currentBedAssignment;
            if ($current) {
                $current->update(['released_at' => Carbon::now()]);
                $current->bed->update(['status' => 'limpieza']);
            }
            \App\Models\BedAssignment::create([
                'bed_id' => $bed->id,
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'assigned_by' => Auth::id(),
                'assigned_at' => Carbon::now(),
            ]);
            $bed->update(['status' => 'ocupada']);
        });

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'BED_ASSIGN',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Cama {$bed->name} asignada al estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Cama {$bed->name} asignada.");
    }

    /** Liberar la cama del estudio (alta de recuperación). */
    public function releaseBed(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);
        $current = $study->currentBedAssignment;

        if (! $current) {
            return redirect()->back()->withErrors(['error' => 'El estudio no tiene cama asignada.']);
        }

        $current->update(['released_at' => Carbon::now()]);
        $current->bed->update(['status' => 'limpieza']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'BED_RELEASE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Cama {$current->bed->name} liberada (estudio #{$study->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Cama liberada (pasa a limpieza).');
    }

    /** Secciones de la hoja de enfermería que son UNA por cirugía (13-nov-2026) y su nombre para los avisos. */
    private const NURSING_SINGLE_RECORDS = ['intraop' => 'trans-operatorio', 'short_stay' => 'de corta estancia'];

    /** Registrar hoja de enfermería del turno. */
    public function storeNursing(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'shift' => 'nullable|string|max:20',
            'vitals' => 'nullable|array',
            'meds_administered' => 'nullable|array',
            'liquids' => 'nullable|array',
            'scales' => 'nullable|array',
            'observations' => 'nullable|string',
            // Registro de Enfermería en el Transoperatorio (NOM-004): conteo de material textil e
            // instrumental, validación de esterilización, eventos adversos, entrega de turno.
            'intraop' => 'nullable|array',
            // Enfermería en corta estancia + time-out (p. 18).
            'short_stay' => 'nullable|array',
            // Solo para CORREGIR un registro único ya capturado (ver abajo).
            'intraop_motivo_correccion' => 'nullable|string|max:500',
            'short_stay_motivo_correccion' => 'nullable|string|max:500',
        ]);
        $motivos = [];
        foreach (array_keys(self::NURSING_SINGLE_RECORDS) as $campo) {
            $motivos[$campo] = trim((string) ($validated["{$campo}_motivo_correccion"] ?? ''));
            unset($validated["{$campo}_motivo_correccion"]);
        }

        // La cuenta de materiales y textiles se TOTALIZA aquí (inicio + intermedio) y se marca
        // si el final no cuadra: el número que se imprime no lo teclea nadie. Una sección que
        // llega vacía (el formulario manda la forma en blanco) se guarda como null: antes se
        // guardaba la forma vacía y el impreso perioperatorio la tomaba como «la» cuenta.
        $con = [
            'intraop' => NoteSchema::hasContent($validated['intraop'] ?? []),
            'short_stay' => NoteSchema::hasContent($validated['short_stay'] ?? []),
        ];
        $validated['intraop'] = $con['intraop'] ? \App\Support\Clinical\NursingIntraop::normalize($validated['intraop']) : null;
        $validated['short_stay'] = $con['short_stay'] ? \App\Support\Clinical\NursingShortStay::normalize($validated['short_stay']) : null;

        // El trans-operatorio y el de corta estancia son UNO por cirugía (la clínica, simulacro
        // del 13-nov-2026: «todo lo de quirófano suele hacerse solo una vez»). Otra hoja del turno
        // no los repite; uno posterior solo entra como CORRECCIÓN con motivo y el anterior se
        // conserva (NOM-004).
        $corrige = [];
        DB::transaction(function () use ($study, &$validated, $con, $motivos, &$corrige) {
            Study::whereKey($study->id)->lockForUpdate()->first();
            foreach (self::NURSING_SINGLE_RECORDS as $campo => $nombre) {
                if (! $con[$campo]) {
                    continue;
                }
                $previo = NursingRecord::where('study_id', $study->id)->orderByDesc('id')->get(['id', $campo, 'created_at'])
                    ->first(fn ($r) => NoteSchema::hasContent($r->{$campo} ?? []));
                if (! $previo) {
                    continue;
                }
                if ($motivos[$campo] === '') {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        $campo => "El registro {$nombre} de esta cirugía ya se capturó el ".$previo->created_at->format('d/m/Y H:i')
                            .'. Es uno solo por cirugía: para cambiarlo usa «Corregir» e indica el motivo.',
                    ]);
                }
                $corrige[$campo] = $previo->id;
                $validated[$campo]['correccion'] = ['motivo' => $motivos[$campo], 'corrige_hoja' => $previo->id];
            }

            NursingRecord::create([
                ...$validated,
                'study_id' => $study->id,
                'nurse_id' => Auth::id(),
            ]);
        });

        $notas = collect($corrige)->map(fn ($hoja, $campo) => ' — corrige el registro '.self::NURSING_SINGLE_RECORDS[$campo]
            ." de la hoja #{$hoja}. Motivo: {$motivos[$campo]}")->implode('');
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'NURSING_RECORD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Hoja de enfermería ({$validated['shift']}) del estudio #{$study->id}{$notas}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', $corrige ? 'Registro corregido; el anterior se conserva.' : 'Hoja de enfermería registrada.');
    }

    // ── Expediente Quirúrgico: notas NOM-004 por estudio (ingreso/preop/postop/evolución) ──

    /** Tipos de nota del Expediente Quirúrgico editables desde /interpretations. */
    public const EXPEDIENTE_QX_NOTE_TYPES = ['historia_clinica', 'ingreso', 'pre_operatoria', 'post_operatoria', 'evolucion', 'egreso'];

    /** Escalas «Bueno / Regular / Malo» de la historia clínica (p. 8). */
    private const BRM = ['bueno' => 'Bueno', 'regular' => 'Regular', 'malo' => 'Malo'];

    private const TIPO_CIRUGIA = ['programada' => 'Programada', 'urgencia' => 'Urgencia'];

    /**
     * Esquemas de campos por tipo de nota (NOM-004-SSA3-2012). Cada campo:
     * {key, label, type, …}. Tipos y su forma de valor: ver `App\Support\Clinical\NoteSchema`
     * (text, textarea, date, vitals, choice, checks, yesno, yesno_table, fields). Dirige el
     * formulario en la UI (NoteSchemaField.vue), el saneo server-side y la composición del
     * texto canónico que se sella. Las secciones siguen el papel de la clínica (p. 8-26).
     */
    public const NOTE_SCHEMAS = [
        // Historia clínica (formato de la clínica p. 8-9; NOM-004 §6.1).
        'historia_clinica' => [
            ['key' => 'fecha_elaboracion', 'label' => 'Fecha de elaboración del documento', 'type' => 'date'],
            ['key' => 'generales', 'label' => 'Datos generales', 'type' => 'fields', 'items' => [
                'ocupacion' => 'Ocupación', 'escolaridad' => 'Escolaridad',
                'estado_civil' => 'Estado civil', 'religion' => 'Religión',
            ]],
            ['key' => 'nivel_socioeconomico', 'label' => 'Nivel socioeconómico', 'type' => 'choice', 'options' => self::BRM],
            ['key' => 'nivel_cultural', 'label' => 'Nivel cultural', 'type' => 'choice', 'options' => self::BRM],
            ['key' => 'estado_nutricional', 'label' => 'Estado nutricional', 'type' => 'choice', 'options' => self::BRM],
            ['key' => 'heredofamiliares', 'label' => 'I. Antecedentes hereditarios y familiares', 'type' => 'textarea'],
            ['key' => 'personales_patologicos', 'label' => 'II. Antecedentes personales patológicos', 'type' => 'yesno_table', 'items' => [
                'enfermedades_infancia' => 'Enfermedades de la infancia', 'vacunas_recientes' => 'Vacunas recientes',
                'hospitalizaciones_previas' => 'Hospitalizaciones previas', 'cirugias_previas' => 'Cirugías previas',
                'transfusiones_previas' => 'Transfusiones previas', 'alergias' => 'Alergias', 'fracturas' => 'Fracturas',
                'diabetes' => 'Diabetes', 'cardiopatias' => 'Cardiopatías', 'hipertension' => 'Hipertensión arterial',
                'cancer' => 'Cáncer', 'nefropatias' => 'Nefropatías', 'otras' => 'Otras enfermedades',
            ]],
            ['key' => 'toxicomanias', 'label' => 'III. Antecedentes personales no patológicos — hábitos', 'type' => 'yesno_table', 'detail' => false,
                'cols' => ['por_dia' => '¿Cuántos por día?', 'tiempo' => 'Tiempo'],
                'items' => ['alcoholismo' => 'Alcoholismo', 'tabaquismo' => 'Tabaquismo', 'drogas' => 'Uso de drogas'],
            ],
            ['key' => 'no_patologicos', 'label' => 'III. Antecedentes personales no patológicos', 'type' => 'yesno_table', 'detail' => false, 'items' => [
                'alimentacion_normal' => 'Alimentación normal', 'vivienda_adecuada' => 'Vivienda adecuada',
                'funcion_motora_normal' => 'Función motora normal', 'funcion_psicologica_normal' => 'Función psicológica normal',
            ]],
            // El grupo sanguíneo del PACIENTE vive en `patients.blood_type`; aquí se precarga de
            // ahí y queda como lo que el médico asentó en esta historia.
            ['key' => 'grupo_sanguineo', 'label' => 'Grupo sanguíneo y Rh', 'type' => 'text'],
            ['key' => 'no_patologicos_otros', 'label' => 'Otros antecedentes no patológicos', 'type' => 'textarea'],
            ['key' => 'gineco_obstetricos', 'label' => 'IV. Antecedentes gineco-obstétricos', 'type' => 'fields', 'items' => [
                'gestas' => 'Gestas', 'partos' => 'Partos', 'abortos' => 'Abortos', 'cesareas' => 'Cesáreas',
                'menarca' => 'Menarca (años de edad)', 'fum' => 'Fecha última menstruación', 'ivsa' => 'IVSA',
                'ultimo_papanicolaou' => 'Fecha último Papanicolaou', 'metodo_planificacion' => 'Método de planificación familiar',
                'otros' => 'Otros antecedentes gineco-obstétricos',
            ]],
            ['key' => 'ciclo_menstrual', 'label' => 'IV. Ciclo menstrual', 'type' => 'yesno_table', 'detail' => false, 'items' => [
                'ciclos_regulares' => 'Ciclos menstruales regulares', 'polimenorrea' => 'Polimenorrea',
                'hipermenorrea' => 'Hipermenorrea', 'dismenorrea' => 'Dismenorrea',
            ]],
            ['key' => 'padecimiento_actual', 'label' => 'Padecimiento actual', 'type' => 'textarea'],
            ['key' => 'aparatos_sistemas', 'label' => 'V. Interrogatorio por aparatos y sistemas', 'type' => 'fields', 'long' => true, 'items' => [
                'respiratorio_cardiovascular' => 'Respiratorio / Cardiovascular', 'digestivo' => 'Digestivo',
                'endocrino' => 'Endocrino', 'musculo_esqueletico' => 'Músculo-esquelético',
                'genito_urinario' => 'Genito-urinario', 'hematopoyetico_linfatico' => 'Hematopoyético-linfático',
                'piel_anexos' => 'Piel y anexos', 'neurologico_psiquiatrico' => 'Neurológico y psiquiátrico',
            ]],
            ['key' => 'signos_vitales', 'label' => 'VI. Exploración física — signos vitales', 'type' => 'vitals'],
            ['key' => 'exploracion_fisica', 'label' => 'VI. Exploración física', 'type' => 'fields', 'long' => true, 'items' => [
                'habitus_exterior' => 'Habitus exterior', 'piel_anexos' => 'Piel y anexos',
                'cabeza_cuello' => 'Cabeza y cuello', 'torax' => 'Tórax', 'abdomen' => 'Abdomen',
                'genitales' => 'Genitales', 'extremidades' => 'Extremidades', 'sistema_nervioso' => 'Sistema nervioso',
            ]],
            ['key' => 'estudios_previos', 'label' => 'VII. Estudios de imagen / exámenes de laboratorio previos a su ingreso', 'type' => 'textarea'],
            ['key' => 'diagnosticos', 'label' => 'VIII. Diagnóstico(s)', 'type' => 'textarea'],
            ['key' => 'observaciones', 'label' => 'IX. Observaciones y comentarios', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §7.1 Nota de ingreso
        'ingreso' => [
            ['key' => 'signos_vitales', 'label' => 'Signos vitales', 'type' => 'vitals'],
            ['key' => 'padecimiento_actual', 'label' => 'Resumen del interrogatorio / padecimiento actual', 'type' => 'textarea'],
            ['key' => 'exploracion_fisica', 'label' => 'Exploración física y estado mental', 'type' => 'textarea'],
            ['key' => 'estudios', 'label' => 'Resultados de estudios auxiliares', 'type' => 'textarea'],
            ['key' => 'diagnosticos', 'label' => 'Diagnósticos de ingreso', 'type' => 'textarea'],
            ['key' => 'tratamiento', 'label' => 'Plan / tratamiento', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §7.2 Nota preoperatoria
        'pre_operatoria' => [
            // Formato de referencia p. 11: tipo de cirugía, signos vitales y factores de riesgo.
            ['key' => 'tipo_cirugia', 'label' => 'Tipo de cirugía', 'type' => 'choice', 'options' => self::TIPO_CIRUGIA],
            ['key' => 'signos_vitales', 'label' => 'Signos vitales', 'type' => 'vitals'],
            ['key' => 'diagnostico', 'label' => 'Diagnóstico', 'type' => 'textarea'],
            ['key' => 'plan_quirurgico', 'label' => 'Plan quirúrgico', 'type' => 'textarea'],
            ['key' => 'tipo_intervencion', 'label' => 'Tipo de intervención quirúrgica', 'type' => 'text'],
            ['key' => 'riesgo_quirurgico', 'label' => 'Riesgo quirúrgico (ASA / Goldman)', 'type' => 'text'],
            ['key' => 'factores_riesgo', 'label' => 'Atención a factores de riesgo', 'type' => 'checks', 'items' => [
                'tabaquismo' => 'Tabaquismo', 'alcoholismo' => 'Alcoholismo',
            ]],
            ['key' => 'cuidados_preoperatorios', 'label' => 'Cuidados y plan terapéutico preoperatorios', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §7.2 Nota de evolución (mínimo una por día)
        'evolucion' => [
            ['key' => 'signos_vitales', 'label' => 'Signos vitales', 'type' => 'vitals'],
            ['key' => 'evolucion', 'label' => 'Evolución y actualización del cuadro clínico', 'type' => 'textarea'],
            ['key' => 'estudios', 'label' => 'Resultados relevantes de estudios auxiliares', 'type' => 'textarea'],
            ['key' => 'diagnosticos', 'label' => 'Diagnósticos', 'type' => 'textarea'],
            ['key' => 'tratamiento', 'label' => 'Tratamiento e indicaciones médicas (dosis, vía, periodicidad)', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §8.4 Nota postoperatoria (la técnica detallada vive además en "Notas Qx")
        'post_operatoria' => [
            ['key' => 'tipo_cirugia', 'label' => 'Tipo de cirugía', 'type' => 'choice', 'options' => self::TIPO_CIRUGIA],
            ['key' => 'signos_vitales', 'label' => 'Signos vitales', 'type' => 'vitals'],
            ['key' => 'diagnostico_preoperatorio', 'label' => 'Diagnóstico preoperatorio', 'type' => 'text'],
            ['key' => 'operacion_planeada', 'label' => 'Operación planeada', 'type' => 'text'],
            ['key' => 'operacion_realizada', 'label' => 'Operación realizada', 'type' => 'text'],
            ['key' => 'diagnostico_postoperatorio', 'label' => 'Diagnóstico postoperatorio', 'type' => 'text'],
            ['key' => 'tecnica_quirurgica', 'label' => 'Descripción de la técnica quirúrgica', 'type' => 'textarea'],
            ['key' => 'hallazgos', 'label' => 'Hallazgos transoperatorios', 'type' => 'textarea'],
            ['key' => 'gasas_compresas', 'label' => 'Reporte de gasas y compresas', 'type' => 'text'],
            ['key' => 'conteo_instrumental', 'label' => 'Instrumental quirúrgico (conteo completo)', 'type' => 'yesno'],
            ['key' => 'sangrado', 'label' => 'Cuantificación de sangrado / transfusiones', 'type' => 'text'],
            ['key' => 'incidentes', 'label' => 'Incidentes y accidentes', 'type' => 'textarea'],
            // Antes texto libre: las notas viejas guardaron una cadena y se imprimen tal cual.
            ['key' => 'estudios_transoperatorios', 'label' => 'Estudios de servicios auxiliares transoperatorios', 'type' => 'yesno'],
            ['key' => 'estado_postquirurgico', 'label' => 'Estado postquirúrgico inmediato', 'type' => 'textarea'],
            ['key' => 'plan_postoperatorio', 'label' => 'Plan de manejo postoperatorio', 'type' => 'textarea'],
            ['key' => 'envio_patologia', 'label' => 'Envío de piezas a patología', 'type' => 'text'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §8.9 Nota de egreso/alta + NOM-026 (cirugía mayor ambulatoria)
        'egreso' => [
            // Formato de la clínica p. 26, en su orden.
            ['key' => 'planificacion_alta', 'label' => 'Planificación del alta: a su egreso el paciente requerirá', 'type' => 'yesno_table', 'detail' => false, 'items' => [
                'cama_especial' => 'Cama especial', 'aparatos_ortopedicos' => 'Aparatos ortopédicos',
                'andador' => 'Andador', 'muletas_baston' => 'Muletas / bastón', 'silla_ruedas' => 'Silla de ruedas',
                'silla_ruedas_bano' => 'Uso de silla de ruedas durante el baño', 'apoyo_cuidadores' => 'Apoyo de cuidadores',
                'otros' => 'Otros',
            ]],
            ['key' => 'motivo_egreso', 'label' => 'Motivo del egreso (mejoría / alta voluntaria / traslado)', 'type' => 'text'],
            ['key' => 'estado_alta', 'label' => 'Estado de alta', 'type' => 'choice', 'options' => [
                'estable' => 'Estable', 'delicado' => 'Delicado', 'grave' => 'Grave', 'defuncion' => 'Defunción',
            ]],
            ['key' => 'diagnosticos_finales', 'label' => 'Diagnósticos finales', 'type' => 'textarea'],
            ['key' => 'resumen_evolucion', 'label' => 'Resumen de la evolución y estado actual', 'type' => 'textarea'],
            ['key' => 'manejo_estancia', 'label' => 'Manejo durante la estancia', 'type' => 'textarea'],
            ['key' => 'problemas_pendientes', 'label' => 'Problemas clínicos pendientes', 'type' => 'textarea'],
            ['key' => 'plan_tratamiento', 'label' => 'Plan de manejo y tratamiento', 'type' => 'textarea'],
            ['key' => 'medicamentos_egreso', 'label' => 'Medicamentos administrados y prescritos al egreso', 'type' => 'textarea'],
            ['key' => 'recomendaciones', 'label' => 'Recomendaciones para vigilancia ambulatoria y datos de alarma', 'type' => 'textarea'],
            ['key' => 'factores_riesgo', 'label' => 'Atención de factores de riesgo', 'type' => 'checks', 'items' => [
                'tabaquismo' => 'Tabaquismo', 'alcoholismo' => 'Alcoholismo', 'otras_adicciones' => 'Otras adicciones',
            ]],
            ['key' => 'acompanante', 'label' => 'Adulto responsable que acompaña al egreso (NOM-026)', 'type' => 'text'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
            ['key' => 'causa_muerte', 'label' => 'En caso de defunción, causa de muerte', 'type' => 'text'],
        ],
    ];

    public const VITALS_FIELDS = [
        'ta' => 'TA', 'fc' => 'FC', 'fr' => 'FR', 'temp' => 'Temp', 'spo2' => 'SpO₂', 'peso' => 'Peso', 'talla' => 'Talla',
    ];

    /**
     * Upsert de una nota clínica NOM-004 ligada al estudio. Las notas con esquema (ingreso/preop/
     * postop) se capturan ESTRUCTURADAS; el `content` se compone server-side para sellar/imprimir.
     * Borrador = edita en sitio; finalizada = nueva versión en el grupo.
     */
    public function storeClinicalNote(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', self::EXPEDIENTE_QX_NOTE_TYPES),
            'content' => 'nullable|string',
            'structured' => 'nullable|array',
            'note_id' => 'nullable|exists:clinical_notes,id',
        ]);

        $type = $validated['type'];
        $hasSchema = array_key_exists($type, self::NOTE_SCHEMAS);
        // Saneo al esquema: solo se guarda (y se sella) lo que el formato admite.
        $structured = $hasSchema ? NoteSchema::sanitize($type, $validated['structured'] ?? []) : null;
        $content = $hasSchema
            ? NoteSchema::compose($type, $structured)
            : trim((string) ($validated['content'] ?? ''));

        if ($content === '') {
            return redirect()->back()->withErrors(['error' => 'La nota está vacía.']);
        }

        DB::transaction(function () use ($study, $validated, $request, $type, $content, $structured) {
            if (! empty($validated['note_id'])) {
                $existing = ClinicalNote::where('id', $validated['note_id'])
                    ->where('study_id', $study->id)->firstOrFail();

                if ($existing->finalized_at) {
                    // NOM-004: finalizada inmutable → nueva versión en el mismo grupo.
                    $existing->update(['is_current' => null]);
                    ClinicalNote::create([
                        'patient_id' => $study->patient_id,
                        'study_id' => $study->id,
                        'user_id' => Auth::id(),
                        'type' => $existing->type,
                        'content' => $content,
                        'structured' => $structured,
                        'note_group' => $existing->note_group,
                        'is_current' => true,
                        'version' => $existing->version + 1,
                    ]);
                    $action = 'NOTE_NEW_VERSION';
                } else {
                    // Borrador: solo su AUTOR lo edita (revisión 28-nov-2026).
                    // Antes cualquiera que alcanzara el procedimiento lo reescribía en sitio y la
                    // autoría pasaba a él. Corregir una FINALIZADA (arriba) no cambia.
                    abort_unless((int) $existing->user_id === (int) Auth::id(), 403,
                        'Este borrador es de otro autor: solo quien lo escribió lo edita. Escriba su propia nota.');
                    $existing->update(['content' => $content, 'structured' => $structured, 'user_id' => Auth::id()]);
                    $action = 'NOTE_UPDATE_DRAFT';
                }
            } else {
                ClinicalNote::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'type' => $type,
                    'content' => $content,
                    'structured' => $structured,
                    'note_group' => (string) Str::uuid(),
                    'is_current' => true,
                    'version' => 1,
                ]);
                $action = 'NOTE_CREATE';
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => "Nota clínica ({$type}) del estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Nota guardada.');
    }

    // ── Kárdex de Enfermería (hoja de administración de medicamentos, formato ISEM) ──

    /** Vías de administración (catálogo para el select del kárdex). */
    public const KARDEX_ROUTES = ['Oral', 'IV', 'IM', 'SC', 'Sublingual', 'Tópica', 'Inhalada', 'Rectal', 'Oftálmica', 'Ótica', 'Nasal'];

    /** Encabezado del kárdex (dieta / fórmula / notas). El resto se deriva del expediente. */
    public function saveKardex(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'diet' => 'nullable|string|max:255',
            'formula' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            // Signos vitales del encabezado (p. 13): FC, FR, Temp, T/A, SatO2, dextrostix.
            'vitals' => 'nullable|array',
            'vitals.*' => 'nullable|string|max:20',
        ]);
        if (array_key_exists('vitals', $validated)) {
            $validated['vitals'] = collect($validated['vitals'] ?? [])->only(array_keys(NursingKardex::VITALS))
                ->map(fn ($v) => trim((string) $v))->filter(fn ($v) => $v !== '')->all() ?: null;
        }

        NursingKardex::updateOrCreate(
            ['study_id' => $study->id],
            [...$validated, 'patient_id' => $study->patient_id, 'updated_by' => Auth::id()],
        );

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'KARDEX_HEADER_SAVE',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Encabezado de kárdex del estudio #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Kárdex actualizado.');
    }

    /** Agrega un renglón de medicamento al kárdex (lo crea si no existe). */
    public function addKardexMed(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'administered_on' => 'nullable|date',
            'medication' => 'required|string|max:255',
            'dose' => 'nullable|string|max:255',
            'frequency' => 'nullable|string|max:100',
            'route' => 'nullable|string|max:100',
            'schedule' => 'nullable|string|max:255',
            'shift_morning' => 'nullable|boolean',
            'shift_evening' => 'nullable|boolean',
            'shift_night' => 'nullable|boolean',
            'observations' => 'nullable|string|max:500',
        ]);

        $kardex = NursingKardex::firstOrCreate(
            ['study_id' => $study->id],
            ['patient_id' => $study->patient_id, 'updated_by' => Auth::id()],
        );

        $kardex->meds()->create([...$validated, 'created_by' => Auth::id()]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'KARDEX_MED_ADD',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Medicamento '{$validated['medication']}' agregado al kárdex del estudio #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Medicamento agregado al kárdex.');
    }

    /** Suspende/reactiva un renglón del kárdex (no se borra para conservar trazabilidad). */
    public function toggleKardexMed(Request $request, int $medId)
    {
        $med = NursingKardexMed::findOrFail($medId);
        $study = $med->kardex->study;
        Gate::authorize('view', $study);
        if ($med->voided_at) {
            return back()->withErrors(['kardex' => 'El renglón está anulado: no se puede suspender ni reactivar.']);
        }

        $med->update(['suspended' => ! $med->suspended]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => $med->suspended ? 'KARDEX_MED_SUSPEND' : 'KARDEX_MED_RESUME',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => ($med->suspended ? 'Suspendido' : 'Reactivado') . " renglón #{$med->id} del kárdex ('{$med->medication}') — estudio #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', $med->suspended ? 'Medicamento suspendido.' : 'Medicamento reactivado.');
    }

    /**
     * Anula un renglón del kárdex capturado por error: queda tachado, con quién, cuándo y por qué.
     *
     * Antes era un borrado físico sin bitácora (hasta el 31-oct-2026). El kárdex es la orden de
     * ministración; lo que se escribió ahí es parte del expediente (NOM-004) y no desaparece. El
     * asiento de `audit_log` guarda el renglón tal como estaba, por si la fila se perdiera.
     */
    public function voidKardexMed(Request $request, int $medId)
    {
        $med = NursingKardexMed::findOrFail($medId);
        $study = $med->kardex->study;
        Gate::authorize('view', $study);

        $data = $request->validate(['reason' => 'required|string|min:3|max:255']);
        if ($med->voided_at) {
            return back()->withErrors(['reason' => 'El renglón ya estaba anulado.']);
        }

        $med->update(['voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $data['reason']]);

        $renglon = collect([$med->medication, $med->dose, $med->route, $med->frequency, $med->schedule])
            ->filter(fn ($v) => filled($v))->implode(' · ');
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'KARDEX_MED_VOID',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Anulación del renglón #{$med->id} del kárdex ({$renglon}): {$data['reason']} — estudio #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Renglón anulado (queda en el kárdex con su motivo).');
    }

    // ── Expediente Quirúrgico: RECETAS médicas (versionadas NOM-004 + selladas) ──

    /**
     * Upsert de una receta del estudio. Borrador = edita en sitio; finalizada = nueva versión.
     *
     * ── RECETA CONTROLADA (COFEPRIS, decisión de producto del 29-ago-2026) ────────────────
     * Esta MISMA receta es la receta controlada cuando alguno de sus renglones apunta a un
     * producto del catálogo con fracción I, II o III del art. 226 LGS. No hay un módulo de
     * recetas paralelo, y no lo habrá: dos tablas de recetas serían dos verdades sobre lo que
     * se le prescribió al paciente, y la que no alimentara el libro de control es justo la
     * que una revisión encontraría.
     *
     * Lo que el renglón controlado exige DE MÁS, y por qué cada cosa:
     *   · `material_id` — el producto del catálogo. Sin él, el sistema no sabe de qué
     *     fracción es lo que se recetó: el texto libre que escribe el médico no lo dice.
     *   · `quantity_num` — la cantidad como NÚMERO. El renglón ya traía `quantity`, pero es
     *     texto libre («1 caja c/20 tabletas»), que es lo que el paciente lee y lo que el
     *     médico escribe. Un libro de control necesita sumar, y una receta controlada exige
     *     la cantidad con letra: las dos cosas necesitan un número, no una frase.
     *   · `doctor_id` con cédula — una receta de controlado sin cédula profesional del médico
     *     no es una receta válida. La cédula NO se captura aquí: se toma del módulo de
     *     médicos credencializados (`doctors.professional_id`), y si ese médico no la tiene
     *     capturada, el rechazo dice exactamente eso y a dónde ir.
     *
     * El ASIENTO en el libro se escribe al FINALIZAR, no al guardar el borrador: un borrador
     * se edita diez veces antes de existir como documento y diez asientos de la misma receta
     * volverían el libro inservible. La receta finalizada es inmutable y sellada (NOM-004).
     */
    public function upsertPrescription(Request $request, int $studyId)
    {
        $study = $this->studyFor($studyId);

        $validated = $request->validate([
            'diagnosis' => 'nullable|string|max:255',
            'indications' => 'nullable|string',
            'items' => 'present|array|min:1',
            'items.*.medication' => 'required|string|max:255',
            'items.*.presentation' => 'nullable|string|max:255',
            'items.*.dose' => 'nullable|string|max:255',
            'items.*.route' => 'nullable|string|max:100',
            'items.*.frequency' => 'nullable|string|max:255',
            'items.*.duration' => 'nullable|string|max:255',
            'items.*.quantity' => 'nullable|string|max:100',
            'items.*.instructions' => 'nullable|string|max:500',
            // Enlace al catálogo de productos: lo que permite saber la fracción COFEPRIS.
            'items.*.material_id' => 'nullable|integer|exists:materials,id',
            // Cantidad numérica (obligatoria solo para los renglones controlados; ver abajo).
            'items.*.quantity_num' => 'nullable|numeric|min:0|max:99999',
            // Médico credencializado que firma; de ahí sale la cédula profesional.
            'doctor_id' => 'nullable|integer|exists:doctors,id',
            // Folio del recetario especial COFEPRIS. Se CAPTURA, no se genera: el sistema no
            // emite ese talonario y no va a inventar un folio oficial.
            'special_recipe_folio' => 'nullable|string|max:60',
            'discharge_instructions' => 'nullable|array',
            'discharge_instructions.diet' => 'nullable|string|max:1000',
            'discharge_instructions.activity' => 'nullable|string|max:1000',
            'discharge_instructions.wound_care' => 'nullable|string|max:1000',
            'discharge_instructions.warning_signs' => 'nullable|string|max:1000',
            'discharge_instructions.follow_up' => 'nullable|string|max:255',
            'discharge_instructions.emergency_contact' => 'nullable|string|max:255',
            'prescription_id' => 'nullable|exists:prescriptions,id',
            'finalize' => 'nullable|boolean',
        ]);

        $finalize = ! empty($validated['finalize']);
        $payloadCols = ['diagnosis', 'indications', 'discharge_instructions', 'items'];

        // Lo ADICIONAL de la receta controlada se exige ANTES de escribir nada: si falta la
        // cantidad o la cédula, no queda media receta guardada esperando a que alguien
        // recuerde completarla. Devuelve los materiales I–III para no volver a consultarlos.
        $controlados = $this->exigirRequisitosDeControlados($validated);

        DB::transaction(function () use ($study, $validated, $request, $finalize, $payloadCols, $controlados) {
            $current = null;
            if (! empty($validated['prescription_id'])) {
                $current = Prescription::where('id', $validated['prescription_id'])
                    ->where('study_id', $study->id)->firstOrFail();
            }

            if ($current && ! $current->finalized_at) {
                // Borrador: edita en sitio.
                $current->fill([
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'indications' => $validated['indications'] ?? null,
                    'discharge_instructions' => $validated['discharge_instructions'] ?? null,
                    'items' => $validated['items'],
                    'user_id' => Auth::id(),
                ]);
                if ($finalize) {
                    $current->finalized_at = Carbon::now();
                    $current->approved_by = Auth::id();
                }
                $current->save();
                $rx = $current;
                $action = $finalize ? 'PRESCRIPTION_FINALIZE' : 'PRESCRIPTION_UPDATE_DRAFT';
            } elseif ($current && $current->finalized_at) {
                // NOM-004: finalizada inmutable → nueva versión en el mismo grupo.
                $current->update(['is_current' => null]);
                $rx = Prescription::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'indications' => $validated['indications'] ?? null,
                    'discharge_instructions' => $validated['discharge_instructions'] ?? null,
                    'items' => $validated['items'],
                    'note_group' => $current->note_group,
                    'is_current' => true,
                    'version' => $current->version + 1,
                    'finalized_at' => $finalize ? Carbon::now() : null,
                    'approved_by' => $finalize ? Auth::id() : null,
                ]);
                $action = $finalize ? 'PRESCRIPTION_FINALIZE' : 'PRESCRIPTION_NEW_VERSION';
            } else {
                $rx = Prescription::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'indications' => $validated['indications'] ?? null,
                    'discharge_instructions' => $validated['discharge_instructions'] ?? null,
                    'items' => $validated['items'],
                    'note_group' => (string) Str::uuid(),
                    'is_current' => true,
                    'version' => 1,
                    'finalized_at' => $finalize ? Carbon::now() : null,
                    'approved_by' => $finalize ? Auth::id() : null,
                ]);
                $action = $finalize ? 'PRESCRIPTION_FINALIZE' : 'PRESCRIPTION_CREATE';
            }

            // ── Receta controlada (COFEPRIS) ─────────────────────────────────────────
            // Se asignan aquí y no en las tres ramas de arriba: son los mismos tres datos
            // para el borrador, la corrección y la versión nueva, y triplicarlos es como se
            // consiguen las tres ramas que divergen.
            $rx->doctor_id = $validated['doctor_id'] ?? $rx->doctor_id;
            $rx->special_recipe_folio = $validated['special_recipe_folio'] ?? $rx->special_recipe_folio;

            // El FOLIO es el número de receta que el libro de control cita. Se asigna al
            // FINALIZAR —un borrador no es un documento— y una sola vez. Una versión nueva
            // estrena folio propio porque es otro papel el que sale a la calle.
            if ($finalize && ! $rx->folio) {
                $rx->folio = sprintf('RX-%s-%06d', ($rx->finalized_at ?? Carbon::now())->format('Y'), $rx->id);
            }
            $rx->save();

            if ($finalize) {
                app(\App\Services\DocumentSealService::class)->sealDocument($rx);

                // El asiento del libro solo lo deja la receta FINALIZADA (ver cabecera del
                // método). El servicio es idempotente por (receta, producto).
                if ($controlados !== []) {
                    $asientos = app(\App\Services\ControlledSubstanceBookService::class)
                        ->asentarReceta($rx, $validated['items'], $study);

                    if ($asientos !== []) {
                        AuditLog::create([
                            'user_id' => Auth::id(),
                            'action' => 'CONTROLLED_BOOK_ENTRY',
                            'patient_id' => $study->patient_id,
                            'study_id' => $study->id,
                            'description' => 'Libro de control: '.count($asientos).' asiento(s) por la receta '.$rx->folio,
                            'ip_address' => $request->ip(),
                            'user_agent' => $request->userAgent(),
                        ]);
                    }
                }
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => "Receta médica del estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', $finalize
            ? 'Receta finalizada (inmutable; correcciones crearán una nueva versión).'
            : 'Receta guardada.');
    }

    /**
     * Exige lo ADICIONAL de una receta de medicamento controlado (fracción I–III del art. 226
     * LGS) y devuelve los materiales controlados que trae, para no volver a consultarlos.
     *
     * Se corre ANTES de abrir la transacción: si algo falta, no queda media receta guardada.
     *
     * ⚠️ Lo que aquí se exige es SOLO lo que este repo puede sostener con evidencia: la
     * clasificación por fracción (verificada en `App\Enums\CofeprisFraction`) y que I–III
     * exigen libro de control. Deliberadamente NO se inventan requisitos de formato oficial
     * que nadie ha confirmado con la clínica — el folio del recetario especial COFEPRIS, por
     * ejemplo, se deja como campo opcional a capturar y el impreso lo rotula como pendiente,
     * en vez de bloquear la receta con una regla que quizá no aplique a este establecimiento.
     *
     * @param  array<string, mixed>  $validated
     * @return array<int, \App\Models\Material>
     */
    private function exigirRequisitosDeControlados(array $validated): array
    {
        $libro = app(\App\Services\ControlledSubstanceBookService::class);
        $controlados = $libro->materialesControladosDe($validated['items'] ?? []);

        if ($controlados === []) {
            return [];
        }

        $errores = [];

        // 1. Cantidad NUMÉRICA por renglón controlado. El libro suma y la receta la imprime
        //    con letra: las dos cosas necesitan un número, no «1 caja c/20 tabletas».
        foreach (($validated['items'] ?? []) as $i => $item) {
            $materialId = isset($item['material_id']) ? (int) $item['material_id'] : null;
            if (! $materialId || ! isset($controlados[$materialId])) {
                continue;
            }
            if ((float) ($item['quantity_num'] ?? 0) <= 0) {
                $errores["items.{$i}.quantity_num"] =
                    'La cantidad es obligatoria y debe ser un número: «'.$controlados[$materialId]->name
                    .'» es fracción '.($controlados[$materialId]->fraction()?->label() ?? '?')
                    .' y su cantidad va al libro de control y con letra en la receta.';
            }
        }

        // 2. Médico credencializado CON CÉDULA. Una receta de controlado sin cédula
        //    profesional no es una receta válida. La cédula se lee del módulo de médicos
        //    (`doctors.professional_id`): no se captura aquí ni se duplica.
        $doctor = ! empty($validated['doctor_id'])
            ? \App\Models\Doctor::find((int) $validated['doctor_id'])
            : null;

        if (! $doctor) {
            $errores['doctor_id'] = 'Seleccione al médico que prescribe: una receta de medicamento controlado '
                .'(fracción I–III) debe identificar al médico y su cédula profesional.';
        } elseif (trim((string) $doctor->professional_id) === '') {
            $errores['doctor_id'] = 'El Dr(a). '.$doctor->name.' no tiene cédula profesional capturada en Médicos. '
                .'Sin cédula no puede firmar una receta de medicamento controlado.';
        }

        if ($errores !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errores);
        }

        return $controlados;
    }
}
