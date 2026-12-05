<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ControlledSubstanceEntry;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\StudySupplyAddition;
use App\Models\User;
use App\Services\MaterialConsumptionService;
use App\Services\StudySupplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * H-048 (auditoría, 04-nov-2026): LA PURGA DE PRUEBA NO PUEDE DEJAR EL ALMACÉN DE MENOS.
 *
 * La salida por consumo vive en `material_entries` ligada al estudio solo por la nota
 * («Consumo en procedimiento #N»), sin llave foránea. La purga borraba a la paciente, sus
 * estudios salían en cascada y la salida se quedaba: en PROD, las purgas del 04-sep y del 21-oct
 * dejaron 7 productos con existencia de menos y almacén preguntó por los negativos.
 *
 * Se prueba que la purga devuelva TODO lo que sacaron los procedimientos que borra —consumo del
 * quirófano y adicionales vigentes—, a la existencia, al lote y al libro de controlados, con
 * asiento positivo y nota que lo explique, sin tocar la salida original ni el consumo de una
 * paciente real; y que el ensayo lo enumere sin mover nada.
 */
class PurgeTestDataReturnsStockTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private User $enfermera;

    private Material $gasa;

    private Material $midazolam;

    protected function setUp(): void
    {
        parent::setUp();

        // Setting memoiza la tabla por proceso: con RefreshDatabase la BD se revierte, el cache no.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('clinic_live', false);

        $this->unidad = Branch::create(['name' => 'Unidad Principal']);
        $this->enfermera = User::forceCreate([
            'name' => 'Enfermería', 'email' => 'enf-h048@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $this->unidad->id, 'active' => true,
        ]);

        $medicamento = ProductCategory::create([
            'name' => 'Medicamento', 'slug' => 'medicamento-h048', 'is_medication' => true, 'sort' => 10, 'active' => true,
        ]);

        $this->gasa = Material::create(['name' => 'Gasa estéril 10x10', 'cost' => 2, 'active' => true]);
        MaterialStock::create(['material_id' => $this->gasa->id, 'branch_id' => $this->unidad->id, 'quantity' => 50]);
        MaterialLot::create(['material_id' => $this->gasa->id, 'branch_id' => $this->unidad->id,
            'lot_number' => 'G-1', 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 50]);

        // Psicotrópico de fracción III: su devolución también tiene que asentarse en el libro.
        $this->midazolam = Material::create([
            'name' => 'Midazolam 5 mg', 'product_category_id' => $medicamento->id, 'measure_unit' => 'Ampolleta',
            'cofepris_fraction' => 3, 'cost' => 100, 'min_quantity' => 0, 'active' => true,
        ]);
        MaterialStock::create(['material_id' => $this->midazolam->id, 'branch_id' => $this->unidad->id, 'quantity' => 20]);
    }

    private function estudioDe(string $nombre): Study
    {
        $payer = Payer::firstOrCreate(['name' => 'Particular'], ['active' => true]);
        $paciente = Patient::forceCreate([
            'first_name' => $nombre, 'paternal_last_name' => 'Almacén', 'maternal_last_name' => 'H048',
            'gender' => 'Femenino', 'birth_date' => '1990-05-05', 'municipality' => 'Chihuahua',
            'address' => 'Calle 1', 'phone_primary' => '6141112233',
        ]);

        return Study::forceCreate([
            'patient_id' => $paciente->id, 'branch_id' => $this->unidad->id, 'payer_id' => $payer->id,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    private function existencia(Material $m): float
    {
        return (float) MaterialStock::where('material_id', $m->id)->where('branch_id', $this->unidad->id)->value('quantity');
    }

    /**
     * Una paciente de prueba con consumo de quirófano (gasa 12, midazolam 3), un adicional
     * vigente (gasa 4) y uno anulado (gasa 2, ya devuelto); y una paciente real con gasa 5.
     *
     * @return array{0: Study, 1: Study}
     */
    private function escenario(): array
    {
        $prueba = $this->estudioDe('PRUEBA-Lucía');
        $real = $this->estudioDe('Rosa');

        $consumo = app(MaterialConsumptionService::class);
        $consumo->sync($prueba, [
            ['material_id' => $this->gasa->id, 'quantity' => 12],
            ['material_id' => $this->midazolam->id, 'quantity' => 3],
        ], $this->enfermera->id);
        $consumo->sync($real, [['material_id' => $this->gasa->id, 'quantity' => 5]], $this->enfermera->id);

        $adicionales = app(StudySupplyService::class);
        $adicionales->registrar($prueba, $this->gasa, 4, 'recuperacion', 'Dr. Prueba', null, $this->enfermera->id);
        $anulado = $adicionales->registrar($prueba, $this->gasa, 2, 'piso', null, null, $this->enfermera->id);
        $adicionales->anular($anulado, 'Capturado de más', $this->enfermera->id);

        // Un cargo a mano en la cuenta de la paciente real: la purga no lo puede tocar.
        DB::table('study_charges')->insert([
            'study_id' => $real->id, 'kind' => 'otro', 'description' => 'Cama extra', 'quantity' => 1,
            'unit_price' => 500, 'iva_rate' => 0.16, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Punto de partida: 50 − 12 − 5 − 4 (el anulado ya regresó) y 20 − 3.
        $this->assertSame(29.0, $this->existencia($this->gasa));
        $this->assertSame(17.0, $this->existencia($this->midazolam));
        // Cada adicional deja su renglón en la cuenta (el anulado, anulado): son los que tumbaban
        // la purga, porque `study_charges.study_id` es restrict.
        $this->assertGreaterThan(0, DB::table('study_charges')->where('study_id', $prueba->id)->count());

        return [$prueba, $real];
    }

    public function test_la_purga_regresa_al_almacen_lo_que_consumieron_sus_procedimientos(): void
    {
        [$prueba, $real] = $this->escenario();
        $salidasAntes = MaterialEntry::where('quantity', '<', 0)->pluck('id')->sort()->values();
        $cargosDePrueba = DB::table('study_charges')->where('study_id', $prueba->id)->pluck('id')->sort()->values();

        $this->artisan('his:purgar-datos-de-prueba', ['--ejecutar' => true])->assertExitCode(0);

        $this->assertNull(Study::find($prueba->id), 'El estudio de prueba se fue');
        $this->assertNotNull(Study::find($real->id), 'El de la paciente real se queda');

        // Existencia: solo queda descontado lo de la paciente real.
        $this->assertSame(45.0, $this->existencia($this->gasa));
        $this->assertSame(20.0, $this->existencia($this->midazolam));
        $this->assertSame(45.0, (float) MaterialLot::where('material_id', $this->gasa->id)->value('quantity'),
            'El lote recupera lo devuelto (FEFO inverso)');

        // Aditivo: las salidas originales siguen ahí, ninguna se borró ni se editó.
        $this->assertEquals($salidasAntes, MaterialEntry::where('quantity', '<', 0)->pluck('id')->sort()->values());

        // La devolución es un asiento positivo con nota que dice que es purga, no consumo.
        $quirofano = MaterialEntry::where('notes', "Consumo en procedimiento #{$prueba->id} · devuelto por purga de prueba")->get();
        $this->assertEqualsCanonicalizing([12.0, 3.0], $quirofano->map(fn ($e) => (float) $e->quantity)->all());
        $adicional = MaterialEntry::where('notes', "Consumo en procedimiento #{$prueba->id} · adicional devuelto por purga de prueba")->get();
        $this->assertSame([4.0], $adicional->map(fn ($e) => (float) $e->quantity)->all(),
            'El adicional vigente regresa; el anulado no se devuelve dos veces');

        // Libro de controlados: la devolución del midazolam es ENTRADA y su saldo es el del almacén.
        $ultimo = ControlledSubstanceEntry::where('material_id', $this->midazolam->id)->orderByDesc('id')->first();
        $this->assertSame(ControlledSubstanceEntry::MOV_ENTRADA, $ultimo->movement);
        $this->assertSame(3.0, (float) $ultimo->quantity);
        $this->assertSame(20.0, (float) $ultimo->balance_after);

        // El consumo y la cuenta de la paciente real no se tocan; la cuenta de prueba se va.
        $this->assertSame(5.0, (float) StudyMaterialConsumption::where('study_id', $real->id)->value('quantity'));
        $this->assertSame(1, DB::table('study_charges')->where('study_id', $real->id)->count());
        $this->assertSame(0, DB::table('study_charges')->where('study_id', $prueba->id)->count());
        $this->assertSame(0, StudySupplyAddition::where('study_id', $prueba->id)->count());

        // Y el asiento de la purga dice qué regresó.
        $asiento = AuditLog::where('action', 'TEST_DATA_PURGED')->latest('id')->first();
        $devueltos = collect($asiento->new_values['insumos_devueltos']);
        $this->assertCount(3, $devueltos);
        $this->assertEqualsCanonicalizing(
            ["quirófano:{$this->gasa->id}:12", "quirófano:{$this->midazolam->id}:3", "adicional:{$this->gasa->id}:4"],
            $devueltos->map(fn ($d) => $d['origen'].':'.$d['material_id'].':'.(float) $d['cantidad'])->all(),
        );
        $this->assertEquals($cargosDePrueba->all(), collect($asiento->new_values['cargos_de_cuenta'])->sort()->values()->all());
    }

    public function test_el_ensayo_enumera_lo_que_regresaria_y_no_mueve_nada(): void
    {
        [$prueba] = $this->escenario();
        $movimientos = MaterialEntry::count();

        $this->artisan('his:purgar-datos-de-prueba')
            ->expectsOutputToContain('Insumos que regresan al almacén')
            ->assertExitCode(0);

        $this->assertNotNull(Study::find($prueba->id));
        $this->assertSame(29.0, $this->existencia($this->gasa));
        $this->assertSame(17.0, $this->existencia($this->midazolam));
        $this->assertSame($movimientos, MaterialEntry::count(), 'El ensayo no escribe movimientos');
    }
}
