<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\Modality;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Correcciones de almacén del 04-nov-2026 (WhatsApp de la clínica + auditoría de solo lectura en PROD):
 *  · «Hice una entrada de práctica y se dobleteó» (23-oct): un doble clic ya no duplica la entrada.
 *  · Los consumos de procedimientos de prueba purgados (#6 y #12) dejaron 7 productos con existencia
 *    de menos: un asiento compensatorio los regresa, una sola vez y sin tocar la salida original.
 *  · Editar la receta de un servicio no dejaba rastro: ahora queda el antes y el después.
 */
class AlmacenCorreccionesNoviembreTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private Material $gasa;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        $this->branch = Branch::create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->branch->id]);
        $this->gasa = Material::create(['name' => 'Gasa estéril 10x10', 'cost' => 2, 'active' => true]);
    }

    private function entrada(float $cantidad = 30, string $factura = 'CHI15190')
    {
        return $this->actingAs($this->admin)->post('/inventory/stock', [
            'material_id' => $this->gasa->id, 'branch_id' => $this->branch->id, 'quantity' => $cantidad,
            'invoice_number' => $factura, 'lot_number' => 'B26E508', 'entry_date' => now()->toDateString(),
        ]);
    }

    public function test_un_doble_clic_en_entrada_de_stock_no_duplica_la_entrada(): void
    {
        $this->entrada()->assertSessionHasNoErrors();
        $this->entrada()->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'no se duplicó'));

        $this->assertSame(1, MaterialEntry::where('material_id', $this->gasa->id)->count());
        $this->assertEquals(30, (float) MaterialStock::where('material_id', $this->gasa->id)->value('quantity'));

        // Otra factura u otra cantidad sí es otra entrada.
        $this->entrada(30, 'CHI15191')->assertSessionHasNoErrors();
        $this->assertSame(2, MaterialEntry::where('material_id', $this->gasa->id)->count());
    }

    public function test_el_asiento_compensatorio_regresa_lo_que_consumieron_los_estudios_de_prueba_purgados(): void
    {
        DB::table('settings')->insert(['key' => 'clinic_live', 'value' => '1', 'created_at' => '2026-10-26 12:08:53', 'updated_at' => '2026-10-26 12:08:53']);
        MaterialStock::create(['material_id' => $this->gasa->id, 'branch_id' => $this->branch->id, 'quantity' => 18]);
        $lote = MaterialLot::create(['material_id' => $this->gasa->id, 'branch_id' => $this->branch->id, 'lot_number' => 'L1', 'quantity' => 18]);
        $salida = function (string $nota, float $q, string $cuando) {
            return DB::table('material_entries')->insertGetId(['material_id' => $this->gasa->id, 'branch_id' => $this->branch->id,
                'quantity' => -$q, 'notes' => $nota, 'entry_date' => $cuando, 'created_at' => $cuando, 'updated_at' => $cuando]);
        };
        $deLaPrueba = $salida('Consumo en procedimiento #12', 6, '2026-10-19 04:22:00');   // estudio purgado
        $despuesDeVivo = $salida('Consumo en procedimiento #77', 2, '2026-10-30 10:00:00'); // después de pasar a producción
        $adicional = $salida('Consumo en procedimiento #12 · adicional en Hospitalización', 1, '2026-10-19 05:00:00');

        $migracion = require database_path('migrations/2026_11_04_130000_reverse_purged_test_consumption.php');
        $migracion->up();
        $migracion->up(); // idempotente

        $reversos = MaterialEntry::where('notes', 'like', '%compensa material_entries #%')->get();
        $this->assertCount(1, $reversos, 'Solo la salida del quirófano de un estudio purgado antes de pasar a producción.');
        $this->assertStringContainsString("#{$deLaPrueba}", $reversos->first()->notes);
        $this->assertEquals(6, (float) $reversos->first()->quantity);
        $this->assertEquals(24, (float) MaterialStock::where('material_id', $this->gasa->id)->value('quantity'));
        $this->assertEquals(24, (float) $lote->fresh()->quantity, 'También el lote.');
        $this->assertSame(-6.0, (float) DB::table('material_entries')->where('id', $deLaPrueba)->value('quantity'), 'La salida original no se toca.');
        $this->assertNotNull(DB::table('material_entries')->find($despuesDeVivo));
        $this->assertNotNull(DB::table('material_entries')->find($adicional));
        $this->assertSame(1, AuditLog::where('action', 'INVENTORY_TEST_CONSUMPTION_REVERSED')->count());
    }

    public function test_sin_clinic_live_el_asiento_compensatorio_no_hace_nada(): void
    {
        DB::table('material_entries')->insert(['material_id' => $this->gasa->id, 'branch_id' => $this->branch->id, 'quantity' => -3,
            'notes' => 'Consumo en procedimiento #5', 'entry_date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        (require database_path('migrations/2026_11_04_130000_reverse_purged_test_consumption.php'))->up();
        $this->assertSame(1, MaterialEntry::count());
    }

    public function test_cambiar_la_receta_de_un_servicio_deja_el_antes_y_el_despues(): void
    {
        $modalidad = Modality::create(['name' => 'Cirugía', 'code' => 'QXT', 'active' => true]);
        $otro = Material::create(['name' => 'Jeringa 5 ml', 'cost' => 1, 'active' => true]);
        $st = StudyType::create(['modality_id' => $modalidad->id, 'name' => 'Rinoseptoplastia', 'active' => true, 'is_qx' => true]);
        $st->materials()->attach($this->gasa->id, ['quantity' => 4]);
        $guardar = fn (array $materiales) => $this->actingAs($this->admin)->post('/catalogs/services', [
            'id' => $st->id, 'name' => $st->name, 'modality_id' => $modalidad->id, 'is_interpretable' => false,
            'active' => true, 'materials' => $materiales,
        ])->assertSessionHasNoErrors();

        // Re-guardar igual (lo del 29-oct) no deja asiento.
        $guardar([['material_id' => $this->gasa->id, 'quantity' => 4]]);
        $this->assertSame(0, AuditLog::where('action', 'STUDY_TYPE_RECIPE_CHANGED')->count());

        $guardar([['material_id' => $this->gasa->id, 'quantity' => 6], ['material_id' => $otro->id, 'quantity' => 2]]);
        $log = AuditLog::where('action', 'STUDY_TYPE_RECIPE_CHANGED')->firstOrFail();
        $this->assertStringContainsString('1 agregado(s), 0 quitado(s), 1 cantidad(es) cambiada(s)', $log->description);
        $this->assertEquals(4, $log->old_values['cambiados_antes'][$this->gasa->id]);
        $this->assertEquals(6, $log->new_values['cambiados_despues'][$this->gasa->id]);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    public function test_la_carga_de_ceye_guarda_instrumental_suelto_y_material_extra(): void
    {
        $almacen = \App\Models\Warehouse::create(['branch_id' => $this->branch->id, 'name' => 'CEYE', 'type' => 'ceye', 'active' => true]);
        $this->actingAs($this->admin)->post('/ceye/loads', [
            'warehouse_id' => $almacen->id, 'autoclave' => 'AC-1', 'method' => 'vapor', 'load_date' => now()->format('Y-m-d\TH:i'),
            'extra_instruments' => [['name' => ' Kelly ', 'pieces' => 4], ['name' => 'Allis', 'pieces' => 2]],
            'extra_material' => 'Puntas de cauterio, ligas, Hypafix',
        ])->assertSessionHasNoErrors();

        $carga = \App\Models\SterilizationLoad::firstOrFail();
        $this->assertSame([['name' => 'Kelly', 'pieces' => 4], ['name' => 'Allis', 'pieces' => 2]], $carga->extra_instruments);
        $this->assertSame('Puntas de cauterio, ligas, Hypafix', $carga->extra_material);

        $this->actingAs($this->admin)->post('/ceye/loads', [
            'warehouse_id' => $almacen->id, 'method' => 'vapor', 'load_date' => now()->format('Y-m-d\TH:i'),
            'extra_instruments' => [['name' => 'Kelly', 'pieces' => 0]],
        ])->assertSessionHasErrors('extra_instruments.0.pieces');
    }
}

