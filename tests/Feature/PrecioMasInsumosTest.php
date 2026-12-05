<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\HospitalCharge;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\PriceList;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCharge;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use App\Services\StudyAccountService;
use App\Services\StudyCostService;
use App\Support\Cafeteria;
use App\Support\Iva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COBRO «PRECIO MÁS INSUMOS MÁS IVA» (decisión de producto, 11-nov-2026). ESTO TOCA DINERO.
 *
 *  · `desglosada` cobra el precio de lista del servicio + todos los cargos vigentes + cafetería,
 *    cada renglón con su tasa de IVA. `paquete` no cambia.
 *  · Una cirugía SIN pagar con el servicio en $0 (agendada antes de la regla) toma la lista
 *    vigente al cobrar, y la vista previa (POS, lista de trabajo, estado de cuenta, sábana, corte)
 *    dice desde antes lo mismo que cobra la caja.
 *  · «Precio + insumos, sin plantilla»: con precio de lista, la plantilla de cargos no se carga
 *    (el precio ya la incluye); un cargo agregado a mano sí se cobra.
 *
 * Escenario (precios sin IVA):
 *   Servicio (lista)         $20,000.00   IVA 16 %
 *   Gasa (insumo)        2 × $150 = $300  IVA 16 %
 *   Ketorolaco (medic.)  3 × $80  = $240  IVA 0 %
 *   Uso de sala (cargo A MANO) $4,500.00  IVA 16 %
 */
class PrecioMasInsumosTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private Payer $payer;

    private Modality $modality;

    private StudyType $cirugia;

    private Material $gasa;

    private Material $ketorolaco;

    private HospitalCharge $sala;

    private function olvidarAjustes(): void
    {
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->olvidarAjustes();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->olvidarAjustes();
        $this->branch = Branch::create(['name' => 'Unidad de prueba']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->branch->id]);
        $this->payer = Payer::create(['name' => 'Particular de prueba']);
        $this->modality = Modality::create(['name' => 'Cirugía', 'code' => 'CIRPM', 'active' => true]);

        $this->cirugia = StudyType::create([
            'modality_id' => $this->modality->id, 'name' => 'Cirugía de prueba', 'active' => true, 'is_qx' => true,
            'billing_mode' => 'desglosada',
        ]);
        $this->sala = HospitalCharge::create(['name' => 'Uso de sala de prueba', 'price' => 4500, 'iva_rate' => 0.16]);
        $this->cirugia->hospitalCharges()->attach($this->sala->id, ['quantity' => 1]);
        PriceList::create(['study_type_id' => $this->cirugia->id, 'payer_id' => $this->payer->id, 'price' => 20000]);

        $insumos = ProductCategory::create(['name' => 'Material de curación', 'slug' => 'curacion-pm', 'is_medication' => false, 'active' => true]);
        $medicamentos = ProductCategory::create(['name' => 'Medicamentos', 'slug' => 'medicamentos-pm', 'is_medication' => true, 'active' => true]);
        $this->gasa = Material::create(['name' => 'Gasa de prueba', 'cost' => 100, 'sale_price' => 150, 'product_category_id' => $insumos->id, 'active' => true]);
        $this->ketorolaco = Material::create(['name' => 'Analgésico de prueba', 'cost' => 50, 'sale_price' => 80, 'product_category_id' => $medicamentos->id, 'active' => true]);
        foreach ([$this->gasa, $this->ketorolaco] as $m) {
            MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->branch->id, 'quantity' => 100]);
        }
    }

    private function paciente(): Patient
    {
        return Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'CHIHUAHUA', 'state' => 'CHIHUAHUA', 'phone_primary' => '5550000000',
        ]);
    }

    /**
     * Estudio agendado. Con `$precioEnRenglon = null` sus costos los arma el servidor como al
     * agendar HOY (`StudyCostService`); con un número, el renglón se deja con ese precio (p. ej.
     * $0: una cirugía desglosada agendada antes del 11-nov-2026).
     */
    private function estudio(array $tipos, ?float $precioEnRenglon = null): Study
    {
        $study = Study::create(['patient_id' => $this->paciente()->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id, 'study_date' => now()]);
        $study->studyTypes()->attach(collect($tipos)->pluck('id')->all());
        if ($precioEnRenglon === null) {
            app(StudyCostService::class)->build($study, collect($tipos)->pluck('id')->all(), $this->payer->id);
        } else {
            foreach ($tipos as $t) {
                StudyCost::create(['study_id' => $study->id, 'study_type_id' => $t->id, 'price' => $precioEnRenglon]);
            }
        }

        return $study->fresh();
    }

    /**
     * Consumo de quirófano (gasa 2, analgésico 3) + la sala agregada A MANO (con precio de lista
     * la plantilla no se carga; un cargo a mano es un extra y sí se cobra).
     */
    private function cargarCuenta(Study $study): void
    {
        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['items' => [
            ['material_id' => $this->gasa->id, 'quantity' => 2],
            ['material_id' => $this->ketorolaco->id, 'quantity' => 3],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/cargos", ['hospital_charge_id' => $this->sala->id, 'quantity' => 1])
            ->assertOk();
    }

    private function cobrar(Study $study, float $monto)
    {
        return $this->actingAs($this->admin)->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [['method' => 'efectivo', 'amount' => $monto]],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ]);
    }

    private function reporte(string $tipo): array
    {
        if ($tipo === 'sabana') {
            $filtros = \App\Domain\Reports\ReportFilters::fromRequest(\Illuminate\Http\Request::create('/reports', 'GET', [
                'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(),
            ]), null);

            return app(\App\Domain\Reports\SabanaService::class)->build($filtros);
        }

        return $this->actingAs($this->admin)->get('/reports?'.http_build_query([
            'tipo' => $tipo, 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(),
        ]))->assertOk()->viewData('page')['props']['report'];
    }

    /** Lo que dicen de un estudio SIN pagar las seis pantallas que lo muestran. */
    private function loQueDicenLasPantallas(Study $study): array
    {
        $main = $this->actingAs($this->admin)->get('/main')->assertOk()->viewData('page')['props'];
        $corteDelDia = $this->actingAs($this->admin)->get('/corte')->assertOk()->viewData('page')['props'];

        return [
            'pos' => (float) $this->actingAs($this->admin)->getJson("/studies/{$study->id}/cuenta")->assertOk()->json('total'),
            'lista_de_trabajo' => (float) collect($main['studies'])->firstWhere('id', $study->id)['cuenta']['total'],
            'estado_de_cuenta' => (float) $this->actingAs($this->admin)->get("/patients/{$study->patient_id}/statement")->assertOk()->viewData('rows')->first()['charge'],
            'sabana' => (float) $this->reporte('sabana')['totals']['pending'],
            'corte_reporte' => (float) $this->reporte('corte')['totals']['pending'],
            'corte_del_dia' => (float) collect($corteDelDia['pendientes'])->sum('cantidad'),
        ];
    }

    // ── Desglosada cobra precio + cargos ─────────────────────────────────────────────────────

    public function test_desglosada_cobra_precio_de_lista_mas_cargos_con_iva_por_tasa(): void
    {
        $study = $this->estudio([$this->cirugia]);
        $this->assertEquals(20000.0, (float) StudyCost::where('study_id', $study->id)->value('price'), 'Nace con el precio de lista.');
        $this->cargarCuenta($study);

        // Subtotal 20,000 + 300 + 240 + 4,500 = 25,040 · IVA 16 % sobre 24,800 = 3,968 · total 29,008.
        $this->cobrar($study, 29008.00)->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals(25040.00, (float) $p->subtotal);
        $this->assertEquals(3968.00, (float) $p->tax, 'El medicamento va a 0 %; servicio, insumo y cargo al 16 %.');
        $this->assertEquals(29008.00, (float) $p->total);
        $this->assertSame(['0.0000', '0.1600'], collect($p->tax_breakdown)->map(fn ($b) => Iva::key($b['rate']))->all());

        $servicio = PaymentCategory::where('kind', 'servicio')->firstOrFail();
        $this->assertEquals(20000.00, (float) $servicio->unit_price);
        $this->assertEquals(0.16, (float) $servicio->iva_rate);
        $this->assertEquals(3200.00, (float) $servicio->tax);
        $this->assertSame(1, PaymentCategory::where('kind', 'medicamento')->count());
        $this->assertSame(1, PaymentCategory::where('kind', 'cargo_hospitalario')->count());

        $recibo = $this->actingAs($this->admin)->get("/payments/{$p->id}/receipt")->assertOk();
        $recibo->assertSee('Cirugía de prueba')->assertSee('$20,000.00')->assertSee('$29,008.00');
    }

    public function test_desglosada_agendada_en_cero_toma_la_lista_al_cobrar_y_todas_las_pantallas_lo_dicen_antes(): void
    {
        // Agendada antes del 11-nov-2026: su renglón de servicio nació en $0.
        $study = $this->estudio([$this->cirugia], 0.0);
        $cafeteria = StudyCost::create(['study_id' => $study->id, 'study_type_id' => Cafeteria::studyType()->id, 'price' => 200]);
        $this->cargarCuenta($study);
        $cargosAntes = StudyCharge::where('study_id', $study->id)->orderBy('id')->get(['id', 'quantity', 'unit_price', 'voided_at'])->toArray();

        // 20,000 + cafetería 200 + 300 + 240 + 4,500 = 25,240 · IVA 16 % sobre 25,000 = 4,000 → 29,240.
        $esperado = 29240.00;
        foreach ($this->loQueDicenLasPantallas($study) as $pantalla => $total) {
            $this->assertEqualsWithDelta($esperado, $total, 0.001, "La pantalla «{$pantalla}» debe decir lo que cobrará la caja.");
        }
        $this->assertEquals(0.0, (float) StudyCost::where('study_id', $study->id)->where('study_type_id', $this->cirugia->id)->value('price'),
            'Las vistas previas no escriben nada.');

        $this->cobrar($study, $esperado)->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals($esperado, (float) $p->total, 'Caja cobra lo mismo que dijo la vista previa.');
        $this->assertEquals(25240.00, (float) $p->subtotal);
        $this->assertEquals(20000.00, (float) StudyCost::where('study_id', $study->id)->where('study_type_id', $this->cirugia->id)->value('price'),
            'El renglón de servicio quedó con la lista vigente.');
        $this->assertSame(200.0, (float) $cafeteria->fresh()->price, 'La cafetería no se toca (mismo renglón).');
        $this->assertSame($cargosAntes, StudyCharge::where('study_id', $study->id)->orderBy('id')->get(['id', 'quantity', 'unit_price', 'voided_at'])->toArray(),
            'Los cargos no se tocan.');
        $log = AuditLog::where('action', 'STUDY_COSTS_LIST_PRICE')->where('study_id', $study->id)->firstOrFail();
        $this->assertEquals(0.0, $log->old_values['costs'][0]['price']);
        $this->assertEquals(20000.0, $log->new_values['costs'][0]['price']);
    }

    public function test_la_lista_vigente_respeta_la_tasa_propia_del_servicio_aunque_la_pantalla_lo_cargue_recortado(): void
    {
        // El corte del día carga `studyTypes:id,name`: la tasa del servicio tiene que salir igual.
        $this->cirugia->update(['iva_rate' => 0.08]);
        $study = $this->estudio([$this->cirugia], 0.0);

        // 20,000 al 8 % = 21,600.
        foreach ($this->loQueDicenLasPantallas($study) as $pantalla => $total) {
            $this->assertEqualsWithDelta(21600.00, $total, 0.001, "La pantalla «{$pantalla}» debe decir lo que cobrará la caja.");
        }
        $this->cobrar($study, 21600.00)->assertSessionHasNoErrors();
        $this->assertEquals(21600.00, (float) Payment::firstOrFail()->total);
    }

    public function test_desglosada_en_cero_junto_a_un_servicio_con_precio_tambien_toma_la_lista(): void
    {
        // Un renglón desglosado en $0 basta (aunque otro servicio del estudio sí tenga precio): se
        // reconstruyen TODOS los renglones de servicio con la lista vigente, como en la defensa de siempre.
        $curacion = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Curación de prueba', 'active' => true]);
        PriceList::create(['study_type_id' => $curacion->id, 'payer_id' => $this->payer->id, 'price' => 500]);
        $study = Study::create(['patient_id' => $this->paciente()->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id, 'study_date' => now()]);
        $study->studyTypes()->attach([$this->cirugia->id, $curacion->id]);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->cirugia->id, 'price' => 0]);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $curacion->id, 'price' => 500]);

        $preview = app(StudyAccountService::class)->preview($study->fresh());
        $this->assertEquals(20500.00, $preview['subtotal']);

        $this->cobrar($study, $preview['total'])->assertSessionHasNoErrors();
        $this->assertEquals($preview['total'], (float) Payment::firstOrFail()->total);
        $this->assertEquals(23780.00, (float) Payment::firstOrFail()->total);
    }

    // ── Paquete no cambia ────────────────────────────────────────────────────────────────────

    public function test_paquete_no_cambia(): void
    {
        $paquete = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Paquete de prueba', 'active' => true, 'is_qx' => true]);
        $otro = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Consulta de prueba', 'active' => true]);
        PriceList::create(['study_type_id' => $paquete->id, 'payer_id' => $this->payer->id, 'price' => 1500]);
        PriceList::create(['study_type_id' => $otro->id, 'payer_id' => $this->payer->id, 'price' => 300]);

        // 1) Con precio en su renglón: se cobra ese precio aunque la lista ya diga otra cosa, y el
        //    consumo del quirófano no genera cargos.
        $conPrecio = $this->estudio([$paquete], 1000.0);
        $this->actingAs($this->admin)->put("/studies/{$conPrecio->id}/materials", ['items' => [['material_id' => $this->gasa->id, 'quantity' => 2]]])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, StudyCharge::where('study_id', $conPrecio->id)->count());
        $this->assertEquals(1160.00, app(StudyAccountService::class)->preview($conPrecio->fresh())['total']);
        $this->cobrar($conPrecio, 1160.00)->assertSessionHasNoErrors();
        $this->assertEquals(1160.00, (float) Payment::latest('id')->firstOrFail()->total);
        $this->assertEquals(1000.0, (float) StudyCost::where('study_id', $conPrecio->id)->value('price'), 'No se reconstruye.');

        // 2) Con un servicio en $0 y otro con precio: NO toma la lista (la regla de siempre en
        //    paquete pide que TODOS sumen $0).
        $mixto = $this->estudio([$paquete, $otro], 0.0);
        StudyCost::where('study_id', $mixto->id)->where('study_type_id', $otro->id)->update(['price' => 300]);
        $this->assertEquals(348.00, app(StudyAccountService::class)->preview($mixto->fresh())['total']);
        $this->cobrar($mixto, 348.00)->assertSessionHasNoErrors();
        $this->assertEquals(348.00, (float) Payment::latest('id')->firstOrFail()->total);

        // 3) Todo en $0: la defensa de siempre (lista vigente) y la vista previa ya lo dice.
        $enCero = $this->estudio([$paquete], 0.0);
        $this->assertEquals(1740.00, app(StudyAccountService::class)->preview($enCero->fresh())['total']);
        $this->cobrar($enCero, 1740.00)->assertSessionHasNoErrors();
        $this->assertEquals(1740.00, (float) Payment::latest('id')->firstOrFail()->total);
        $this->assertEquals(1500.0, (float) StudyCost::where('study_id', $enCero->id)->value('price'));
    }

    public function test_un_estudio_pagado_no_se_toca(): void
    {
        // Cobrado con el servicio en $0 (no había lista); después se fija la lista.
        PriceList::where('study_type_id', $this->cirugia->id)->delete();
        $study = $this->estudio([$this->cirugia], 0.0);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk();
        $this->cobrar($study, 5220.00)->assertSessionHasNoErrors();
        PriceList::create(['study_type_id' => $this->cirugia->id, 'payer_id' => $this->payer->id, 'price' => 20000]);

        $study = $study->fresh();
        $account = app(StudyAccountService::class);
        $this->assertFalse($account->tomaListaVigente($study));
        $this->assertFalse($account->aplicarListaVigente($study, $this->admin->id));
        $this->assertEquals(5220.00, $account->preview($study)['total'], 'Lo pagado no se re-cotiza.');
        $this->assertEquals(0.0, (float) StudyCost::where('study_id', $study->id)->value('price'));
        $fila = $this->actingAs($this->admin)->get("/patients/{$study->patient_id}/statement")->assertOk()->viewData('rows')->first();
        $this->assertEquals(0.0, $fila['balance'], 'El estado de cuenta no inventa una deuda.');
        $this->assertFalse(AuditLog::where('action', 'STUDY_COSTS_LIST_PRICE')->exists());
    }

    // ── H4 · Sin una consulta de la cafetería por estudio ────────────────────────────────────

    public function test_la_lista_de_trabajo_consulta_la_cafeteria_una_sola_vez(): void
    {
        Cafeteria::studyType();
        foreach (range(1, 6) as $i) {
            $this->estudio([$this->cirugia], $i % 2 ? 0.0 : null); // mitad en $0 (lista vigente), mitad con precio
        }

        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $props = $this->actingAs($this->admin)->get('/main')->assertOk()->viewData('page')['props'];
        $consultas = collect(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertCount(6, $props['studies']);
        $deCafeteria = $consultas->filter(fn ($q) => in_array(Cafeteria::NOMBRE, $q['bindings'], true))->count();
        $this->assertLessThanOrEqual(1, $deCafeteria, 'Cafetería: una consulta por petición, no varias por estudio.');
    }

    // ── «Precio + insumos, sin plantilla» (decisión de producto, 11-nov-2026) ────────────────────────────

    public function test_con_precio_la_plantilla_se_niega_y_el_boton_no_aparece(): void
    {
        // Con el precio en su renglón y con el renglón en $0 que toma la lista vigente: las dos
        // se cobran con precio, así que ninguna carga la plantilla.
        foreach ([$this->estudio([$this->cirugia]), $this->estudio([$this->cirugia], 0.0)] as $study) {
            $this->actingAs($this->admin)->getJson("/studies/{$study->id}/cuenta")->assertOk()
                ->assertJsonPath('has_template', false)
                ->assertJsonPath('precio_incluye_plantilla', true);

            $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertStatus(422)
                ->assertJsonPath('message', StudyAccountService::PLANTILLA_INCLUIDA);
            $this->assertSame(0, StudyCharge::where('study_id', $study->id)->count(), 'No se cargó ningún renglón.');
        }
    }

    public function test_sin_precio_de_lista_la_plantilla_se_carga_como_antes(): void
    {
        PriceList::where('study_type_id', $this->cirugia->id)->delete();
        $study = $this->estudio([$this->cirugia]);
        $this->assertEquals(0.0, (float) StudyCost::where('study_id', $study->id)->value('price'));

        $this->actingAs($this->admin)->getJson("/studies/{$study->id}/cuenta")->assertOk()
            ->assertJsonPath('has_template', true)
            ->assertJsonPath('precio_incluye_plantilla', false);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk();

        $cargo = StudyCharge::where('study_id', $study->id)->firstOrFail();
        $this->assertSame('plantilla', $cargo->source);
        $this->cobrar($study, 5220.00)->assertSessionHasNoErrors();
        $this->assertEquals(5220.00, (float) Payment::firstOrFail()->total, 'Solo la plantilla: 4,500 × 1.16.');
    }

    public function test_un_cargo_agregado_a_mano_se_cobra_junto_al_precio(): void
    {
        $study = $this->estudio([$this->cirugia]);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/cargos", ['hospital_charge_id' => $this->sala->id, 'quantity' => 1])
            ->assertOk();

        // (20,000 + 4,500) × 1.16 = 28,420.
        $this->assertEquals(28420.00, app(StudyAccountService::class)->preview($study->fresh())['total']);
        $this->cobrar($study, 28420.00)->assertSessionHasNoErrors();
        $this->assertEquals(28420.00, (float) Payment::firstOrFail()->total);
        $cargo = StudyCharge::where('study_id', $study->id)->firstOrFail();
        $this->assertSame('manual', $cargo->source);
        $this->assertSame($cargo->id, (int) PaymentCategory::where('kind', 'cargo_hospitalario')->value('study_charge_id'), 'El cargo a mano va en el cobro.');
    }

    public function test_un_cargo_de_plantilla_que_ya_estaba_no_se_toca(): void
    {
        // Producción no tiene ninguno hoy; si existiera, el código no lo anula ni lo borra.
        $study = $this->estudio([$this->cirugia]);
        $previo = StudyCharge::create(['study_id' => $study->id, 'kind' => 'cargo_hospitalario', 'hospital_charge_id' => $this->sala->id,
            'description' => 'Uso de sala de prueba', 'quantity' => 1, 'unit_price' => 4500, 'iva_rate' => 0.16, 'source' => 'plantilla']);

        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertStatus(422);
        $this->assertNull($previo->fresh()->voided_at);
        $this->assertSame(1, StudyCharge::where('study_id', $study->id)->count());
    }
}
