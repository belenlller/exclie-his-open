<?php

namespace App\Http\Controllers;

use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\CredentialRequest;
use App\Models\CredentialRequestDocument;
use App\Models\Doctor;
use App\Models\Nurse;
use App\Support\CatalogoPersonal;
use App\Support\LigaFichaCuenta;
use App\Support\Subidas;
use App\Support\ViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * REVISIÓN de las solicitudes de credencialización — la cerradura de la puerta pública.
 *
 * Aquí es donde una solicitud deja de ser un formulario y se vuelve una persona del sistema. Al
 * aprobar: se crea (o se completa) el expediente credencializado en `doctors` con TODO lo que
 * capturó, y de ahí su reflejo en cirujanos, anestesiólogos o patólogos (`CatalogoPersonal`);
 * enfermería entra a su catálogo con sus datos de contacto. Los documentos se COPIAN al
 * expediente del médico con el tipo equivalente, sin volver a subirlos. Y se le crea (o liga)
 * su cuenta de acceso con el puesto que le toca (26-oct: antes no se creaba, y lo aprobado no
 * llegaba a todas las listas).
 *
 * Los datos bancarios y fiscales de la solicitud van tras la misma vista que en `doctors`
 * (`medicos.bancarios`): un documento no puede ser más público que el campo que contiene.
 *
 * Listar, aprobar y rechazar es SOLO de administración (gate `es-admin`):
 * aprobar da de alta una cuenta de acceso y muestra su contraseña temporal, y las cuentas las
 * da de alta administración. Antes bastaba `gestionar-medicos`, que también tienen Admisión,
 * Recepción, Técnico, Capturista y Administrativo.
 */
class CredentialRequestController extends Controller
{
    public function index(Request $request): Response
    {
        $this->soloAdministracion($request);

        $estado = $request->input('estado', 'pendiente');
        $estado = array_key_exists($estado, CredentialRequest::STATUSES) ? $estado : 'pendiente';

        $solicitudes = CredentialRequest::withCount('documents')
            ->where('status', $estado)
            ->orderByDesc('submitted_at')
            ->limit(200)
            ->get()
            ->map(fn (CredentialRequest $s) => [
                'id' => $s->id,
                'kind' => $s->kind,
                'kind_label' => $s->kindLabel(),
                'name' => $s->name,
                'email' => $s->email,
                'specialty' => $s->specialty,
                'cedula_federal' => $s->cedula_federal,
                'documents_count' => $s->documents_count,
                'submitted_at' => $s->submitted_at?->format('d/m/Y H:i'),
                'status' => $s->status,
                'status_label' => $s->statusLabel(),
            ]);

        return Inertia::render('Medicos/Solicitudes', [
            'solicitudes' => $solicitudes,
            'estado' => $estado,
            'estados' => collect(CredentialRequest::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'conteos' => CredentialRequest::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(Request $request, CredentialRequest $solicitud): Response
    {
        $solicitud->load(['documents', 'reviewer:id,name', 'doctor:id,name', 'nurse:id,name', 'anesthesiologist:id,name']);
        $veBancarios = $this->veBancarios($request);

        $ficha = $solicitud->toArray();
        if ($veBancarios) {
            $ficha = array_merge($ficha, $solicitud->only(CredentialRequest::CAMPOS_SENSIBLES));
        }

        $documentos = $solicitud->documents
            ->filter(fn ($d) => $veBancarios || ! $d->esSensible())
            ->map(fn (CredentialRequestDocument $d) => [
                'id' => $d->id,
                'type' => $d->type,
                'type_label' => $d->typeLabel(),
                'side' => $d->side,
                'original_name' => $d->original_name,
                'size_kb' => (int) round($d->size_bytes / 1024),
            ])->values();

        return Inertia::render('Medicos/Solicitud', [
            'solicitud' => $ficha,
            'kindLabel' => $solicitud->kindLabel(),
            'statusLabel' => $solicitud->statusLabel(),
            'documentos' => $documentos,
            'faltantes' => $solicitud->faltantesParaAprobar(),
            'polizaCubre' => $solicitud->polizaCubre(),
            'coberturaMinima' => CredentialRequest::COBERTURA_MINIMA_RC,
            'puedeVerBancarios' => $veBancarios,
            'puedeResolver' => $solicitud->status === 'pendiente',
            // En la hora del sistema: `submitted_at` en el arreglo va en UTC y la pantalla
            // marcaba 15:19 una solicitud que llegó a las 09:19.
            'recibida' => $solicitud->submitted_at?->format('d/m/Y H:i'),
            'resuelta' => $solicitud->reviewed_at?->format('d/m/Y H:i'),
            // Lo que la clínica puede subir por la persona mientras la solicitud está pendiente.
            'tiposDocumento' => collect($this->tiposQueSube($request, $solicitud))
                ->map(fn ($label, $value) => [
                    'value' => $value,
                    'label' => $label,
                    'ambosLados' => in_array($value, CredentialRequestDocument::AMBOS_LADOS, true),
                ])->values(),
            'tiposFaltantes' => $solicitud->documentosFaltantes(),
        ]);
    }

    /**
     * La clínica sube un documento que la persona no subió (05-nov: el médico de la solicitud #4
     * mandó quince documentos pero no su fotografía, y sin fotografía no se puede aprobar ni, por
     * lo tanto, crearle su cuenta). Lo recibe por correo o WhatsApp, o se la toma en recepción, y
     * lo agrega aquí.
     *
     * Solo AGREGA: lo que subió la persona no se reemplaza ni se borra. Solo mientras está
     * pendiente: ya aprobada, los documentos viven en la ficha del médico y se suben ahí. Y queda
     * en la bitácora quién lo agregó, porque ese documento no lo subió la persona.
     */
    public function storeDocument(Request $request, CredentialRequest $solicitud)
    {
        abort_unless($solicitud->status === 'pendiente', 422,
            'Esta solicitud ya fue resuelta: los documentos nuevos se suben en la ficha del médico.');

        $tipos = $this->tiposQueSube($request, $solicitud);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys($tipos))],
            'side' => ['nullable', Rule::in(['frente', 'reverso'])],
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg,webp', 'max:'.Subidas::maxKb()],
        ], Subidas::mensajes() + [
            'type.required' => 'Elige qué documento es.',
            'type.in' => 'Ese documento no aplica a esta solicitud.',
            'file.mimes' => 'Formato no admitido. Sube PDF, Word (DOC/DOCX) o una imagen (JPG, PNG, WEBP).',
        ]);

        // El lado solo tiene sentido en los que la carta pide «ambos lados».
        $lado = in_array($data['type'], CredentialRequestDocument::AMBOS_LADOS, true) ? ($data['side'] ?? 'frente') : null;

        $archivo = $request->file('file');
        $ruta = Subidas::guardar($archivo, "credential-requests/{$solicitud->id}");

        $doc = $solicitud->documents()->create([
            'type' => $data['type'],
            'side' => $lado,
            'file_path' => $ruta,
            'original_name' => $archivo->getClientOriginalName(),
            'mime' => $archivo->getMimeType(),
            'size_bytes' => (int) $archivo->getSize(),
        ]);

        $this->bitacora($request, 'CREDENTIAL_REQUEST_DOC_ADDED',
            "Documento «{$doc->typeLabel()}»".($lado ? " ({$lado})" : '')." agregado por la clínica a la solicitud #{$solicitud->id}.");

        $faltan = $solicitud->load('documents')->faltantesParaAprobar();

        return back()->with('success', "Se agregó «{$doc->typeLabel()}». "
            .($faltan ? 'Todavía falta: '.implode('; ', $faltan).'.' : 'Ya se puede aprobar.'));
    }

    public function download(Request $request, CredentialRequest $solicitud, CredentialRequestDocument $document)
    {
        abort_unless($document->credential_request_id === $solicitud->id, 404);
        abort_if($document->esSensible() && ! $this->veBancarios($request), 403);

        $this->bitacora($request, 'CREDENTIAL_REQUEST_DOC_VIEW', "Documento «{$document->typeLabel()}» de la solicitud #{$solicitud->id}");

        return Storage::disk($this->uploadsDisk())->download($document->file_path, $document->original_name);
    }

    /**
     * APROBAR: la solicitud se vuelve catálogo.
     *
     * Se aprueba CON LO QUE LA PERSONA MANDÓ (05-nov, el responsable del producto: «se tienen que guardar con lo que
     * pongan»; si no, el médico no se guarda y no usa la plataforma). Si falta algo de lo mínimo
     * (título, cédula, identificación, fotografía), la pantalla lo dice y pide confirmar
     * (`con_faltantes`); lo que faltó queda escrito en las notas de la revisión y en la
     * bitácora, y se sube después en la ficha del médico. Sin la confirmación se sigue negando,
     * para que nadie apruebe sin haber visto qué falta. Y la coincidencia por cédula
     * es a propósito: si ya existe un médico con esa cédula federal, se COMPLETA ese expediente en
     * vez de crear un duplicado (BT-005 enseñó lo que cuesta un catálogo con la misma persona dos
     * veces).
     */
    public function approve(Request $request, CredentialRequest $solicitud)
    {
        $this->soloAdministracion($request);
        abort_unless($solicitud->status === 'pendiente', 422, 'Esta solicitud ya fue resuelta.');

        $solicitud->load('documents');

        $faltan = $solicitud->faltantesParaAprobar();
        if ($faltan && ! $request->boolean('con_faltantes')) {
            return back()->withErrors(['aprobar' => 'Falta: '.implode('; ', $faltan).'. Para aprobar así, confirma «Aprobar con lo que mandó».']);
        }

        $data = $request->validate([
            'branch_id' => ['nullable', 'exists:branches,id'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($faltan) {
            $data['review_notes'] = trim('Aprobada con faltantes: '.implode('; ', $faltan).'. '.($data['review_notes'] ?? ''));
        }

        $temporal = null;
        // Cuenta con la que quedó la ficha quirúrgica (false = no aplica: enfermería, patología).
        $cuentaDeLaFicha = false;
        DB::transaction(function () use ($solicitud, $data, $request, &$temporal, &$cuentaDeLaFicha) {
            $branchId = $data['branch_id'] ?? $request->user()->branch_id;

            if ($solicitud->esMedico()) {
                $doctor = $this->expedienteDesde($solicitud);
                $solicitud->doctor_id = $doctor->id;

                // Una sola fuente (26-oct): el expediente alimenta el catálogo que le toca
                // —cirujanos, anestesiólogos o patólogos— y de ahí todas las listas del sistema.
                $miembro = CatalogoPersonal::sincronizarMedico($doctor, $branchId);
                if ($miembro instanceof Anesthesiologist) {
                    $solicitud->anesthesiologist_id = $miembro->id;
                }

                $this->copiarDocumentos($solicitud, $doctor);
            } else {
                $enfermera = ($solicitud->cedula_federal ? Nurse::where('professional_id', $solicitud->cedula_federal)->first() : null)
                    ?? \App\Support\NombrePersona::buscar(Nurse::all(), $solicitud->name)
                    ?? new Nurse();
                $enfermera->forceFill([
                    'name' => $solicitud->name,
                    'professional_id' => $solicitud->cedula_federal ?: $enfermera->professional_id,
                    'specialty' => $solicitud->specialty ?: ($enfermera->specialty ?: 'Enfermería'),
                    'branch_id' => $enfermera->exists ? $enfermera->branch_id : $branchId,
                    'email' => $enfermera->email ?: $solicitud->email,
                    'phone' => $enfermera->phone ?: $solicitud->phone,
                    'birth_date' => $enfermera->birth_date ?: $solicitud->birth_date,
                    'address' => $enfermera->address ?: $solicitud->address,
                    'university' => $enfermera->university ?: $solicitud->university,
                    'cedula_estatal' => $enfermera->cedula_estatal ?: $solicitud->cedula_estatal,
                    'credential_request_id' => $solicitud->id,
                    'active' => true,
                ])->save();
                $solicitud->nurse_id = $enfermera->id;
                $miembro = $enfermera;
            }

            // Cuenta de acceso: la persona aprobada entra al sistema con su puesto. Si ya tenía
            // usuario con ese correo, se liga ese; si no, se crea con contraseña temporal.
            [$usuario, $temporal] = CatalogoPersonal::cuentaPara(
                $solicitud->kind, $solicitud->name, $solicitud->email, $solicitud->cedula_federal, $branchId,
            );
            // Cirujano o anestesiólogo: su ficha NO se liga a la cuenta del correo. Se liga sola
            // a la cuenta activa con su cédula (`LigaFichaCuenta`): al crearse la cuenta de
            // arriba ya quedó. El 29-nov una solicitud llegó con el correo de un administrador y
            // la ficha del médico quedó ligada a esa cuenta: sus cirugías nacían a nombre del
            // administrador y él no las veía.
            if ($miembro && in_array(get_class($miembro), LigaFichaCuenta::CATALOGOS, true)) {
                $ligada = $miembro->refresh()->user_id;
                $cuentaDeLaFicha = $ligada !== null ? (int) $ligada : null;
            } elseif ($miembro && Schema::hasColumn($miembro->getTable(), 'user_id') && ! $miembro->user_id) {
                // Solo donde el catálogo guarda la cuenta: `pathologists` no tiene `user_id`, y
                // escribirlo ahí tronaba con 500 y deshacía la aprobación entera (05-nov: la
                // solicitud #2, de anatomía patológica, no se podía aprobar).
                $miembro->forceFill(['user_id' => $usuario->id])->save();
            }
            $solicitud->user_id = $usuario->id;

            $solicitud->forceFill([
                'status' => 'aprobada',
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'review_notes' => $data['review_notes'] ?? null,
            ])->save();
        });

        $this->bitacora($request, 'CREDENTIAL_REQUEST_APPROVED',
            "Solicitud #{$solicitud->id} ({$solicitud->kindLabel()}) aprobada: {$solicitud->name}. "
            .($solicitud->doctor_id ? "Expediente médico #{$solicitud->doctor_id}. " : '')
            .($solicitud->nurse_id ? "Enfermería #{$solicitud->nurse_id}. " : '')
            ."Usuario #{$solicitud->user_id}".($temporal ? ' (nuevo).' : ' (ya existía, se ligó).')
            .($faltan ? ' Aprobada con faltantes: '.implode('; ', $faltan).'.' : ''));

        $mensaje = "Solicitud aprobada. {$solicitud->name} ya está en todos los catálogos del sistema.";
        if ($faltan) {
            $mensaje .= ' Quedó anotado que faltó: '.implode('; ', $faltan).'; súbelo en su ficha (Médicos › Documentos) cuando llegue.';
        }
        $mensaje .= $temporal
            ? " Su usuario es {$solicitud->email} y su contraseña temporal es {$temporal} — entréguesela; no se vuelve a mostrar. La cambia en Configuración › Contraseña."
            : ($cuentaDeLaFicha === false || $cuentaDeLaFicha === (int) $solicitud->user_id
                ? " Ya tenía usuario ({$solicitud->email}); se ligó a su ficha."
                : " Ya había un usuario con el correo {$solicitud->email}, pero no tiene su cédula: no se ligó a su ficha.");
        if ($cuentaDeLaFicha === null) {
            $mensaje .= ' Su ficha quirúrgica quedó SIN cuenta: no verá sus cirugías hasta que una cuenta activa tenga su cédula (Configuración › Usuarios); entonces se liga sola.';
        } elseif ($cuentaDeLaFicha !== false && $cuentaDeLaFicha !== (int) $solicitud->user_id) {
            $mensaje .= ' Su ficha quirúrgica se ligó a la cuenta activa que tiene su cédula.';
        }

        return redirect()->route('medicos.solicitudes.show', $solicitud)->with('success', $mensaje);
    }

    public function reject(Request $request, CredentialRequest $solicitud)
    {
        $this->soloAdministracion($request);
        abort_unless($solicitud->status === 'pendiente', 422, 'Esta solicitud ya fue resuelta.');

        $data = $request->validate([
            'review_notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], ['review_notes.required' => 'Rechazar exige decir por qué: la persona tiene derecho a saberlo.']);

        $solicitud->forceFill([
            'status' => 'rechazada',
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'],
        ])->save();

        $this->bitacora($request, 'CREDENTIAL_REQUEST_REJECTED',
            "Solicitud #{$solicitud->id} ({$solicitud->kindLabel()}) rechazada: {$solicitud->name}. Motivo: {$data['review_notes']}");

        return redirect()->route('medicos.solicitudes.show', $solicitud)->with('success', 'Solicitud rechazada.');
    }

    // ── Ayudantes ────────────────────────────────────────────────────────────

    /**
     * Defensa en profundidad: la ruta ya exige `can:es-admin`, pero si alguien mueve la ruta o
     * le quita el middleware, aprobar seguiría creando cuentas y mostrando su contraseña.
     */
    private function soloAdministracion(Request $request): void
    {
        abort_unless($request->user()?->can('es-admin'), 403,
            'Solo administración lista, aprueba o rechaza las solicitudes de registro.');
    }

    /** El expediente credencializado que corresponde a la solicitud: existente por cédula, o nuevo. */
    private function expedienteDesde(CredentialRequest $s): Doctor
    {
        // Por cédula; si no, por NOMBRE (el directorio médico dio de alta expedientes sin
        // cédula el 25-sep): sin esto, aprobar a alguien del directorio lo duplicaría.
        $doctor = ($s->cedula_federal ? Doctor::where('professional_id', $s->cedula_federal)->first() : null)
            ?? \App\Support\NombrePersona::buscar(Doctor::whereNull('professional_id')->orWhere('professional_id', '')->get(), $s->name)
            ?? new Doctor();

        // Se completa lo vacío; lo que la clínica ya escribió a mano no se pisa.
        $valores = [
            'name' => $s->name,
            'doctor_type' => $s->kind === 'anestesiologo' ? 'anestesiologo' : 'especialista',
            'professional_id' => $s->cedula_federal,
            'curp' => $s->curp,
            'specialty' => $s->specialty,
            'email' => $s->email,
            'phone' => $s->phone,
            'birth_date' => $s->birth_date,
            'address' => $s->address,
            'specialty_license' => $s->cedula_especialidad_federal,
            'university' => $s->university,
            'council' => $s->council,
            'council_expires_on' => $s->recert_expires_on ?? $s->council_expires_on,
            'cedula_estatal' => $s->cedula_estatal,
            'specialty_license_state' => $s->cedula_especialidad_estatal,
            'council_certified_on' => $s->council_certified_on,
            'recertified_on' => $s->recertified_on,
            'insurance_company' => $s->insurance_company,
            'insurance_policy' => $s->insurance_policy,
            'insurance_coverage' => $s->insurance_coverage,
            'insurance_expires_on' => $s->insurance_expires_on,
            'bank_name' => $s->bank_name,
            'bank_clabe' => $s->bank_clabe,
            'bank_account' => $s->bank_account,
            'bank_holder' => $s->bank_holder,
            'rfc' => $s->rfc,
            'credential_request_id' => $s->id,
        ];

        foreach ($valores as $campo => $valor) {
            if ($valor !== null && blank($doctor->{$campo})) {
                $doctor->{$campo} = $valor;
            }
        }
        // El tipo sí manda desde la solicitud cuando es anestesiólogo: es lo que el contador
        // de /medicos necesita.
        if ($s->kind === 'anestesiologo') {
            $doctor->doctor_type = 'anestesiologo';
        }
        $doctor->active = true;
        $doctor->save();

        return $doctor;
    }

    /** Copia los adjuntos de la solicitud al expediente del médico, con el tipo equivalente. */
    private function copiarDocumentos(CredentialRequest $s, Doctor $doctor): void
    {
        $disco = Storage::disk($this->uploadsDisk());

        foreach ($s->documents as $doc) {
            $tipo = CredentialRequestDocument::A_DOCTOR_DOCUMENT[$doc->type] ?? 'otro';
            $nombre = $doc->typeLabel().($doc->side ? " ({$doc->side})" : '');

            // No se vuelve a subir: se copia dentro del mismo disco. Si la copia falla, el
            // expediente apunta al archivo original de la solicitud — nunca a nada.
            $destino = 'doctor-documents/'.basename($doc->file_path);
            $ruta = $doc->file_path;
            try {
                if ($disco->exists($doc->file_path) && $disco->copy($doc->file_path, $destino)) {
                    $ruta = $destino;
                }
            } catch (\Throwable) {
                // se conserva la ruta original
            }

            $doctor->documents()->create([
                'type' => $tipo,
                'name' => $nombre,
                'file_path' => $ruta,
                'original_name' => $doc->original_name,
                'mime' => $doc->mime,
                'size_bytes' => $doc->size_bytes,
                'expires_on' => match ($doc->type) {
                    'certificado_consejo' => $s->council_expires_on,
                    'recertificacion_consejo' => $s->recert_expires_on,
                    'poliza_rc' => $s->insurance_expires_on,
                    default => null,
                },
                'notes' => "Desde la solicitud de credencialización #{$s->id}.",
                'uploaded_by' => Auth::id(),
            ]);
        }
    }

    /** Tipos que la clínica puede subir a esta solicitud: los del puesto, sin los bancarios si no los ve. */
    private function tiposQueSube(Request $request, CredentialRequest $solicitud): array
    {
        $tipos = CredentialRequestDocument::tiposPara($solicitud->kind);

        return $this->veBancarios($request)
            ? $tipos
            : array_diff_key($tipos, array_flip(CredentialRequestDocument::TIPOS_SENSIBLES));
    }

    private function veBancarios(Request $request): bool
    {
        return ViewAccess::allows($request->user(), 'medicos.bancarios');
    }

    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }

    private function bitacora(Request $request, string $accion, string $descripcion): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $accion,
            'description' => $descripcion,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
