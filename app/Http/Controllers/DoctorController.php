<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorDocument;
use App\Support\CatalogoPersonal;
use App\Support\ViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * MÉDICOS CREDENCIALIZADOS (§3 de la spec de la clínica).
 *
 * Lista clasificada en las 3 opciones del documento (especialista / general / anestesiólogo),
 * alta y edición con permisos, y por médico dos pestañas: su expediente (general, profesional,
 * bancario y fiscal) y sus documentos escaneados.
 *
 * 🔴 La línea que este controlador no cruza: los datos bancarios y fiscales del médico —y los
 * documentos que los contienen— NO se arman en la respuesta si el usuario no tiene la vista
 * `medicos.bancarios`. No se mandan ocultos para que el frontend los esconda: no viajan. Esa
 * es la diferencia entre un permiso y una cortina, y con datos personales de terceros de por
 * medio la cortina no sirve — se levanta con la consola del navegador.
 */
class DoctorController extends Controller
{
    /** Lista con filtro por clasificación. */
    public function index(Request $request)
    {
        $filtros = $this->filtros($request);

        $medicos = Doctor::query()
            ->ofType($filtros['tipo'])
            ->when($filtros['q'] !== '', function ($q) use ($filtros) {
                $t = '%'.$filtros['q'].'%';
                $q->where(fn ($w) => $w->where('name', 'like', $t)
                    ->orWhere('specialty', 'like', $t)
                    ->orWhere('professional_id', 'like', $t));
            })
            ->when($filtros['solo_activos'], fn ($q) => $q->where('active', true))
            ->withCount('documents')
            ->with('consultingRooms:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn (Doctor $d) => $this->filaLista($d))
            ->values();

        return Inertia::render('Medicos', [
            'medicos' => $medicos,
            'filtros' => $filtros,
            'tipos' => $this->opciones(Doctor::TYPES),
            'tiposDocumento' => $this->opciones($this->tiposDocumentoPermitidos($request)),
            'puedeVerBancarios' => $this->veBancarios($request),
            // Conteos por clasificación: la lista los muestra como pestañas/chips y así no
            // hay que pedir la lista completa tres veces para saber cuántos hay de cada uno.
            'conteos' => $this->conteosPorTipo(),
            // Solicitudes de credencialización pendientes (registro público). El número va en
            // el botón para que nadie tenga que entrar a ver si hay algo.
            'consultorios' => \App\Models\ConsultingRoom::active()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            // Solo para administración, que es quien las resuelve.
            'solicitudesPendientes' => $request->user()->can('es-admin')
                ? \App\Models\CredentialRequest::where('status', 'pendiente')->count() : 0,
        ]);
    }

    /**
     * Ficha completa de UN médico: lo que alimenta las dos pestañas.
     * Devuelve JSON — la lista ya está en pantalla y no tiene por qué recargarse entera
     * cada vez que se abre un médico.
     */
    public function show(Request $request, Doctor $doctor)
    {
        return response()->json([
            'medico' => $this->ficha($request, $doctor),
            'documentos' => $this->documentos($request, $doctor),
        ]);
    }

    /** Alta. */
    public function store(Request $request)
    {
        $data = $this->validar($request, null);

        $doctor = Doctor::create($this->atributos($request, $data));
        $this->sincronizarConsultorios($doctor, $data);
        // Una sola fuente (26-oct): al darlo de alta aquí entra también a cirujanos o
        // anestesiólogos, que es de donde leen AgendaQX, la nota quirúrgica y las demás listas.
        CatalogoPersonal::sincronizarMedico($doctor, $request->user()->branch_id);

        $this->bitacora($request, 'medico_alta', "Alta de médico credencializado: {$doctor->name}", $doctor);

        return back()->with('success', 'Médico registrado.');
    }

    /** Edición. */
    public function update(Request $request, Doctor $doctor)
    {
        $data = $this->validar($request, $doctor->id);

        // `atributos()` NO incluye los campos sensibles cuando el usuario no puede verlos:
        // así una edición hecha por admisión deja los datos bancarios como estaban en vez
        // de borrarlos con los nulls de un formulario que nunca los recibió.
        $doctor->update($this->atributos($request, $data));
        $this->sincronizarConsultorios($doctor, $data);
        CatalogoPersonal::sincronizarMedico($doctor, $request->user()->branch_id);

        $this->bitacora($request, 'medico_edicion', "Edición de médico credencializado: {$doctor->name}", $doctor);

        return back()->with('success', 'Médico actualizado.');
    }

    /**
     * Carga la firma autógrafa del médico.
     *
     * Antes esto sólo existía en Catálogos → «Médicos tratantes», una pestaña que duplicaba
     * esta pantalla con menos campos. La firma es parte del expediente credencializado —es lo
     * que sale en las notas y recetas que él firma—, así que vive aquí.
     */
    public function storeSignature(Request $request, Doctor $doctor)
    {
        $request->validate([
            'signature' => ['required', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        $doctor->update([
            'signature_path' => $request->file('signature')->store('signatures', config('filesystems.uploads_disk')),
        ]);

        $this->bitacora($request, 'medico_firma', "Carga de firma autógrafa: {$doctor->name}", $doctor);

        return back()->with('success', 'Firma cargada.');
    }

    /** Sirve la firma para vista previa. No es PHI del paciente, pero sí dato del médico. */
    public function showSignature(Doctor $doctor)
    {
        abort_unless($doctor->signature_path, 404);

        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($doctor->signature_path), 404);

        return $disk->response($doctor->signature_path);
    }

    /** Carga de un documento del médico (PDF o imagen). */
    public function storeDocument(Request $request, Doctor $doctor)
    {
        $permitidos = array_keys($this->tiposDocumentoPermitidos($request));

        $data = $request->validate([
            'type' => ['required', Rule::in($permitidos)],
            'name' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg,webp', 'max:'.\App\Support\Subidas::maxKb()],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:issued_on'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], \App\Support\Subidas::mensajes());

        $file = $request->file('file');
        // Disco PRIVADO: una cédula profesional servible por URL es el dato de una persona
        // real quedando abierto en internet.
        $path = \App\Support\Subidas::guardar($file, 'doctor-documents');

        $documento = $doctor->documents()->create([
            'type' => $data['type'],
            'name' => $data['name'],
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'issued_on' => $data['issued_on'] ?? null,
            'expires_on' => $data['expires_on'] ?? null,
            'notes' => $data['notes'] ?? null,
            'uploaded_by' => $request->user()?->id,
        ]);

        $this->bitacora($request, 'medico_documento_alta', "Documento «{$documento->name}» del médico {$doctor->name}", $doctor);

        return back()->with('success', 'Documento cargado.');
    }

    /** Descarga de un documento del médico. */
    public function downloadDocument(Request $request, Doctor $doctor, DoctorDocument $document)
    {
        // El documento tiene que ser DE ese médico: sin esta comprobación, /medicos/1/documentos/99
        // serviría el documento del médico 99 con el permiso del 1 (IDOR clásico).
        abort_unless($document->doctor_id === $doctor->id, 404);
        abort_if($document->esSensible() && ! $this->veBancarios($request), 403);

        $disk = Storage::disk($this->uploadsDisk());
        abort_unless($disk->exists($document->file_path), 404);

        // Se registra QUÉ documento se descargó y quién — nunca su contenido.
        $this->bitacora($request, 'medico_documento_descarga', "Descarga de «{$document->name}» del médico {$doctor->name}", $doctor);

        return $disk->download($document->file_path, $document->original_name ?: $document->name);
    }

    /** Baja de un documento. El archivo se va con la fila. */
    public function destroyDocument(Request $request, Doctor $doctor, DoctorDocument $document)
    {
        abort_unless($document->doctor_id === $doctor->id, 404);
        abort_if($document->esSensible() && ! $this->veBancarios($request), 403);

        Storage::disk($this->uploadsDisk())->delete($document->file_path);
        $nombre = $document->name;
        $document->delete();

        $this->bitacora($request, 'medico_documento_baja', "Baja de documento «{$nombre}» del médico {$doctor->name}", $doctor);

        return back()->with('success', 'Documento eliminado.');
    }

    // ── Interno ──────────────────────────────────────────────────────────────

    /** ¿Este usuario puede ver datos bancarios/fiscales del médico? */
    private function veBancarios(Request $request): bool
    {
        return ViewAccess::allows($request->user(), 'medicos.bancarios');
    }

    private function filtros(Request $request): array
    {
        $tipo = (string) $request->query('tipo', '');

        return [
            'tipo' => isset(Doctor::TYPES[$tipo]) ? $tipo : null,
            'q' => trim((string) $request->query('q', '')),
            'solo_activos' => $request->boolean('solo_activos', true),
        ];
    }

    /** [{value,label}] a partir de un mapa clave => etiqueta. */
    private function opciones(array $mapa): array
    {
        return collect($mapa)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();
    }

    /** Cuántos médicos hay de cada clasificación (solo activos). */
    private function conteosPorTipo(): array
    {
        $base = array_fill_keys(array_keys(Doctor::TYPES), 0);

        $vivos = Doctor::query()->where('active', true)
            ->selectRaw('doctor_type, COUNT(*) as total')
            ->groupBy('doctor_type')
            ->pluck('total', 'doctor_type')
            ->all();

        foreach ($vivos as $tipo => $total) {
            if (array_key_exists($tipo, $base)) {
                $base[$tipo] = (int) $total;
            }
        }

        return $base;
    }

    /** Fila de la lista. Nunca lleva bancarios ni fiscales: la lista no es la ficha. */
    private function filaLista(Doctor $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'doctor_type' => $d->doctor_type,
            'type_label' => $d->typeLabel(),
            'specialty' => $d->specialty,
            'professional_id' => $d->professional_id,
            'phone' => $d->phone,
            'email' => $d->email,
            'active' => (bool) $d->active,
            'has_office' => (bool) $d->has_office,
            'consultorios' => $d->relationLoaded('consultingRooms') ? $d->consultingRooms->pluck('name')->join(', ') : '',
            'council_expires_on' => $d->council_expires_on?->format('Y-m-d'),
            'certificacion_vencida' => $d->certificacionVencida(),
            'documentos' => (int) ($d->documents_count ?? 0),
        ];
    }

    /** Pestaña 1: expediente del médico. El bloque sensible solo si tiene permiso. */
    private function ficha(Request $request, Doctor $doctor): array
    {
        $ficha = [
            'id' => $doctor->id,
            'name' => $doctor->name,
            'doctor_type' => $doctor->doctor_type,
            'type_label' => $doctor->typeLabel(),
            'active' => (bool) $doctor->active,
            'has_office' => (bool) $doctor->has_office,
            'consulting_room_ids' => $doctor->consultingRooms()->pluck('consulting_rooms.id')->all(),
            // Generales
            'email' => $doctor->email,
            'phone' => $doctor->phone,
            'birth_date' => $doctor->birth_date?->format('Y-m-d'),
            'address' => $doctor->address,
            'notes' => $doctor->notes,
            // Profesionales
            'professional_id' => $doctor->professional_id,
            'specialty' => $doctor->specialty,
            'specialty_license' => $doctor->specialty_license,
            'university' => $doctor->university,
            'council' => $doctor->council,
            'council_expires_on' => $doctor->council_expires_on?->format('Y-m-d'),
            'certificacion_vencida' => $doctor->certificacionVencida(),
            'cedula_estatal' => $doctor->cedula_estatal,
            'specialty_license_state' => $doctor->specialty_license_state,
            'council_certified_on' => $doctor->council_certified_on?->format('Y-m-d'),
            'recertified_on' => $doctor->recertified_on?->format('Y-m-d'),
            'insurance_company' => $doctor->insurance_company,
            'insurance_policy' => $doctor->insurance_policy,
            'insurance_coverage' => $doctor->insurance_coverage,
            'insurance_expires_on' => $doctor->insurance_expires_on?->format('Y-m-d'),
            // Sólo si HAY firma, no la ruta: el archivo se sirve por su propia ruta gateada.
            'signature_path' => (bool) $doctor->signature_path,
        ];

        if ($this->veBancarios($request)) {
            // `makeVisible` es deliberado: los campos están en `$hidden` justamente para que
            // este sea el ÚNICO punto del sistema donde salen.
            $visible = (clone $doctor)->makeVisible(Doctor::CAMPOS_SENSIBLES);
            foreach (Doctor::CAMPOS_SENSIBLES as $campo) {
                $ficha[$campo] = $visible->getAttribute($campo);
            }
        }

        return $ficha;
    }

    /** Pestaña 2: documentos. Los sensibles ni se listan sin permiso. */
    private function documentos(Request $request, Doctor $doctor): array
    {
        $puede = $this->veBancarios($request);

        return $doctor->documents()
            ->when(! $puede, fn ($q) => $q->whereNotIn('type', DoctorDocument::TIPOS_SENSIBLES))
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (DoctorDocument $doc) => [
                'id' => $doc->id,
                'type' => $doc->type,
                'type_label' => $doc->typeLabel(),
                'name' => $doc->name,
                'original_name' => $doc->original_name,
                'mime' => $doc->mime,
                'size_bytes' => $doc->size_bytes,
                'issued_on' => $doc->issued_on?->format('Y-m-d'),
                'expires_on' => $doc->expires_on?->format('Y-m-d'),
                'vencido' => $doc->expires_on ? $doc->expires_on->lt(now()) : null,
                'notes' => $doc->notes,
                // Hora formateada en el SERVIDOR: el navegador de recepción no tiene por qué
                // decidir en qué zona horaria se subió un papel.
                'subido' => $doc->created_at?->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();
    }

    /** Tipos de documento que este usuario puede cargar/listar. */
    private function tiposDocumentoPermitidos(Request $request): array
    {
        if ($this->veBancarios($request)) {
            return DoctorDocument::TYPES;
        }

        return array_diff_key(DoctorDocument::TYPES, array_flip(DoctorDocument::TIPOS_SENSIBLES));
    }

    /** Reglas de alta/edición. */
    private function validar(Request $request, ?int $id): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'doctor_type' => ['required', Rule::in(array_keys(Doctor::TYPES))],
            'active' => ['required', 'boolean'],
            // Consultorio en renta (19-oct): si lo tiene, nace su agenda de consultorio.
            'has_office' => ['sometimes', 'boolean'],
            'consulting_room_ids' => ['sometimes', 'array'],
            'consulting_room_ids.*' => ['integer', 'exists:consulting_rooms,id'],
            // Generales
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'birth_date' => ['nullable', 'date'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // Profesionales
            'professional_id' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:120'],
            'specialty_license' => ['nullable', 'string', 'max:50'],
            'university' => ['nullable', 'string', 'max:255'],
            'council' => ['nullable', 'string', 'max:255'],
            'council_expires_on' => ['nullable', 'date'],
            'cedula_estatal' => ['nullable', 'string', 'max:30'],
            'specialty_license_state' => ['nullable', 'string', 'max:50'],
            'council_certified_on' => ['nullable', 'date'],
            'recertified_on' => ['nullable', 'date'],
            'insurance_company' => ['nullable', 'string', 'max:255'],
            'insurance_policy' => ['nullable', 'string', 'max:60'],
            'insurance_coverage' => ['nullable', 'numeric', 'min:0'],
            'insurance_expires_on' => ['nullable', 'date'],
            // Sensibles: se validan siempre para no dar pistas por el mensaje de error,
            // pero solo se ESCRIBEN si el usuario puede verlos (ver `atributos`).
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_clabe' => ['nullable', 'string', 'max:30'],
            'bank_account' => ['nullable', 'string', 'max:30'],
            'bank_holder' => ['nullable', 'string', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:20'],
            'curp' => ['nullable', 'string', 'size:18', 'regex:/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/i'],
            'razon_social' => ['nullable', 'string', 'max:255'],
            'regimen_fiscal' => ['nullable', 'string', 'max:10'],
            'cp_fiscal' => ['nullable', 'string', 'max:10'],
        ]);
    }

    /** Atributos a guardar. Los sensibles solo si el usuario puede verlos. */
    private function atributos(Request $request, array $data): array
    {
        $noSensibles = array_diff_key($data, array_flip([...Doctor::CAMPOS_SENSIBLES, 'consulting_room_ids']));

        if (! $this->veBancarios($request)) {
            return $noSensibles;
        }

        foreach (Doctor::CAMPOS_SENSIBLES as $campo) {
            if (array_key_exists($campo, $data)) {
                $noSensibles[$campo] = $data[$campo];
            }
        }

        return $noSensibles;
    }

    /**
     * Rastro de quién tocó el expediente de un médico. Guarda la ACCIÓN, jamás los valores:
     * una bitácora con la CLABE dentro es el mismo problema que se acaba de cerrar, movido
     * a otra tabla.
     */
    private function bitacora(Request $request, string $accion, string $descripcion, Doctor $doctor): void
    {
        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => $accion,
            'description' => $descripcion,
            'model_type' => Doctor::class,
            'model_id' => $doctor->id,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }

    /**
     * Consultorios que renta. Sin consultorio no hay agenda: si se desmarca, se sueltan los
     * consultorios (las citas ya dadas se conservan; solo deja de poder recibir nuevas).
     */
    private function sincronizarConsultorios(Doctor $doctor, array $data): void
    {
        if (! array_key_exists('has_office', $data) && ! array_key_exists('consulting_room_ids', $data)) {
            return;
        }
        $ids = $doctor->has_office ? array_map('intval', $data['consulting_room_ids'] ?? []) : [];
        $doctor->consultingRooms()->sync($ids);
    }

    /** Disco privado de subidas (el mismo de los PDF/XML de facturación). */
    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }
}
