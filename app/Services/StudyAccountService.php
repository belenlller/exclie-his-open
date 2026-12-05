<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\HospitalCharge;
use App\Models\Material;
use App\Models\Study;
use App\Models\StudyCharge;
use App\Models\StudyCost;
use App\Models\StudyMaterialConsumption;
use App\Models\StudyType;
use App\Support\Cafeteria;
use App\Support\Iva;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CUENTA DEL PROCEDIMIENTO (F2, 16-oct-2026): qué se le cobra a la paciente, renglón por
 * renglón, con la tasa de IVA de cada uno. Fuente ÚNICA para caja (`PaymentController`), la
 * factura concentradora, el estado de cuenta, el corte y la vista previa del POS.
 *
 * ── Dos modos de cobro (por servicio, `study_types.billing_mode`) ───────────────────────────
 *  · `paquete` (default): la cuenta son los renglones de `study_costs` (precio de lista) más la
 *    cafetería y lo FUERA DE PAQUETE (`StudyCharge::FUERA_DE_PAQUETE`, desde el 04-nov-2026): los
 *    ADICIONALES que alguien registra a propósito (piso, recuperación o quirófano) y los cargos
 *    hospitalarios agregados a mano. El consumo del quirófano NO genera cargos en paquete: muchas
 *    recetas de paquete están incompletas (imports de 2 a 5 renglones) y cobrar «lo que excede la
 *    receta» le cargaría a la paciente lo que nunca se le cotizó.
 *  · `desglosada` (desde el 11-nov-2026, decisión de producto: «precio más insumos más IVA» y
 *    «precio + insumos, sin plantilla»): la cuenta es el precio de lista del servicio (renglón de
 *    `study_costs`, por dependencia, igual que en paquete) más TODOS los `study_charges` vigentes
 *    (insumos y medicamentos consumidos, adicionales y cargos hospitalarios agregados a mano) más
 *    la cafetería, cada renglón con su tasa de IVA. Un estudio es desglosado si ALGUNO de sus
 *    servicios lo es. Antes de esa fecha el renglón del servicio valía $0: ver «Lista vigente».
 *    El 18-nov-2026, a petición de la clínica (el precio de lista ya incluye los insumos básicos),
 *    el responsable del producto pasó esas cirugías a `paquete` (`his:cirugias-a-paquete`, más IVA como siempre).
 *    El modo desglosada sigue disponible por servicio en «Modo de cobro» de administración.
 *  · PLANTILLA de cargos hospitalarios (sala, máquina de anestesia, monitoreo, recuperación,
 *    oximetría, hospitalización, bultos): solo se carga si el servicio NO tiene precio de lista.
 *    El precio de la clínica ya incluye esos renglones; cargarlos además sería cobrar dos veces
 *    (`precioIncluyePlantilla`). Lo agregado a mano sí se cobra aparte: es un extra.
 *
 * ── Lista vigente (defensa del cobro en $0) ──────────────────────────────────────────────────
 *  Un estudio SIN pagar cuyo servicio quedó en $0 —tarifa que faltaba al agendar, o una cirugía
 *  desglosada agendada antes del 11-nov-2026— se cobra con la LISTA VIGENTE (`tomaListaVigente`).
 *  La vista previa la aplica en memoria (`lines()`) y la caja la escribe antes de cobrar
 *  (`aplicarListaVigente`), con la MISMA regla: así la lista de trabajo, el POS, el estado de
 *  cuenta, la sábana y el corte dicen lo que va a cobrar la caja. Nunca toca cafetería ni
 *  `study_charges`, y nunca un estudio pagado.
 *
 * ── Reglas de los cargos ─────────────────────────────────────────────────────────────────────
 *  · Solo se cargan o anulan mientras el estudio NO esté pagado. La plantilla, solo en desglosada
 *    y solo si el servicio no tiene precio de lista (ver arriba).
 *  · Cada renglón lleva su ÁREA (`quirofano`, `recuperacion`, `hospitalizacion`; NULL en los cargos
 *    hospitalarios): la clínica cobra «lo que realizó cada departamento» en la misma cuenta.
 *  · Precio y tasa son snapshot al cargar; jamás vienen del cliente.
 *  · No se borran: se anulan con motivo. Toda alta/anulación deja bitácora (`audit_log`).
 */
class StudyAccountService
{
    public function __construct(private readonly StudyCostService $costos) {}

    /** ¿Alguno de los servicios del estudio se cobra con cuenta desglosada? */
    public function esDesglosada(Study $study): bool
    {
        // Con los servicios ya cargados (con su columna) no se consulta: la lista de trabajo arma
        // la cuenta de cientos de estudios. Si vienen recortados (sin `billing_mode`), consulta.
        if ($study->relationLoaded('studyTypes')
            && $study->studyTypes->every(fn ($t) => array_key_exists('billing_mode', $t->getAttributes()))) {
            return $study->studyTypes->contains(fn ($t) => $t->cobraDesglosado());
        }

        return $study->studyTypes()->where('billing_mode', 'desglosada')->exists();
    }

    /**
     * Renglones COBRABLES del estudio, cada uno con su tasa.
     *
     * @return Collection<int, array{kind: string, description: string, quantity: float, unit_price: float, amount: float, iva_rate: float, study_id: int, study_type_id: int|null, study_charge_id: int|null}>
     */
    public function lines(Study $study): Collection
    {
        $study->loadMissing(['studyTypes', 'costs.studyType']);
        $desglosada = $this->esDesglosada($study);
        $cafId = Cafeteria::id();
        $lines = collect();

        // Los renglones de servicio tal como los cobrará la caja (con la lista vigente si aplica).
        foreach ($this->costosACobrar($study) as $cost) {
            $type = $cost->studyType;
            $esCafeteria = $cafId !== null && (int) $cost->study_type_id === (int) $cafId;
            $price = (float) $cost->price;

            $lines->push([
                'kind' => $esCafeteria ? 'cafeteria' : 'servicio',
                'description' => $type?->name ?? 'Servicio',
                'quantity' => 1.0,
                'unit_price' => $price,
                'amount' => $price,
                'iva_rate' => Iva::forStudyType($type),
                'study_id' => (int) $study->id,
                'study_type_id' => (int) $cost->study_type_id,
                'study_charge_id' => null,
            ]);
        }

        $tipoBase = $this->tipoBase($study);
        $cargos = $study->relationLoaded('charges')
            ? $study->charges->whereNull('voided_at')->sortBy('id')
            : $study->charges()->vigentes()->orderBy('id')->get();
        // En PAQUETE solo cuenta lo que está fuera del paquete; en desglosada, todo.
        if (! $desglosada) {
            $cargos = $cargos->filter(fn ($c) => in_array($c->source, StudyCharge::FUERA_DE_PAQUETE, true));
        }
        if ($cargos->isNotEmpty()) {
            foreach ($cargos as $charge) {
                $lines->push([
                    'kind' => $charge->kind,
                    'description' => $charge->description,
                    'quantity' => (float) $charge->quantity,
                    'unit_price' => (float) $charge->unit_price,
                    'amount' => $charge->amount(),
                    'iva_rate' => (float) $charge->iva_rate,
                    'study_id' => (int) $study->id,
                    // `payment_categories.study_type_id` es obligatorio: el renglón se atribuye
                    // al procedimiento, así los reportes por servicio ven su ingreso completo.
                    'study_type_id' => $tipoBase,
                    'study_charge_id' => (int) $charge->id,
                    'area' => $charge->area,
                    'fuera_de_paquete' => ! $desglosada,
                ]);
            }
        }

        return $lines;
    }

    /** Bases sin IVA agrupadas por tasa (entrada de `Iva::totales`). */
    public function basesByRate(Collection $lines): array
    {
        $bases = [];
        foreach ($lines as $l) {
            $k = Iva::key((float) $l['iva_rate']);
            $bases[$k] = ($bases[$k] ?? 0.0) + (float) $l['amount'];
        }

        return $bases;
    }

    /** Vista previa de la cuenta (POS, estado de cuenta, corte). El cobro real lo hace caja. */
    public function preview(Study $study): array
    {
        $lines = $this->lines($study);
        $tot = Iva::totales($this->basesByRate($lines));

        return [
            'billing_mode' => $this->esDesglosada($study) ? 'desglosada' : 'paquete',
            'lines' => $lines->values()->all(),
            'subtotal' => round($tot['subtotal'], 2),
            'tax' => $tot['tax'],
            'total' => $tot['total'],
            'breakdown' => $tot['breakdown'],
        ];
    }

    // ── Lista vigente ─────────────────────────────────────────────────────────────────────────

    /**
     * ¿Los servicios de este estudio se cobran con la LISTA VIGENTE? Solo si NO está pagado y:
     *  · sus servicios (sin la cafetería) suman $0 —la defensa de siempre: tarifa que faltaba al
     *    agendar y se fijó después en el catálogo; BETA-TEST-SONNET5.md §2.1—, o
     *  · el renglón de un servicio de cuenta DESGLOSADA está en $0: hasta el 11-nov-2026 nacía así
     *    a propósito; lo agendado y sin pagar toma el precio vigente al cobrar (el responsable del producto).
     */
    public function tomaListaVigente(Study $study): bool
    {
        $study->loadMissing(['studyTypes', 'costs.studyType']);
        $servicios = $this->sinCafeteria($study->costs);

        $enCero = (float) $servicios->sum('price') <= 0.0
            || $servicios->contains(fn ($c) => (float) $c->price <= 0.0 && $c->studyType?->cobraDesglosado());

        // El pago se consulta al final: solo los estudios con un servicio en $0 pagan esa consulta.
        return $enCero && ! $study->isPaid();
    }

    /**
     * CAJA (y la factura concentradora): escribe la lista vigente en los renglones de servicio del
     * estudio antes de cobrar, si `tomaListaVigente()`. Reconstruye SOLO esos renglones (precio y
     * honorarios, con `StudyCostService`); la cafetería y los `study_charges` no se tocan. Si la
     * lista no cambia nada (el servicio tampoco tiene precio de lista), no escribe. Deja bitácora
     * con el antes y el después.
     *
     * @return bool si reconstruyó
     */
    public function aplicarListaVigente(Study $study, ?int $userId): bool
    {
        if (! $this->tomaListaVigente($study)) {
            return false;
        }

        $resumen = fn (Collection $costs) => $this->sinCafeteria($costs)
            ->map(fn ($c) => ['study_type_id' => (int) $c->study_type_id, 'price' => round((float) $c->price, 2)])
            ->sortBy(fn ($r) => sprintf('%012d|%015.2f', $r['study_type_id'], $r['price']))->values()->all();
        $antes = $resumen($study->costs);
        if ($antes === $resumen($this->costosACobrar($study))) {
            return false;
        }

        DB::transaction(function () use ($study) {
            Cafeteria::sinCafeteria($study->costs())->delete();
            $this->costos->build($study, $this->tiposDeServicio($study)->pluck('id')->all(), (int) $study->payer_id);
        });
        $study->load('costs.studyType');

        $despues = $resumen($study->costs);
        $this->bitacora($study, 'STUDY_COSTS_LIST_PRICE', "Servicio del estudio #{$study->id} en \$0: toma el precio de lista vigente al cobrar ("
            .collect($despues)->map(fn ($r) => '$'.number_format($r['price'], 2).' s/IVA')->implode(', ').')',
            ['costs' => $antes], ['costs' => $despues], $userId, StudyCost::class);

        return true;
    }

    /**
     * Los renglones de `study_costs` tal como los cobrará la caja. Si el estudio toma la lista
     * vigente, los de servicio se arman EN MEMORIA igual que los dejará `aplicarListaVigente()`
     * (uno por servicio asignado, precio de lista de su dependencia); la cafetería queda como está.
     */
    private function costosACobrar(Study $study): Collection
    {
        if (! $this->tomaListaVigente($study)) {
            return $study->costs;
        }

        $cafId = Cafeteria::id();
        $cafeteria = $study->costs->filter(fn ($c) => $cafId !== null && (int) $c->study_type_id === (int) $cafId);
        $servicios = $this->tiposDeServicio($study)->map(function ($tipo) use ($study) {
            $cost = new StudyCost([
                'study_id' => $study->id,
                'study_type_id' => $tipo->id,
                'price' => $this->costos->precioDeLista((int) $tipo->id, (int) $study->payer_id),
            ]);

            return $cost->setRelation('studyType', $tipo);
        });

        return $cafeteria->concat($servicios)->values();
    }

    /** Los servicios asignados al estudio (pivote), sin la cafetería: lo que se reconstruye. */
    private function tiposDeServicio(Study $study): Collection
    {
        $cafId = Cafeteria::id();
        $tipos = $study->studyTypes->reject(fn ($t) => $cafId !== null && (int) $t->id === (int) $cafId)->values();

        // Si vienen recortados (p. ej. `studyTypes:id,name` en el corte), se leen completos: la
        // tasa de IVA del servicio (`iva_rate`) tiene que ser la misma que verá la caja.
        if ($tipos->contains(fn ($t) => ! array_key_exists('iva_rate', $t->getAttributes()) || ! array_key_exists('name', $t->getAttributes()))) {
            $tipos = StudyType::whereIn('id', $tipos->pluck('id'))->orderBy('id')->get();
        }

        return $tipos;
    }

    private function sinCafeteria(Collection $costs): Collection
    {
        $cafId = Cafeteria::id();

        return $costs->reject(fn ($c) => $cafId !== null && (int) $c->study_type_id === (int) $cafId);
    }

    // ── Altas y anulaciones ───────────────────────────────────────────────────────────────────

    /**
     * Un estudio pagado no admite cargos. La plantilla (`$soloDesglosada`) solo existe en cuenta
     * desglosada; lo fuera de paquete (manual, adicional) se carga en cualquier modo.
     */
    public function assertEditable(Study $study, bool $soloDesglosada = true): void
    {
        $study->loadMissing('payments');
        if ($study->isPaid()) {
            throw ValidationException::withMessages(['charge' => 'Este procedimiento ya se cobró: su cuenta ya no se puede modificar.']);
        }
        if ($soloDesglosada && ! $this->esDesglosada($study)) {
            throw ValidationException::withMessages(['charge' => 'Este servicio se cobra en PAQUETE (precio de lista): no lleva cuenta desglosada.']);
        }
    }

    /** Mensaje con el que se niega la plantilla cuando el servicio ya tiene precio. */
    public const PLANTILLA_INCLUIDA = 'El precio de esta cirugía ya incluye sala, anestesia, monitoreo y hospitalización: no se cargan los cargos de la plantilla.';

    /**
     * ¿El precio del servicio ya incluye la plantilla de cargos? Sí, si sus servicios (sin la
     * cafetería) se cobran con precio de lista mayor a $0, medido COMO LO COBRARÁ LA CAJA (con la
     * lista vigente si aplica: `costosACobrar`). decisión de producto, 11-nov-2026: «Precio +
     * insumos, sin plantilla». Sin precio de lista, la plantilla sigue como antes.
     */
    public function precioIncluyePlantilla(Study $study): bool
    {
        $study->loadMissing(['studyTypes', 'costs.studyType']);

        return (float) $this->sinCafeteria($this->costosACobrar($study))->sum('price') > 0.0;
    }

    /**
     * «Cargar cargos de la cirugía»: la plantilla de cargos hospitalarios de sus servicios.
     * IDEMPOTENTE: un cargo que ya está vigente en la cuenta no se vuelve a cargar. Se niega si el
     * precio del servicio ya la incluye (`precioIncluyePlantilla`); lo que ya esté cargado no se
     * toca.
     *
     * @return int renglones creados
     */
    public function loadTemplate(Study $study, ?int $userId): int
    {
        $this->assertEditable($study);
        if ($this->precioIncluyePlantilla($study)) {
            throw ValidationException::withMessages(['charge' => self::PLANTILLA_INCLUIDA]);
        }

        $creados = DB::transaction(function () use ($study, $userId) {
            $vigentes = StudyCharge::where('study_id', $study->id)->vigentes()
                ->whereNotNull('hospital_charge_id')->pluck('hospital_charge_id')->all();
            $creados = [];

            foreach ($study->studyTypes as $type) {
                $plantilla = $type->hospitalCharges()->active()->orderBy('sort')->orderBy('name')->get();
                foreach ($plantilla as $hc) {
                    if (in_array($hc->id, $vigentes, false)) {
                        continue;
                    }
                    $creados[] = $this->crearCargoHospitalario($study, $hc, (float) $hc->pivot->quantity, 'plantilla', $userId);
                    $vigentes[] = $hc->id;
                }
            }

            return $creados;
        });

        if ($creados) {
            $this->bitacora($study, 'STUDY_CHARGES_TEMPLATE', 'Cargos de la cirugía cargados a la cuenta del estudio #'.$study->id.': '
                .collect($creados)->map(fn ($c) => $c->description.' ×'.(float) $c->quantity)->implode(', '), null, [
                    'study_charge_ids' => collect($creados)->pluck('id')->all(),
                ], $userId);
        }

        return count($creados);
    }

    /** Agregar a mano un cargo hospitalario del catálogo (precio y tasa del catálogo). */
    public function addHospitalCharge(Study $study, HospitalCharge $hc, float $quantity, ?int $userId): StudyCharge
    {
        $this->assertEditable($study, false);
        if (! $hc->active || $hc->retired_at !== null) {
            throw ValidationException::withMessages(['hospital_charge_id' => 'Ese cargo está retirado del catálogo.']);
        }

        $charge = $this->crearCargoHospitalario($study, $hc, $quantity, 'manual', $userId);
        $this->bitacora($study, 'STUDY_CHARGE_ADD', "Cargo agregado al estudio #{$study->id}: {$charge->description} ×".(float) $charge->quantity
            .' a $'.number_format((float) $charge->unit_price, 2).' s/IVA', null, $charge->only(['id', 'kind', 'description', 'quantity', 'unit_price', 'iva_rate', 'source']), $userId);

        return $charge;
    }

    /** Anular un renglón (no se borra). */
    public function void(StudyCharge $charge, string $reason, ?int $userId): void
    {
        $study = $charge->study;
        $this->assertEditable($study, false);
        if ($charge->source === 'adicional') {
            throw ValidationException::withMessages(['charge' => 'Ese cargo es de un insumo adicional: se anula desde Insumos › Adicionales (devuelve la existencia).']);
        }
        if ($charge->voided_at !== null) {
            return;
        }

        $this->anular($charge, $reason, $userId);
        $this->bitacora($study, 'STUDY_CHARGE_VOID', "Cargo anulado en el estudio #{$study->id}: {$charge->description} — {$reason}",
            $charge->only(['id', 'kind', 'description', 'quantity', 'unit_price', 'iva_rate', 'source']), null, $userId);
    }

    /**
     * El CONSUMO de insumos/medicamentos del procedimiento se refleja en su cuenta.
     *
     * Se llama justo después de `MaterialConsumptionService::sync()` (misma transacción). Deja
     * un cargo vigente de origen `consumo` por material consumido, con la cantidad del
     * expediente y el precio al paciente del momento. Si la cantidad cambia, el cargo viejo se
     * ANULA y nace otro (rastro completo); si el consumo se quita (devolución/cancelación), su
     * cargo se anula. No hace nada si el estudio ya se pagó o se cobra en paquete: el
     * inventario se mueve igual, la cuenta no.
     *
     * Un instrumento REUTILIZABLE no genera cargo (precio por uso = 0: es activo fijo).
     *
     * @return array{created: int, voided: int}
     */
    public function syncFromConsumption(Study $study, ?int $userId): array
    {
        $study->unsetRelation('payments');
        if ($study->isPaid()) {
            return ['created' => 0, 'voided' => 0];
        }
        if (! $this->esDesglosada($study)) {
            // Paquete: el consumo del quirófano lo cubre el precio de lista. Lo que se cobra aparte
            // se registra a propósito como ADICIONAL (ver docblock de la clase).
            return ['created' => 0, 'voided' => 0];
        }

        $consumos = StudyMaterialConsumption::with('material.category')->where('study_id', $study->id)->get()->keyBy('material_id');
        $cargos = StudyCharge::where('study_id', $study->id)->vigentes()->where('source', 'consumo')->get();

        $anulados = [];
        $creados = [];

        DB::transaction(function () use ($study, $userId, $consumos, $cargos, &$anulados, &$creados) {
            $conCargo = [];
            foreach ($cargos as $cargo) {
                $consumo = $consumos[$cargo->material_id] ?? null;
                if ($consumo === null || ! $this->generaCargo($consumo->material)) {
                    $this->anular($cargo, 'Consumo cancelado o devuelto', $userId);
                    $anulados[] = $cargo;
                } elseif (abs((float) $consumo->quantity - (float) $cargo->quantity) > 0.001 || isset($conCargo[$cargo->material_id])) {
                    $this->anular($cargo, 'Cantidad corregida a '.(float) $consumo->quantity, $userId);
                    $anulados[] = $cargo;
                } else {
                    $conCargo[$cargo->material_id] = true;
                }
            }

            foreach ($consumos as $materialId => $consumo) {
                if (isset($conCargo[$materialId]) || ! $this->generaCargo($consumo->material)) {
                    continue;
                }
                $m = $consumo->material;
                $creados[] = StudyCharge::create([
                    'study_id' => $study->id,
                    'kind' => Iva::kindForMaterial($m),
                    'material_id' => $m->id,
                    'description' => $m->name,
                    'quantity' => round((float) $consumo->quantity, 2),
                    'unit_price' => round($m->patientPricePerUse(), 2),
                    'iva_rate' => Iva::forMaterial($m),
                    'source' => 'consumo',
                    'area' => 'quirofano',
                    'created_by' => $userId,
                ]);
            }
        });

        if ($creados || $anulados) {
            $this->bitacora($study, 'STUDY_CHARGES_CONSUMPTION', "Cuenta del estudio #{$study->id} actualizada por el consumo: "
                .count($creados).' cargo(s) nuevo(s), '.count($anulados).' anulado(s)',
                ['voided_ids' => collect($anulados)->pluck('id')->all()],
                ['created_ids' => collect($creados)->pluck('id')->all()], $userId);
        }

        return ['created' => count($creados), 'voided' => count($anulados)];
    }

    /**
     * Cargo de un insumo ADICIONAL (recuperación/piso). Se cobra en cualquier modo: está fuera
     * del paquete y, en desglosada, es un renglón más. Precio al paciente del momento (snapshot).
     * Un instrumento reutilizable no genera cargo.
     */
    public function cargarAdicional(Study $study, \App\Models\StudySupplyAddition $adicional, ?int $userId): ?StudyCharge
    {
        $this->assertEditable($study, false);
        $m = $adicional->material()->with('category')->first();
        if (! $this->generaCargo($m)) {
            return null;
        }

        return StudyCharge::create([
            'study_id' => $study->id,
            'kind' => Iva::kindForMaterial($m),
            'material_id' => $m->id,
            'description' => $m->name,
            'quantity' => round((float) $adicional->quantity, 2),
            'unit_price' => round($m->patientPricePerUse(), 2),
            'iva_rate' => Iva::forMaterial($m),
            'source' => 'adicional',
            'area' => $adicional->area,
            'created_by' => $userId,
        ]);
    }

    /** Anula el cargo de un adicional que se anula (lo llama `StudySupplyService`). */
    public function anularCargoDeAdicional(StudyCharge $charge, string $reason, ?int $userId): void
    {
        $this->assertEditable($charge->study, false);
        if ($charge->voided_at === null) {
            $this->anular($charge, $reason, $userId);
        }
    }

    // ── Internos ──────────────────────────────────────────────────────────────────────────────

    private function generaCargo(?Material $material): bool
    {
        return $material !== null && $material->reuseType() !== \App\Enums\ReuseType::REUTILIZABLE;
    }

    private function crearCargoHospitalario(Study $study, HospitalCharge $hc, float $quantity, string $source, ?int $userId): StudyCharge
    {
        return StudyCharge::create([
            'study_id' => $study->id,
            'kind' => 'cargo_hospitalario',
            'hospital_charge_id' => $hc->id,
            'description' => $hc->name,
            'quantity' => round($quantity, 2),
            'unit_price' => round((float) $hc->price, 2),
            'iva_rate' => Iva::forHospitalCharge($hc),
            'source' => $source,
            'created_by' => $userId,
        ]);
    }

    private function anular(StudyCharge $charge, string $reason, ?int $userId): void
    {
        $charge->forceFill([
            'voided_at' => now(),
            'voided_by' => $userId,
            'void_reason' => mb_substr($reason, 0, 255),
        ])->save();
    }

    /** El servicio al que se atribuyen los cargos: el primero que no sea la cafetería. */
    private function tipoBase(Study $study): ?int
    {
        $cafId = Cafeteria::id();
        $tipo = $study->studyTypes->first(fn ($t) => (int) $t->id !== (int) $cafId);

        return $tipo?->id ?? $study->costs->first()?->study_type_id;
    }

    private function bitacora(Study $study, string $action, string $description, ?array $old, ?array $new, ?int $userId, string $modelType = StudyCharge::class): void
    {
        AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => $modelType,
            'description' => mb_substr($description, 0, 2000),
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
