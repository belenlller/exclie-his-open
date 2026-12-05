<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\HospitalCharge;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PriceList;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * H2 (revisión del 11-nov-2026) · La FACTURA CONCENTRADORA dice en pantalla lo que timbra.
 *
 * Antes la pantalla sumaba `study_costs.price` y el navegador le ponía el 16 %: de una cirugía de
 * cuenta desglosada con el servicio en $0 (lista $20,000) y sala $4,500 mostraba $0.00 y se
 * timbraban $28,420. Ahora pendientes y vista previa salen del servidor con la misma cuenta que
 * cobra caja (`InvoiceService::cuentaConcentradora`). Facturapi va simulado.
 */
class ConcentradoraDiceLoQueTimbraTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private Payer $dependencia;

    private Modality $modality;

    private StudyType $cirugia;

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
        Storage::fake('local');
        config(['services.facturapi.api_key' => 'sk_test']);
        Http::fake([
            '*/invoices/*/xml' => Http::response('<cfdi/>', 200),
            '*/invoices/*/pdf' => Http::response('%PDF-1.4', 200),
            '*/customers*' => Http::response(['id' => 'cus_test'], 200),
            '*/invoices*' => Http::response(['id' => 'inv_test', 'uuid' => 'UUID-H2', 'folio_number' => 1], 200),
        ]);
        Emisor::query()->delete();
        Emisor::create([
            'name' => 'Emisor de prueba', 'rfc' => 'EKU9003173C9', 'active' => true,
            'default_sat_product_key' => '85121800', 'default_sat_unit_key' => 'E48', 'default_cfdi_use' => 'G03',
        ]);

        $this->branch = Branch::create(['name' => 'Unidad de prueba']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->branch->id]);
        $this->dependencia = Payer::create(['name' => 'Aseguradora de prueba']);
        $this->modality = Modality::create(['name' => 'Cirugía', 'code' => 'CIRH2', 'active' => true]);
        $this->cirugia = StudyType::create([
            'modality_id' => $this->modality->id, 'name' => 'Cirugía de prueba', 'active' => true, 'is_qx' => true,
            'billing_mode' => 'desglosada',
        ]);
        $this->sala = HospitalCharge::create(['name' => 'Uso de sala de prueba', 'price' => 4500, 'iva_rate' => 0.16]);
        $this->cirugia->hospitalCharges()->attach($this->sala->id, ['quantity' => 1]);
        PriceList::create(['study_type_id' => $this->cirugia->id, 'payer_id' => $this->dependencia->id, 'price' => 20000]);
    }

    /**
     * Cirugía desglosada agendada con el servicio en $0 (antes del 11-nov-2026) + sala agregada a
     * mano (con precio de lista la plantilla ya no se carga; lo agregado a mano sí se cobra).
     */
    private function cirugiaEnCero(): Study
    {
        $patient = Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'CHIHUAHUA', 'state' => 'CHIHUAHUA', 'phone_primary' => '5550000000',
        ]);
        $study = Study::create(['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->dependencia->id, 'study_date' => now()]);
        $study->studyTypes()->attach($this->cirugia->id);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $this->cirugia->id, 'price' => 0]);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/cargos", ['hospital_charge_id' => $this->sala->id, 'quantity' => 1])->assertOk();

        return $study->fresh();
    }

    private function pendientes(): array
    {
        return $this->actingAs($this->admin)->getJson('/facturas/concentradora/pendientes?'.http_build_query([
            'payer_id' => $this->dependencia->id,
        ]))->assertOk()->json();
    }

    private function vistaPrevia(array $ids)
    {
        return $this->actingAs($this->admin)->postJson('/facturas/concentradora/vista-previa', [
            'payer_id' => $this->dependencia->id, 'study_ids' => $ids,
        ]);
    }

    private function timbrar(array $ids)
    {
        $client = Client::create([
            'legal_name' => 'ASEGURADORA DE PRUEBA SA', 'tax_id' => 'BBB010101BBB', 'tax_system' => '601', 'zip' => '01000',
            'default_cfdi_use' => 'G03', 'created_by' => $this->admin->id,
        ]);

        return $this->actingAs($this->admin)->post('/facturas/concentradora', [
            'payer_id' => $this->dependencia->id, 'study_ids' => $ids, 'payment_method' => 'transferencia', 'client_id' => $client->id,
        ]);
    }

    public function test_la_pantalla_dice_lo_que_timbra_aun_con_el_servicio_desglosado_en_cero(): void
    {
        $study = $this->cirugiaEnCero();

        // (20,000 de lista + 4,500 de sala) × 1.16 = 28,420.
        $lista = $this->pendientes();
        $fila = collect($lista['studies'])->firstWhere('id', $study->id);
        $this->assertEquals(28420.00, $fila['total'], 'El renglón de pendientes ya no dice $0.00.');
        $this->assertEquals(24500.00, $fila['subtotal']);
        $this->assertEquals(3920.00, $fila['tax']);
        $this->assertArrayNotHasKey('amount', $fila, 'Ya no viaja el Σ study_costs que el navegador multiplicaba por 1.16.');

        $previa = $this->vistaPrevia([$study->id])->assertOk()->json();
        $this->assertEquals(24500.00, $previa['subtotal']);
        $this->assertEquals(3920.00, $previa['tax']);
        $this->assertEquals(28420.00, $previa['total']);
        $this->assertEquals(0.0, (float) StudyCost::where('study_id', $study->id)->value('price'), 'La vista previa no escribe.');

        $this->timbrar([$study->id])->assertSessionHasNoErrors();

        $invoice = Invoice::where('type', Invoice::TYPE_CONCENTRADORA)->firstOrFail();
        $this->assertSame(Invoice::STATUS_STAMPED, $invoice->status);
        $this->assertEquals($previa['total'], (float) $invoice->total, 'Timbrado = lo que dijo la pantalla.');
        $this->assertEquals($previa['tax'], (float) $invoice->tax);
        $this->assertEquals($previa['subtotal'], (float) $invoice->subtotal);
        $p = Payment::firstOrFail();
        $this->assertEquals($previa['total'], (float) $p->total, 'Cobro = lo que dijo la pantalla.');
        $this->assertEquals(20000.0, (float) StudyCost::where('study_id', $study->id)->value('price'), 'Al timbrar, el servicio quedó con la lista vigente.');

        Http::assertSent(function ($req) {
            if (! str_ends_with(parse_url($req->url(), PHP_URL_PATH), '/invoices') || $req->method() !== 'POST') {
                return false;
            }
            $precios = collect($req->data()['items'])->pluck('product.price')->map(fn ($v) => (float) $v)->sort()->values()->all();

            return $precios === [4500.0, 20000.0];
        });
    }

    public function test_con_varios_estudios_y_tasas_mezcladas_la_vista_previa_cuadra_al_centavo(): void
    {
        $cirugia = $this->cirugiaEnCero();

        // Un medicamento al 0 % en la cirugía (consumo) y un segundo estudio de paquete con centavos.
        $meds = ProductCategory::create(['name' => 'Medicamentos', 'slug' => 'medicamentos-h2', 'is_medication' => true, 'active' => true]);
        $analgesico = Material::create(['name' => 'Analgésico de prueba', 'cost' => 50, 'sale_price' => 80, 'product_category_id' => $meds->id, 'active' => true]);
        MaterialStock::create(['material_id' => $analgesico->id, 'branch_id' => $this->branch->id, 'quantity' => 100]);
        $this->actingAs($this->admin)->put("/studies/{$cirugia->id}/materials", ['items' => [['material_id' => $analgesico->id, 'quantity' => 3]]])
            ->assertSessionHasNoErrors();

        $consulta = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Consulta de prueba', 'active' => true]);
        $otro = Study::create(['patient_id' => $cirugia->patient_id, 'branch_id' => $this->branch->id, 'payer_id' => $this->dependencia->id, 'study_date' => now()]);
        $otro->studyTypes()->attach($consulta->id);
        StudyCost::create(['study_id' => $otro->id, 'study_type_id' => $consulta->id, 'price' => 1234.57]);

        $ids = [$cirugia->id, $otro->id];
        $previa = $this->vistaPrevia($ids)->assertOk()->json();
        // 16 %: 20,000 + 4,500 + 1,234.57 = 25,734.57 → IVA 4,117.53 · 0 %: 240 · total 30,092.10.
        $this->assertEquals(25974.57, $previa['subtotal']);
        $this->assertEquals(4117.53, $previa['tax']);
        $this->assertEquals(30092.10, $previa['total']);
        $this->assertCount(2, $previa['breakdown']);

        $this->timbrar($ids)->assertSessionHasNoErrors();

        $invoice = Invoice::where('type', Invoice::TYPE_CONCENTRADORA)->firstOrFail();
        $p = Payment::firstOrFail();
        foreach (['subtotal', 'tax', 'total'] as $campo) {
            $this->assertEquals($previa[$campo], (float) $invoice->{$campo}, "Factura: {$campo}");
            $this->assertEquals($previa[$campo], (float) $p->{$campo}, "Cobro: {$campo}");
        }
    }

    public function test_la_vista_previa_rechaza_lo_que_la_concentradora_rechazaria_y_no_escribe(): void
    {
        $study = $this->cirugiaEnCero();
        $otraDependencia = Payer::create(['name' => 'Otra dependencia de prueba']);
        $ajeno = Study::create(['patient_id' => $study->patient_id, 'branch_id' => $this->branch->id, 'payer_id' => $otraDependencia->id, 'study_date' => now()]);

        $this->vistaPrevia([$study->id, $ajeno->id])->assertStatus(422)
            ->assertJsonPath('message', 'Algún estudio no pertenece a la dependencia seleccionada.');
        $this->vistaPrevia([])->assertStatus(422);

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, Invoice::count());
        $this->assertEquals(0.0, (float) StudyCost::where('study_id', $study->id)->value('price'));
    }

    public function test_solo_quien_factura_ve_la_vista_previa(): void
    {
        $study = $this->cirugiaEnCero();
        $enfermeria = User::factory()->create(['role' => UserRole::ENFERMERIA, 'active' => true, 'branch_id' => $this->branch->id]);

        $this->actingAs($enfermeria)->postJson('/facturas/concentradora/vista-previa', [
            'payer_id' => $this->dependencia->id, 'study_ids' => [$study->id],
        ])->assertForbidden();
    }
}
