<?php

namespace App\Http\Controllers;

use App\Models\StudyType;
use App\Models\Payer;
use App\Models\User;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Anesthesiologist;
use App\Models\Equipment;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\PriceList;
use App\Models\Surgeon;
use App\Models\AuditLog;
use App\Enums\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    /**
     * Display listings of all catalogs.
     */
    public function index(Request $request): Response
    {
        // Acceso por gate de pantalla (matriz 2026-06-18): Admin + Administrativo + Capturista.
        // Antes estaba forzado a ADMIN, lo que bloqueaba a Administrativo aunque la ruta lo permitía.
        abort_unless(Auth::user()->can('gestionar-catalogos'), 403);

        $studyTypes = StudyType::with([
            'modality', 'prices',
            'materials:'.implode(',', \App\Services\SuppliesCostService::MATERIAL_COLUMNS),
            // Plantilla de cargos hospitalarios (uso de sala, monitoreo…) con su cantidad.
            'hospitalCharges:id,name,price,iva_rate',
        ])->orderBy('name')->get();
        // Costo de insumos de la receta, POR USO (un instrumento reutilizable no se
        // cobra completo en cada procedimiento). Una sola fórmula: SuppliesCostService.
        $costeo = app(\App\Services\SuppliesCostService::class);
        $studyTypes->each(fn (StudyType $t) => $t->setAttribute('supplies_cost', $costeo->forRecipe($t->materials)));
        // 🔴 La comisión sugerida no VIAJA a quien no es administración (ocultarla en la
        // pantalla no es control: se leería en el inspector del navegador).
        if (! $request->user()->can('es-admin')) {
            $studyTypes->each->makeHidden('suggested_commission');
        }
        // Catálogo de insumos para el editor de BOM (material necesario por servicio).
        $materials = \App\Models\Material::where('active', true)->orderBy('name')->get(['id', 'name']);
        // Convenios: se mandan con su etiqueta y su vigencia YA resueltas en el servidor.
        // La vigencia no se calcula en el navegador: comparar `agreement_end` contra el
        // reloj del cliente hace que en Chihuahua un convenio «venza» a las 6 de la tarde.
        $payers = Payer::orderBy('name')->get()->map(fn (Payer $p) => $p->toArray() + [
            'entity_type_label' => $p->entityTypeLabel(),
            'agreement_type_label' => $p->agreementTypeLabel(),
            'vigente' => $p->estaVigente(),
        ]);
        // Categorías de producto (dos niveles) para su propia pestaña. Se muestran
        // TODAS —también las inactivas— porque esta es la pantalla donde se
        // reactivan; el filtro por activas vive en Inventarios, que es quien elige.
        $productCategories = \App\Models\ProductCategory::with('subcategories')
            ->orderBy('sort')->orderBy('name')->get();
        // Tipos de terapia de rehabilitación (SPEC §3). Se muestran TODOS —también los dados
        // de baja— porque esta es la pantalla donde se reactivan; la captura de la sesión sí
        // filtra por activos (`TherapyType::active()`).
        $therapyTypes = \App\Models\TherapyType::orderBy('sort')->orderBy('name')->get();
        // Patólogos (directorio de la clínica): todos, también los dados de baja, porque aquí se reactivan.
        $pathologists = \App\Models\Pathologist::orderBy('name')->get();
        // Cargos hospitalarios: todos, también los dados de baja (aquí se reactivan); cuántos
        // servicios los traen en su plantilla, para que una baja no tome a nadie por sorpresa.
        $hospitalCharges = \App\Models\HospitalCharge::withCount('studyTypes')->orderBy('sort')->orderBy('name')->get();
        $users = User::with('branch')->orderBy('name')->get();
        $modalities = Modality::withCount(['studyTypes', 'equipment'])->orderBy('name')->get();
        $branches = Branch::all();
        // Scoping por unidad: servicios/convenios/insumos son catálogo GLOBAL; equipos, quirófanos
        // y personal quirúrgico son recursos POR UNIDAD → casados a la unidad del usuario si no ve todas.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        // Equipos/salas (recursos de la agenda): se administran aquí en Catálogos.
        $equipment = Equipment::with(['branch:id,name', 'modality:id,name,code'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('sort_order')->orderBy('name')->get();
        // Quirófanos (recursos de la AgendaQX) — solo si el módulo está activo.
        $quirofanoEnabled = (bool) \App\Models\Setting::get('quirofano_enabled', false);
        $operatingRooms = $quirofanoEnabled
            ? OperatingRoom::with('branch:id,name')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('sort_order')->orderBy('name')->get()
            : collect();
        // Personal quirúrgico (catálogos separados) — solo si el módulo está activo. branch_id nullable
        // (personal sin unidad = compartido): se muestra el de la unidad + los sin unidad.
        $staffScope = fn ($q) => $branchId ? $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')) : $q;
        $doctors = \App\Models\Doctor::orderBy('name')->get(['id', 'name', 'professional_id', 'specialty', 'active', 'signature_path']);
        $surgeons = $quirofanoEnabled ? $staffScope(Surgeon::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();
        $anesthesiologists = $quirofanoEnabled ? $staffScope(Anesthesiologist::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();
        $nurses = $quirofanoEnabled ? $staffScope(Nurse::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();

        // Let's structure pricing map: [study_type_id][payer_id] = price
        $pricesMap = [];
        $prices = PriceList::all();
        foreach ($prices as $p) {
            $pricesMap[$p->study_type_id][$p->payer_id] = (float) $p->price;
        }

        // Determine active tab based on route path
        $path = $request->path();
        $initialTab = 'services';
        if ($path === 'dependencias') {
            $initialTab = 'payers';
        } elseif ($path === 'u') {
            $initialTab = 'users';
        } elseif (in_array($request->query('tab'), ['rooms', 'surgeons', 'anesthesiologists', 'nurses'], true)) {
            // Enlace directo desde AgendaQX cuando una lista del equipo sale vacía (13-nov-2026).
            $initialTab = $request->query('tab');
        }

        return Inertia::render('Catalogs', [
            'studyTypes' => $studyTypes,
            'materials' => $materials,
            'payers' => $payers,
            // CONVENIOS (SPEC §3): «con qué empresas, hospitales y laboratorios tenemos
            // convenios, y qué tipo de convenios». Son dos ejes distintos de la
            // clasificación por tipo de PACIENTE (`category`), que se conserva intacta.
            'payerEntityTypes' => collect(Payer::ENTITY_TYPES)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'payerAgreementTypes' => collect(Payer::AGREEMENT_TYPES)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'productCategories' => $productCategories,
            'therapyTypes' => $therapyTypes,
            'pathologists' => $pathologists,
            'hospitalCharges' => $hospitalCharges,
            'users' => $users,
            'modalities' => $modalities,
            'branches' => $branches,
            'equipment' => $equipment,
            'operatingRooms' => $operatingRooms,
            // Consultorios en renta (19-oct): agenda por consultorio en «Agendas». Máx. 10.
            'consultingRooms' => \App\Models\ConsultingRoom::with(['branch:id,name', 'doctors:id,name'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('sort_order')->orderBy('name')->get(),
            'consultingRoomsMax' => \App\Models\ConsultingRoom::MAX,
            'doctors' => $doctors,
            'surgeons' => $surgeons,
            'anesthesiologists' => $anesthesiologists,
            'nurses' => $nurses,
            'quirofanoEnabled' => $quirofanoEnabled,
            'pricesMap' => $pricesMap,
            'initialTab' => $initialTab,
            'roles' => collect(UserRole::cases())->map(fn($role) => [
                'value' => $role->value,
                'label' => $role->label()
            ]),
            // Flash de sesión: Catalogs.vue ya esperaba estas props pero no se enviaban.
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
        ]);
    }

    /**
     * Store or update a service (study type) and its prices.
     */
    public function storeService(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:study_types,id',
            'name' => 'required|string|max:255',
            'modality_id' => 'required|exists:modalities,id',
            'is_interpretable' => 'required|boolean',
            // M1: a qué agenda va el servicio. El backfill lo dedujo por evidencia
            // (cirugías ya programadas / modalidad quirúrgica); aquí se corrige a mano
            // lo que quedó mal. Es DATO, no código.
            'is_qx' => 'nullable|boolean',
            // M6: % de la Tarjeta Cliente Frecuente. Vive en el CATÁLOGO, no en el
            // código: recepción lo cambia sin programador (0 = no da puntos).
            'points_percent' => 'nullable|numeric|min:0|max:100',
            // Honorarios SUGERIDOS (punto de partida de la cotización, patrón de otro sistema de la familia). La
            // comisión sugerida solo la fija administración (se valida abajo).
            'suggested_doctor_fee' => 'nullable|numeric|min:0|max:99999999.99',
            'suggested_anesthesia_fee' => 'nullable|numeric|min:0|max:99999999.99',
            'suggested_commission' => 'nullable|numeric|min:0|max:99999999.99',
            'active' => 'required|boolean',
            'prices' => 'nullable|array', // Format: [payer_id => price_value]
            // BOM de insumos (paridad CR v1): [{material_id, quantity}]
            'materials' => 'nullable|array',
            'materials.*.material_id' => 'required|exists:materials,id',
            'materials.*.quantity' => 'required|numeric|min:0.01',
            // Plantilla de cargos hospitalarios: [{hospital_charge_id, quantity}]
            'hospital_charges' => 'nullable|array',
            'hospital_charges.*.hospital_charge_id' => 'required|distinct|exists:hospital_charges,id',
            'hospital_charges.*.quantity' => 'required|numeric|min:0.01|max:999999.99',
            // White label clínico por servicio: consentimiento, protocolo de fotos y seguimiento.
            'consent_template' => 'nullable|string|max:10000',
            'photo_views' => 'nullable|array',
            'photo_views.*' => 'string|max:80',
            'followup_plan' => 'nullable|array',
            'followup_plan.*.day' => 'required|integer|min:0|max:730',
            'followup_plan.*.label' => 'required|string|max:120',
        ]);

        DB::transaction(function () use ($request) {
            $attributes = [
                'name' => $request->name,
                'modality_id' => $request->modality_id,
                'is_interpretable' => $request->is_interpretable,
                'is_qx' => $request->boolean('is_qx'),
                'active' => $request->active,
                'consent_template' => $request->consent_template,
                'photo_views' => array_values(array_filter($request->photo_views ?? [])),
                'followup_plan' => array_values($request->followup_plan ?? []),
            ];

            // M6 · Puntos %: solo se escribe si el formulario lo mandó. Un cliente que no
            // conoce la columna NO debe resetear el % del servicio a 2 sin querer. El `0`
            // sí es un valor legítimo (servicio que no da puntos), por eso la guarda
            // compara contra null/'' y no usa un `empty()`.
            if ($request->has('points_percent') && $request->points_percent !== null && $request->points_percent !== '') {
                $attributes['points_percent'] = (float) $request->points_percent;
            }

            // Honorarios sugeridos: igual que los puntos, solo si el formulario los mandó (un
            // cliente que no conoce las columnas no debe ponerlos en cero sin querer).
            foreach (['suggested_doctor_fee', 'suggested_anesthesia_fee'] as $fee) {
                if ($request->filled($fee)) {
                    $attributes[$fee] = round((float) $request->input($fee), 2);
                }
            }
            // 🔴 La comisión no la ve ni la fija quien no es administración.
            if ($request->filled('suggested_commission') && $request->user()->can('es-admin')) {
                $attributes['suggested_commission'] = round((float) $request->input('suggested_commission'), 2);
            }

            $studyType = StudyType::updateOrCreate(['id' => $request->id], $attributes);

            if ($request->has('prices')) {
                foreach ($request->prices as $payerId => $priceValue) {
                    if ($priceValue !== null && $priceValue !== '') {
                        PriceList::updateOrCreate(
                            [
                                'study_type_id' => $studyType->id,
                                'payer_id' => $payerId,
                            ],
                            [
                                'price' => (float) $priceValue,
                            ]
                        );
                    }
                }
            }

            // Sincronizar el BOM de insumos del servicio. La receta decide qué se descuenta y qué se
            // cobra fuera de paquete: su cambio queda en audit_log con el antes y el después (hallazgo
            // del 04-nov-2026: la de Rinoseptoplastia se re-guardó el 29-oct sin dejar rastro).
            if ($request->has('materials')) {
                $antes = $studyType->materials()->get()->mapWithKeys(fn ($m) => [(int) $m->id => round((float) $m->pivot->quantity, 2)])->all();
                $sync = collect($request->materials)
                    ->mapWithKeys(fn ($m) => [(int) $m['material_id'] => ['quantity' => (float) $m['quantity']]]);
                $studyType->materials()->sync($sync);
                $this->auditaCambioDeLista($request, $studyType, 'STUDY_TYPE_RECIPE_CHANGED', 'Receta',
                    $antes, $sync->map(fn ($p) => round((float) $p['quantity'], 2))->all());
            }

            // Sincronizar la plantilla de cargos hospitalarios (solo si el formulario la mandó:
            // un cliente que no la conoce no debe vaciarla sin querer).
            if ($request->has('hospital_charges')) {
                $antes = $studyType->hospitalCharges()->get()->mapWithKeys(fn ($h) => [(int) $h->id => round((float) $h->pivot->quantity, 2)])->all();
                $nueva = collect($request->hospital_charges ?? [])
                    ->mapWithKeys(fn ($c) => [(int) $c['hospital_charge_id'] => ['quantity' => round((float) $c['quantity'], 2)]]);
                $studyType->hospitalCharges()->sync($nueva);
                $this->auditaCambioDeLista($request, $studyType, 'STUDY_TYPE_TEMPLATE_CHANGED', 'Plantilla de cargos',
                    $antes, $nueva->map(fn ($p) => (float) $p['quantity'])->all());
            }
        });

        return redirect()->back()->with('success', 'Servicio guardado exitosamente.');
    }

    /**
     * Bitácora del cambio de una lista del servicio (receta o plantilla de cargos): solo si algo
     * cambió de verdad. Guardar sin cambios no deja asiento.
     *
     * @param  array<int, float>  $antes  id → cantidad
     * @param  array<int, float>  $despues  id → cantidad
     */
    private function auditaCambioDeLista(Request $request, StudyType $studyType, string $accion, string $que, array $antes, array $despues): void
    {
        $agregados = array_diff_key($despues, $antes);
        $quitados = array_diff_key($antes, $despues);
        $cambiados = array_filter(array_intersect_key($despues, $antes), fn ($q, $id) => abs($q - $antes[$id]) > 0.001, ARRAY_FILTER_USE_BOTH);
        if (! $agregados && ! $quitados && ! $cambiados) {
            return;
        }

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => $accion,
            'model_type' => StudyType::class,
            'model_id' => $studyType->id,
            'description' => sprintf('%s de «%s»: %d agregado(s), %d quitado(s), %d cantidad(es) cambiada(s)',
                $que, $studyType->name, count($agregados), count($quitados), count($cambiados)),
            'old_values' => ['quitados' => $quitados, 'cambiados_antes' => array_intersect_key($antes, $cambiados)],
            'new_values' => ['agregados' => $agregados, 'cambiados_despues' => $cambiados],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * Alta/edición de categoría de producto (nivel 1: QUÉ es).
     *
     * Nunca se borra: se desactiva. Un catálogo referenciado por productos que ya
     * se consumieron no puede desaparecer sin romper el histórico de consumo, y
     * ese histórico es lo que se enseña en una revisión.
     */
    public function storeProductCategory(Request $request)
    {
        // Vacío ≠ cero: un factor en blanco significa «usa el de configuración»,
        // no «margen cero». Sin esta traducción, borrar el campo regalaría la
        // familia entera de productos.
        if ($request->has('price_factor') && trim((string) $request->input('price_factor')) === '') {
            $request->merge(['price_factor' => null]);
        }

        $validated = $request->validate([
            'id' => 'nullable|exists:product_categories,id',
            'name' => 'required|string|max:60',
            'is_medication' => 'required|boolean',
            // Factor de precio de venta de la FAMILIA («factor X» del documento
            // de la clínica): el nivel al que se negocia de verdad, editable aquí
            // sin programador. NULL = hereda el de configuración.
            'price_factor' => 'nullable|numeric|min:0.001|max:999',
            'active' => 'required|boolean',
        ]);

        $datos = [
            'name' => $validated['name'],
            'slug' => \Illuminate\Support\Str::slug($validated['name']),
            'is_medication' => $validated['is_medication'],
            'active' => $validated['active'],
        ];

        // Solo se toca el factor si el formulario lo MANDÓ. Escribir null cuando
        // la clave ni siquiera viene borraría el margen de la familia cada vez
        // que alguien corrige el nombre desde una pantalla que no lo incluye.
        if ($request->has('price_factor')) {
            $datos['price_factor'] = $validated['price_factor'] ?? null;
        }

        \App\Models\ProductCategory::updateOrCreate(['id' => $validated['id'] ?? null], $datos);

        return redirect()->back()->with('success', 'Categoría de producto guardada.');
    }

    /**
     * Alta/edición de TIPO DE TERAPIA de rehabilitación (SPEC §3).
     *
     * Qué terapias ofrece la casa es dato del cliente, no código: por eso es catálogo
     * editable y no un enum. El borrado va por `destroyCatalog` (3 niveles): si el tipo ya
     * tiene sesiones históricas no se elimina, se da de baja — el expediente de la paciente
     * tiene que seguir diciendo qué terapia recibió.
     */
    public function storeTherapyType(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:therapy_types,id',
            'name' => 'required|string|max:80',
            'description' => 'nullable|string|max:255',
            'default_minutes' => 'nullable|integer|min:5|max:480',
            'sort' => 'nullable|integer|min:0|max:9999',
            'active' => 'required|boolean',
        ]);

        \App\Models\TherapyType::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            [
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'default_minutes' => $validated['default_minutes'] ?? 45,
                'sort' => $validated['sort'] ?? 0,
                'active' => $validated['active'],
                // Reactivar desde esta pantalla debe LIMPIAR la baja; si no, el tipo seguiría
                // invisible en la captura aunque la columna `active` dijera que sí.
                'retired_at' => $validated['active'] ? null : \App\Models\TherapyType::find($validated['id'] ?? 0)?->retired_at,
            ],
        );

        return redirect()->back()->with('success', 'Tipo de terapia guardado.');
    }

    /**
     * Alta/edición de PATÓLOGO (directorio de la clínica). El borrado va por `destroyCatalog`;
     * como el estudio histopatológico guarda el nombre y no una llave, dar de baja aquí no
     * cambia nada de lo ya capturado ni de lo impreso.
     */
    public function storePathologist(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:pathologists,id',
            'name' => 'required|string|max:160',
            'phone' => 'nullable|string|max:40',
            'notes' => 'nullable|string|max:500',
            'active' => 'required|boolean',
        ]);

        \App\Models\Pathologist::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            [
                'name' => $validated['name'],
                'phone' => $validated['phone'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'active' => $validated['active'],
                'retired_at' => $validated['active'] ? null : \App\Models\Pathologist::find($validated['id'] ?? 0)?->retired_at,
            ],
        );

        return redirect()->back()->with('success', 'Patólogo guardado.');
    }

    /**
     * Alta/edición de CARGO HOSPITALARIO (uso de sala, monitoreo, hospitalización, bultos…).
     * `price` es SIN IVA; `iva_rate` va como fracción (0.16). El borrado va por `destroyCatalog`:
     * un cargo que está en la plantilla de algún servicio no se borra, se da de baja.
     */
    public function storeHospitalCharge(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:hospital_charges,id',
            'name' => 'required|string|max:120',
            'price' => 'required|numeric|min:0|max:99999999.99',
            'iva_rate' => 'required|numeric|min:0|max:1',
            'notes' => 'nullable|string|max:255',
            'sort' => 'nullable|integer|min:0|max:99999',
            'active' => 'required|boolean',
        ]);

        \App\Models\HospitalCharge::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            [
                'name' => trim($validated['name']),
                'price' => round((float) $validated['price'], 2),
                'iva_rate' => round((float) $validated['iva_rate'], 4),
                'notes' => $validated['notes'] ?? null,
                'sort' => $validated['sort'] ?? 0,
                'active' => $validated['active'],
                // Reactivar desde aquí LIMPIA la baja (igual que terapias y patólogos).
                'retired_at' => $validated['active'] ? null : \App\Models\HospitalCharge::find($validated['id'] ?? 0)?->retired_at,
            ],
        );

        return redirect()->back()->with('success', 'Cargo hospitalario guardado.');
    }

    /** Alta/edición de subcategoría (nivel 2): cuelga SIEMPRE de una categoría. */
    public function storeProductSubcategory(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:product_subcategories,id',
            'product_category_id' => 'required|exists:product_categories,id',
            'name' => 'required|string|max:80',
            'active' => 'required|boolean',
        ]);

        \App\Models\ProductSubcategory::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            [
                'product_category_id' => $validated['product_category_id'],
                'name' => $validated['name'],
                'slug' => \Illuminate\Support\Str::slug($validated['name']),
                'active' => $validated['active'],
            ],
        );

        return redirect()->back()->with('success', 'Subcategoría guardada.');
    }

    /**
     * Store or update a payer.
     */
    public function storePayer(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:payers,id',
            'name' => 'required|string|max:255',
            'active' => 'required|boolean',
            'category' => 'nullable|in:particular,convenio,aseguradora',
            // CONVENIOS (SPEC §3): con quién y de qué tipo. `Rule::in` sobre las constantes
            // del modelo, no una lista repetida aquí: una lista copiada es una lista que se
            // desincroniza en cuanto alguien agrega un tipo.
            'entity_type' => ['nullable', Rule::in(array_keys(Payer::ENTITY_TYPES))],
            'agreement_type' => ['nullable', Rule::in(array_keys(Payer::AGREEMENT_TYPES))],
            'contact_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'agreement_start' => 'nullable|date',
            'agreement_end' => 'nullable|date|after_or_equal:agreement_start',
            'notes' => 'nullable|string|max:2000',
        ], [
            'agreement_end.after_or_equal' => 'El convenio no puede terminar antes de empezar.',
        ]);

        Payer::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $validated['name'],
                'active' => $validated['active'],
                'category' => $validated['category'] ?? 'convenio',
                'entity_type' => $validated['entity_type'] ?? 'otro',
                'agreement_type' => $validated['agreement_type'] ?? null,
                'contact_name' => $validated['contact_name'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'agreement_start' => $validated['agreement_start'] ?? null,
                'agreement_end' => $validated['agreement_end'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]
        );

        return redirect()->back()->with('success', 'Dependencia guardada exitosamente.');
    }

    /**
     * Store a new user or update an existing one.
     */
    public function storeUser(Request $request)
    {
        // Defensa en profundidad: la ruta ya exige can:es-admin, pero gestionar usuarios
        // (rol incluido) es exclusivo del admin aunque alguien registre otra ruta.
        abort_unless(Auth::user()->can('es-admin'), 403);

        $request->validate([
            'id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $request->id,
            'password' => $request->id ? 'nullable|string|min:6' : 'required|string|min:6',
            'role' => ['required', \Illuminate\Validation\Rule::enum(UserRole::class)],
            'branch_id' => 'nullable|exists:branches,id',
            'show_kpis' => 'required|boolean',
            'active' => 'required|boolean',
            // Cédula profesional y firma digitalizada del médico (se estampan en el PDF de resultados)
            'professional_id' => 'nullable|string|max:50',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
        ]);

        DB::transaction(function () use ($request) {
            $data = [
                'name' => $request->name,
                'email' => $request->email,
                'role' => $request->role,
                'branch_id' => $request->branch_id,
                'show_kpis' => $request->show_kpis,
                'active' => $request->active,
                'professional_id' => $request->professional_id,
            ];

            // Imagen de la firma autógrafa. M-002: al disco de uploads (GCS en Cloud Run), no a
            // 'public': el disco del contenedor es efímero y la firma se perdía al reciclarlo.
            if ($request->hasFile('signature')) {
                $data['signature_path'] = $request->file('signature')->store('signatures', config('filesystems.uploads_disk'));
            }

            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }

            if (!$request->id) {
                // Generate a unique 4-digit PIN for new user
                do {
                    $pin = str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT);
                } while (User::where('pin', $pin)->exists());
                $data['pin'] = $pin;
            }

            User::updateOrCreate(
                ['id' => $request->id],
                $data
            );
        });

        return redirect()->back()->with('success', 'Usuario guardado exitosamente.');
    }

    /**
     * Update a user's PIN code.
     */
    public function updatePin(Request $request, $id)
    {
        // Defensa en profundidad (ver storeUser): el PIN identifica al cobrador en POS;
        // re-asignarlo permite suplantar cobros. Solo admin.
        abort_unless(Auth::user()->can('es-admin'), 403);

        $request->validate([
            'pin' => 'required|string|size:4',
        ]);

        $pin = $request->pin;

        // Ensure PIN uniqueness
        $exists = User::where('pin', $pin)->where('id', '!=', $id)->exists();
        if ($exists) {
            return redirect()->back()->withErrors(['pin' => 'Este PIN ya está asignado a otro usuario.']);
        }

        $user = User::findOrFail($id);
        $user->update(['pin' => $pin]);

        return redirect()->back()->with('success', 'PIN actualizado correctamente.');
    }

    /**
     * Store or update an equipment/room (agenda resource).
     */
    public function storeEquipment(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:equipment,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'modality_id' => 'nullable|exists:modalities,id',
            'branch_id' => 'required|exists:branches,id',
            'capacity' => 'nullable|integer|min:1',
            'active' => 'required|boolean',
            'operating_room_id' => 'nullable|exists:operating_rooms,id',
            'critical_for_or' => 'nullable|boolean',
            'serial_number' => 'nullable|string|max:80',
        ]);

        Equipment::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'code' => $request->code,
                'modality_id' => $request->modality_id,
                'branch_id' => $request->branch_id,
                'capacity' => $request->capacity ?? 1,
                'active' => $request->active,
                'operating_room_id' => $request->operating_room_id,
                // Sin quirófano no hay qué bloquear: la marca solo tiene sentido con uno.
                'critical_for_or' => $request->operating_room_id ? (bool) $request->critical_for_or : false,
                'serial_number' => $request->serial_number,
            ]
        );

        return redirect()->back()->with('success', 'Equipo / sala guardado exitosamente.');
    }

    /**
     * Store or update a branch ("Unidad": sucursal física o departamento interno).
     */
    public function storeBranch(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:branches,id',
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:255',
        ]);

        Branch::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'address' => $request->address,
            ]
        );

        return redirect()->back()->with('success', 'Unidad guardada exitosamente.');
    }

    /**
     * Alta/edición de una modalidad ("Modalidad / Departamento": QX, y en general el catálogo
     * que define departamentos y procedimientos del hospital — pieza white label del HISG).
     */
    public function storeModality(Request $request)
    {
        $data = $request->validate([
            'id' => ['nullable', 'exists:modalities,id'],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:20'],
            'active' => ['required', 'boolean'],
        ]);

        Modality::updateOrCreate(
            ['id' => $data['id'] ?? null],
            [
                'name' => $data['name'],
                'code' => strtoupper($data['code']),
                'active' => $data['active'],
                // Activo levanta la baja; inactivo la marca (el toggle del form ES una baja manual).
                'retired_at' => $data['active'] ? null : now(),
            ]
        );

        return redirect()->back()->with('success', 'Modalidad / departamento guardado exitosamente.');
    }

    /**
     * Borrado en 3 niveles para CUALQUIER catálogo (plan de catálogos, §2.1):
     * intenta el borrado real; si la BD lo bloquea (restrictOnDelete → hay estudios, pagos u
     * otras referencias históricas), en su lugar da de BAJA el registro (active:false +
     * retired_at). Un solo botón "Eliminar" por tab; el backend decide borrar vs retirar.
     * Todo queda en `audit_log`.
     */
    public function destroyCatalog(Request $request, string $type, int $id)
    {
        $map = [
            'services' => StudyType::class,
            'payers' => Payer::class,
            'equipment' => Equipment::class,
            'doctors' => \App\Models\Doctor::class,
            'rooms' => OperatingRoom::class,
            'consulting-rooms' => \App\Models\ConsultingRoom::class,
            'surgeons' => Surgeon::class,
            'anesthesiologists' => Anesthesiologist::class,
            'nurses' => Nurse::class,
            'branches' => Branch::class,
            'modalities' => Modality::class,
            'therapy-types' => \App\Models\TherapyType::class,
            'pathologists' => \App\Models\Pathologist::class,
            'hospital-charges' => \App\Models\HospitalCharge::class,
        ];
        abort_unless(isset($map[$type]), 404);

        $record = $map[$type]::findOrFail($id);
        $label = $record->name ?? ('#'.$record->id);

        // Nivel 3 — borrado real: solo prospera si NO hay referencias históricas
        // (las FK críticas son restrictOnDelete y lanzan QueryException).
        try {
            $record->delete();
            $this->auditCatalog('CATALOG_DELETE', $record, $type);

            return redirect()->back()->with('success', "\"{$label}\" eliminado definitivamente (no tenía registros asociados).");
        } catch (QueryException $e) {
            // Nivel 2 — baja/retiro: se conserva para el histórico, invisible para capturas nuevas.
            $record->retired_at = now();
            if (Schema::hasColumn($record->getTable(), 'active')) {
                $record->active = false;
            }
            $record->save();
            $this->auditCatalog('CATALOG_RETIRE', $record, $type);

            return redirect()->back()->with('success', "\"{$label}\" dado de baja: tiene registros históricos asociados, así que se conserva para el expediente y deja de ofrecerse en capturas nuevas.");
        }
    }

    /** Registra en audit_log una acción sobre un catálogo (borrado o baja). */
    private function auditCatalog(string $action, $record, string $type): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $type.' · '.($record->name ?? ('#'.$record->id)),
            'model_type' => get_class($record),
            'model_id' => $record->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Alta/edición de un quirófano (recurso de la AgendaQX). Gateado por feature.quirofano.
     */
    public function storeOperatingRoom(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:operating_rooms,id',
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'color' => 'nullable|string|max:9',
            'sort_order' => 'nullable|integer|min:0',
            'active' => 'required|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        OperatingRoom::updateOrCreate(
            ['id' => $request->id],
            [
                'branch_id' => $request->branch_id,
                'name' => $request->name,
                'code' => $request->code,
                'color' => $request->color,
                'sort_order' => $request->sort_order ?? 0,
                'active' => $request->active,
                'notes' => $request->notes,
            ]
        );

        return redirect()->back()->with('success', 'Quirófano guardado exitosamente.');
    }

    /**
     * Alta/edición de un consultorio en renta. La clínica tiene 10: el catálogo no admite un
     * undécimo vigente (los dados de baja no cuentan). Los médicos se asignan en Menú → Médicos.
     */
    public function storeConsultingRoom(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:consulting_rooms,id',
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:80',
            'code' => 'nullable|string|max:20',
            'color' => 'nullable|string|max:9',
            'sort_order' => 'nullable|integer|min:0',
            'active' => 'required|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        if (! $request->id && \App\Models\ConsultingRoom::whereNull('retired_at')->count() >= \App\Models\ConsultingRoom::MAX) {
            return redirect()->back()->withErrors([
                'name' => 'Ya hay '.\App\Models\ConsultingRoom::MAX.' consultorios: es el máximo. Edita o da de baja uno para registrar otro.',
            ]);
        }

        \App\Models\ConsultingRoom::updateOrCreate(
            ['id' => $request->id],
            [
                'branch_id' => $request->branch_id,
                'name' => $request->name,
                'code' => $request->code,
                'color' => $request->color,
                'sort_order' => $request->sort_order ?? 0,
                'active' => $request->active,
                'notes' => $request->notes,
            ]
        );

        return redirect()->back()->with('success', 'Consultorio guardado.');
    }

    /**
     * Alta/edición de personal quirúrgico. UI/endpoint compartidos, pero a TABLAS SEPARADAS
     * según $type (cirujanos / anestesiólogos / enfermeras). Gateado por feature.quirofano.
     */
    public function storeStaff(Request $request)
    {
        $models = [
            'surgeon' => Surgeon::class,
            'anesthesiologist' => Anesthesiologist::class,
            'nurse' => Nurse::class,
        ];

        $data = $request->validate([
            'type' => ['required', 'in:surgeon,anesthesiologist,nurse'],
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'professional_id' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'user_id' => ['nullable', 'exists:users,id'],
            'active' => ['required', 'boolean'],
            // Firma autógrafa en PNG (idealmente con fondo transparente) para empalmar en impresos.
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        $model = $models[$data['type']];
        // Cirujanos y anestesiólogos: la cuenta NO se elige aquí. Se liga a la cuenta activa con
        // la misma cédula (`LigaFichaCuenta`; el modelo lo vuelve a aplicar al guardar). El
        // selector aceptaba cualquier usuario —el de quien capturaba incluido— y esa liga decide
        // quién ve las cirugías. Guardar la ficha aplica la regla también a una liga vieja.
        $ligaPorCedula = in_array($model, \App\Support\LigaFichaCuenta::CATALOGOS, true);

        $attrs = [
            'name' => $data['name'],
            'professional_id' => $data['professional_id'] ?? null,
            'specialty' => $data['specialty'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'active' => $data['active'],
        ];
        if ($ligaPorCedula) {
            $actual = ! empty($data['id']) ? $model::whereKey($data['id'])->value('user_id') : null;
            $attrs['user_id'] = \App\Support\LigaFichaCuenta::destino(
                $attrs['professional_id'], $actual !== null ? (int) $actual : null,
            )['destino'];
        } else {
            $attrs['user_id'] = $data['user_id'] ?? null;
        }

        // Firma: se guarda en uploads_disk (GCS privado en la nube). Se estampa en los impresos.
        if ($request->hasFile('signature')) {
            $attrs['signature_path'] = $request->file('signature')->store('signatures', config('filesystems.uploads_disk'));
        }

        $ficha = $model::updateOrCreate(['id' => $data['id'] ?? null], $attrs);

        $labels = ['surgeon' => 'Cirujano', 'anesthesiologist' => 'Anestesiólogo', 'nurse' => 'Enfermera/o'];
        $mensaje = $labels[$data['type']].' guardado exitosamente.';
        if ($ligaPorCedula) {
            $mensaje .= ' '.$this->avisoDeLiga($ficha);
        }

        return redirect()->back()->with('success', $mensaje);
    }

    /** Qué cuenta quedó ligada a la ficha y por qué, en una frase para el aviso de guardado. */
    private function avisoDeLiga($ficha): string
    {
        if ($ficha->user_id) {
            return 'Ligado a la cuenta '.($ficha->user()->value('name') ?? "#{$ficha->user_id}").' (misma cédula).';
        }
        $r = \App\Support\LigaFichaCuenta::resolver($ficha->professional_id);

        return match ($r['estado']) {
            \App\Support\LigaFichaCuenta::SIN_CEDULA => 'Sin cuenta ligada: captura su cédula para ligarlo a su cuenta.',
            \App\Support\LigaFichaCuenta::AMBIGUA => 'Sin cuenta ligada: hay '.count($r['candidatas']).' cuentas activas con esa cédula; corrige las cuentas en Configuración › Usuarios.',
            default => 'Sin cuenta ligada: ninguna cuenta activa tiene esa cédula. Se liga sola cuando exista.',
        };
    }

    /** Alta/edición de médico tratante (catálogo Doctor) con firma autógrafa opcional. */
    public function storeDoctor(Request $request)
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'professional_id' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:120'],
            'active' => ['required', 'boolean'],
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        $attrs = [
            'name' => $data['name'],
            'professional_id' => $data['professional_id'] ?? null,
            'specialty' => $data['specialty'] ?? null,
            'active' => $data['active'],
        ];
        if ($request->hasFile('signature')) {
            $attrs['signature_path'] = $request->file('signature')->store('signatures', config('filesystems.uploads_disk'));
        }

        \App\Models\Doctor::updateOrCreate(['id' => $data['id'] ?? null], $attrs);

        return redirect()->back()->with('success', 'Médico tratante guardado exitosamente.');
    }

    /** Sirve la firma autógrafa del médico tratante (preview en el catálogo). */
    public function doctorSignature(int $id)
    {
        $doctor = \App\Models\Doctor::findOrFail($id);
        abort_unless($doctor->signature_path, 404);
        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($doctor->signature_path), 404);

        return response($disk->get($doctor->signature_path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** Sirve la imagen de la firma autógrafa del personal (preview en el catálogo). */
    public function staffSignature(string $type, int $id)
    {
        $models = ['surgeon' => Surgeon::class, 'anesthesiologist' => Anesthesiologist::class, 'nurse' => Nurse::class];
        abort_unless(isset($models[$type]), 404);
        $staff = $models[$type]::findOrFail($id);
        abort_unless($staff->signature_path, 404);

        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($staff->signature_path), 404);

        return response($disk->get($staff->signature_path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
