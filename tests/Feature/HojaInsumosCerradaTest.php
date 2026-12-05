<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\HospitalCharge;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialStock;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCharge;
use App\Models\StudyCost;
use App\Models\StudyMaterialConsumption;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 5-dic-2026: una hoja de insumos CERRADA es inmutable hasta «Reabrir consumo» con
 * motivo. Antes la revisión del cierre dependía de que la petición trajera `mode`: un
 * `PUT /studies/{id}/materials` sin él (y con `items: []`) devolvía al almacén todo lo consumido
 * y anulaba los cargos de la cuenta del paciente. La cuenta es desglosada para que cualquier
 * movimiento en ella se note.
 */
class HojaInsumosCerradaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private Material $gasa;

    private Material $ketorolaco;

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

        $insumos = ProductCategory::create(['name' => 'Material de curación', 'slug' => 'curacion', 'is_medication' => false, 'active' => true]);
        $medicamentos = ProductCategory::create(['name' => 'Medicamentos', 'slug' => 'medicamentos', 'is_medication' => true, 'active' => true]);
        $this->gasa = Material::create(['name' => 'Gasa estéril', 'cost' => 100, 'sale_price' => 150, 'product_category_id' => $insumos->id, 'active' => true]);
        $this->ketorolaco = Material::create(['name' => 'Ketorolaco 30 mg', 'cost' => 50, 'sale_price' => 80, 'product_category_id' => $medicamentos->id, 'active' => true]);
        foreach ([$this->gasa, $this->ketorolaco] as $m) {
            MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->branch->id, 'quantity' => 100]);
        }
    }

    /** Procedimiento con cuenta desglosada y su hoja ya CERRADA (2 gasas, 3 ketorolacos). */
    private function hojaCerrada(): Study
    {
        $modality = Modality::create(['name' => 'Cirugía', 'code' => 'CIRH52', 'active' => true]);
        $tipo = StudyType::create([
            'modality_id' => $modality->id, 'name' => 'Cirugía de prueba', 'active' => true, 'is_qx' => true,
            'billing_mode' => 'desglosada',
        ]);
        $sala = HospitalCharge::create(['name' => 'Uso de sala', 'price' => 4500, 'iva_rate' => 0.16]);
        $tipo->hospitalCharges()->attach($sala->id, ['quantity' => 1]);

        $study = Study::create([
            'patient_id' => Patient::factory()->create()->id, 'branch_id' => $this->branch->id,
            'payer_id' => Payer::create(['name' => 'Particular H52'])->id, 'study_date' => now(),
        ]);
        $study->studyTypes()->attach($tipo->id);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $tipo->id, 'price' => 0]);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['mode' => 'terminado', 'items' => [
            ['material_id' => $this->gasa->id, 'quantity' => 2],
            ['material_id' => $this->ketorolaco->id, 'quantity' => 3],
        ]])->assertSessionHasNoErrors();

        $study = $study->fresh();
        $this->assertNotNull($study->materials_closed_at, 'Precondición: la hoja quedó cerrada.');
        $this->assertSame(2, StudyCharge::where('study_id', $study->id)->vigentes()->count(), 'Precondición: dos cargos por consumo.');

        return $study;
    }

    /** Todo lo que una sincronización movería: almacén, consumo, bitácora de inventario y cuenta. */
    private function foto(Study $study): array
    {
        return [
            'gasa' => (float) MaterialStock::where('material_id', $this->gasa->id)->value('quantity'),
            'ketorolaco' => (float) MaterialStock::where('material_id', $this->ketorolaco->id)->value('quantity'),
            'consumo' => StudyMaterialConsumption::where('study_id', $study->id)->orderBy('material_id')
                ->get(['material_id', 'quantity'])->map(fn ($c) => [$c->material_id, (float) $c->quantity])->all(),
            'movimientos' => MaterialEntry::count(),
            'cargos' => StudyCharge::where('study_id', $study->id)->count(),
            'cargos_vigentes' => StudyCharge::where('study_id', $study->id)->vigentes()->pluck('id')->sort()->values()->all(),
            'cerrada' => $study->fresh()->materials_closed_at?->toIso8601String(),
            'sync' => AuditLog::where('study_id', $study->id)->where('action', 'STUDY_MATERIALS_SYNC')->count(),
        ];
    }

    public function test_hoja_cerrada_sin_mode_y_con_items_vacios_no_mueve_inventario_ni_cuenta(): void
    {
        $study = $this->hojaCerrada();
        $antes = $this->foto($study);
        $this->assertSame(98.0, $antes['gasa']);
        $this->assertSame(97.0, $antes['ketorolaco']);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['items' => []])
            ->assertSessionHasErrors('items');

        $this->assertSame($antes, $this->foto($study), 'Hoja cerrada: ni almacén, ni consumo, ni cuenta, ni bitácora.');
    }

    public function test_hoja_cerrada_sin_mode_con_otras_cantidades_tampoco_se_toca(): void
    {
        $study = $this->hojaCerrada();
        $antes = $this->foto($study);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['items' => [
            ['material_id' => $this->gasa->id, 'quantity' => 40],
        ]])->assertSessionHasErrors('items');

        $this->assertSame($antes, $this->foto($study));
    }

    public function test_hoja_cerrada_no_se_vuelve_a_cerrar_ni_cambia_con_terminado(): void
    {
        $study = $this->hojaCerrada();
        $antes = $this->foto($study);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['mode' => 'terminado', 'items' => []])
            ->assertSessionHasErrors('items');
        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['mode' => 'avance', 'items' => []])
            ->assertSessionHasErrors('items');

        $this->assertSame($antes, $this->foto($study), 'Ni se re-sella la fecha de cierre ni se mueve nada.');
        $this->assertNull($study->fresh()->materials_draft);
    }

    public function test_reabierta_con_motivo_si_se_corrige_sin_mode(): void
    {
        $study = $this->hojaCerrada();

        $this->actingAs($this->admin)->post("/studies/{$study->id}/materials/reabrir", ['reason' => 'Corrección de prueba'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['items' => []])
            ->assertSessionHasNoErrors();

        // El candado es el cierre y nada más: reabierta, la devolución entra como siempre.
        $this->assertSame(100.0, (float) MaterialStock::where('material_id', $this->gasa->id)->value('quantity'));
        $this->assertSame(0, StudyCharge::where('study_id', $study->id)->vigentes()->count());
        $this->assertNull($study->fresh()->materials_closed_at);
    }
}
