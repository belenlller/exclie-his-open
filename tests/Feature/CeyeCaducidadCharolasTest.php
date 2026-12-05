<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\SurgicalTray;
use App\Models\SurgicalTrayMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * CEYE, simulacro 2 (18-nov-2026): bitácora de movimientos por charola, método de esterilización
 * con vigencia (vapor 30 días, plasma 365), caducidad, comando programado e impresos.
 * Datos ficticios.
 */
class CeyeCaducidadCharolasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private Warehouse $ceye;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        $this->branch = Branch::create(['name' => 'Sucursal de prueba']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
        $this->ceye = Warehouse::create(['branch_id' => $this->branch->id, 'name' => 'CEYE', 'type' => 'ceye']);
    }

    private function estudio(): Study
    {
        $p = Patient::factory()->create(['first_name' => 'Ficticia', 'paternal_last_name' => 'Pacientez']);

        return Study::forceCreate(['patient_id' => $p->id, 'branch_id' => $this->branch->id,
            'payer_id' => Payer::firstOrCreate(['name' => 'Particular'], ['active' => true])->id,
            'study_date' => now(), 'status' => \App\Enums\StudyStatus::EN_PROCESO]);
    }

    private function charola(string $code, array $extra = []): SurgicalTray
    {
        return SurgicalTray::create([...['code' => $code, 'name' => "Charola {$code}", 'status' => 'disponible', 'active' => true], ...$extra]);
    }

    /** @return list<string> */
    private function eventos(SurgicalTray $tray): array
    {
        return SurgicalTrayMovement::where('surgical_tray_id', $tray->id)->orderBy('id')->pluck('event')->all();
    }

    public function test_cada_transicion_de_la_charola_deja_su_movimiento(): void
    {
        $gasa = Material::create(['name' => 'Gasa', 'provider' => 'X', 'measure_unit' => 'Pieza', 'presentation' => 'Pza',
            'cost' => 1, 'min_quantity' => 0, 'active' => true, 'is_high_risk' => false]);
        MaterialStock::create(['material_id' => $gasa->id, 'branch_id' => $this->branch->id, 'quantity' => 50]);

        // Alta: nace «por esterilizar».
        $this->actingAs($this->admin)->post('/inventory/charolas', [
            'code' => 'ch-prueba-01', 'name' => 'Charola de prueba', 'items' => [
                ['kind' => 'instrumental', 'material_id' => $gasa->id, 'quantity' => 3],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $tray = SurgicalTray::where('code', 'CH-PRUEBA-01')->firstOrFail();

        // Carga por PLASMA (el método es obligatorio).
        $this->post('/ceye/loads', [
            'warehouse_id' => $this->ceye->id, 'method' => 'plasma', 'autoclave' => 'AC-9',
            'load_date' => '2026-11-18T09:00',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $load = SterilizationLoad::firstOrFail();
        $this->assertSame('plasma', $load->method);

        $this->post("/ceye/loads/{$load->id}/link-tray", ['code' => 'CH-PRUEBA-01'])->assertRedirect()->assertSessionHasNoErrors();
        // Repetir el código no duplica el movimiento.
        $this->post("/ceye/loads/{$load->id}/link-tray", ['code' => 'CH-PRUEBA-01'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/ceye/loads/{$load->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])->assertRedirect();

        $tray->refresh();
        $this->assertSame('disponible', $tray->status);
        $this->assertSame('plasma', $tray->sterilization_method);
        $this->assertSame('2026-11-18 09:00', $tray->sterilized_at->format('Y-m-d H:i'));
        $this->assertSame('2027-11-18 09:00', $tray->sterile_until->format('Y-m-d H:i'), 'Plasma: 365 días.');

        // Cirugía: asignada (hora de uso), quitada por error, asignada otra vez y terminada.
        $study = $this->estudio();
        $this->post("/studies/{$study->id}/charolas", ['tray_id' => $tray->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->delete("/studies/{$study->id}/charolas/{$tray->id}")->assertRedirect();
        $this->assertSame('disponible', $tray->fresh()->status);
        $this->post("/studies/{$study->id}/charolas", ['tray_id' => $tray->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->put("/studies/{$study->id}/materials", ['mode' => 'terminado', 'items' => [
            ['material_id' => $gasa->id, 'quantity' => 1],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $tray->refresh();
        $this->assertSame('por_esterilizar', $tray->status);
        $this->assertNull($tray->sterile_until, 'Usada: su vigencia anterior ya no vale.');

        // Cambios manuales: fuera de servicio y de regreso.
        $this->post("/inventory/charolas/{$tray->id}/estado", ['status' => 'fuera_de_servicio'])->assertRedirect();
        $this->post("/inventory/charolas/{$tray->id}/estado", ['status' => 'por_esterilizar'])->assertRedirect();

        // Carga NO conforme.
        $load2 = SterilizationLoad::create(['warehouse_id' => $this->ceye->id, 'load_date' => now(), 'status' => 'pendiente']);
        $this->post("/ceye/loads/{$load2->id}/link-tray", ['code' => 'CH-PRUEBA-01'])->assertRedirect();
        $this->post("/ceye/loads/{$load2->id}/status", ['chemical_indicator' => true, 'biological_indicator' => false])->assertRedirect();

        // Baja (tiene historial: se retira, no se borra).
        $this->delete("/inventory/charolas/{$tray->id}")->assertRedirect();

        $this->assertSame([
            'alta', 'enviada_esterilizar', 'esterilizada', 'asignada', 'liberada', 'asignada', 'uso_terminado',
            'fuera_de_servicio', 'cambio_manual', 'enviada_esterilizar', 'carga_no_conforme', 'baja',
        ], $this->eventos($tray));

        $asignada = SurgicalTrayMovement::where('surgical_tray_id', $tray->id)->where('event', 'asignada')->firstOrFail();
        $this->assertSame($study->id, $asignada->study_id);
        $this->assertSame($load->id, $asignada->sterilization_load_id);
        $this->assertSame('disponible', $asignada->from_status);
        $this->assertSame('en_uso', $asignada->to_status);
        $this->assertSame($this->admin->id, $asignada->user_id);
        $this->assertNotNull($asignada->occurred_at);

        $esterilizada = SurgicalTrayMovement::where('surgical_tray_id', $tray->id)->where('event', 'esterilizada')->firstOrFail();
        $this->assertSame('plasma', $esterilizada->method);
        $this->assertSame('2027-11-18', $esterilizada->sterile_until->toDateString());
    }

    public function test_vigencia_vapor_30_dias_y_plasma_365(): void
    {
        $this->assertSame(30, SterilizationLoad::shelfLifeDays('vapor'));
        $this->assertSame(365, SterilizationLoad::shelfLifeDays('plasma'));
        $this->assertSame(30, SterilizationLoad::shelfLifeDays(null), 'Cargas sin método = vapor.');

        $vapor = SterilizationLoad::create(['warehouse_id' => $this->ceye->id, 'load_date' => '2026-11-18 10:00:00', 'status' => 'pendiente']);
        $this->assertSame('vapor', $vapor->fresh()->method, 'Las cargas anteriores quedan como vapor.');
        $this->assertSame('2026-12-18 10:00', $vapor->fresh()->sterileUntil()->format('Y-m-d H:i'));

        $plasma = SterilizationLoad::create(['warehouse_id' => $this->ceye->id, 'method' => 'plasma', 'load_date' => '2026-11-18 10:00:00', 'status' => 'pendiente']);
        $this->assertSame('2027-11-18 10:00', $plasma->sterileUntil()->format('Y-m-d H:i'));
    }

    public function test_la_carga_nueva_exige_metodo(): void
    {
        $this->actingAs($this->admin)->from('/inventory')->post('/ceye/loads', [
            'warehouse_id' => $this->ceye->id, 'load_date' => '2026-11-18T09:00',
        ])->assertRedirect('/inventory')->assertSessionHasErrors(['method' => 'Elige el método de esterilización (vapor o plasma).']);

        $this->from('/inventory')->post('/ceye/loads', [
            'warehouse_id' => $this->ceye->id, 'method' => 'rayos', 'load_date' => '2026-11-18T09:00',
        ])->assertRedirect('/inventory')->assertSessionHasErrors('method');
        $this->assertSame(0, SterilizationLoad::count());
    }

    public function test_la_cirugia_rechaza_la_caducada_y_acepta_la_que_no_tiene_fecha(): void
    {
        $caducada = $this->charola('CH-CAD', ['sterile_until' => now()->subMinute(), 'sterilization_method' => 'vapor']);
        $sinFecha = $this->charola('CH-SINFECHA');
        $study = $this->estudio();

        $this->actingAs($this->admin)->from('/interpretations')->post("/studies/{$study->id}/charolas", ['tray_id' => $caducada->id])
            ->assertRedirect('/interpretations')
            ->assertSessionHasErrors('items');
        $mensaje = session('errors')->first('items');
        $this->assertStringContainsString('La charola CH-CAD caducó el', $mensaje);
        $this->assertStringContainsString('(vapor, 30 días de vigencia): no está disponible, hay que esterilizarla de nuevo.', $mensaje);
        $this->assertSame('disponible', $caducada->fresh()->status);
        $this->assertSame(0, $study->trays()->count());
        $this->assertSame([], $this->eventos($caducada));

        $this->assertTrue($sinFecha->lacksSterilizationDate());
        $this->assertFalse($sinFecha->isExpired());
        $this->post("/studies/{$study->id}/charolas", ['tray_id' => $sinFecha->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('en_uso', $sinFecha->fresh()->status);
        $this->assertSame(['asignada'], $this->eventos($sinFecha));
    }

    public function test_el_comando_caduca_solo_las_vencidas_y_es_idempotente(): void
    {
        $vencida = $this->charola('CH-VENCIDA', ['sterile_until' => now()->subHour(), 'sterilization_method' => 'vapor']);
        $vigente = $this->charola('CH-VIGENTE', ['sterile_until' => now()->addDays(3), 'sterilization_method' => 'vapor']);
        $sinFecha = $this->charola('CH-SIN-FECHA');
        $enUso = $this->charola('CH-EN-USO', ['status' => 'en_uso', 'sterile_until' => now()->subDay()]);

        $this->artisan('his:caducar-charolas', ['--simulacro' => true])->assertExitCode(0);
        $this->assertSame('disponible', $vencida->fresh()->status, 'El simulacro no cambia nada.');

        $this->artisan('his:caducar-charolas')->assertExitCode(0);
        $this->artisan('his:caducar-charolas')->expectsOutput('Nada que caducar.')->assertExitCode(0);

        $this->assertSame('por_esterilizar', $vencida->fresh()->status);
        $this->assertSame(['caducada'], $this->eventos($vencida));
        $mov = SurgicalTrayMovement::where('surgical_tray_id', $vencida->id)->firstOrFail();
        $this->assertNull($mov->user_id);
        $this->assertNotNull($mov->sterile_until, 'El movimiento recuerda hasta cuándo valía.');
        $this->assertSame(1, AuditLog::where('action', 'TRAY_EXPIRED')->count());

        $this->assertSame('disponible', $vigente->fresh()->status);
        $this->assertSame('disponible', $sinFecha->fresh()->status, 'Sin fecha no se caduca.');
        $this->assertSame('en_uso', $enUso->fresh()->status, 'Una charola en cirugía no se toca.');
        $this->assertSame([], $this->eventos($sinFecha));
    }

    public function test_la_bitacora_sobrevive_a_la_eliminacion_y_es_append_only(): void
    {
        $this->actingAs($this->admin)->post('/inventory/charolas', ['code' => 'ch-temporal', 'name' => 'Temporal', 'items' => []])
            ->assertRedirect()->assertSessionHasNoErrors();
        $tray = SurgicalTray::where('code', 'CH-TEMPORAL')->firstOrFail();
        $this->delete("/inventory/charolas/{$tray->id}")->assertRedirect();

        $this->assertDatabaseMissing('surgical_trays', ['id' => $tray->id]);
        $movs = SurgicalTrayMovement::where('tray_code', 'CH-TEMPORAL')->orderBy('id')->get();
        $this->assertSame(['alta', 'eliminada'], $movs->pluck('event')->all());
        $this->assertNull($movs->last()->surgical_tray_id, 'La FK se anula; el código queda.');

        $this->expectException(LogicException::class);
        $movs->first()->update(['notes' => 'editado']);
    }

    public function test_impresos_con_permiso_200_y_sin_el_403(): void
    {
        $tray = $this->charola('CH-IMP');
        $load = SterilizationLoad::create(['warehouse_id' => $this->ceye->id, 'method' => 'vapor', 'autoclave' => 'AC-1',
            'load_date' => '2026-11-18 08:30:00', 'status' => 'pendiente', 'created_by' => $this->admin->id,
            'extra_instruments' => [['name' => 'Kelly', 'pieces' => 4]]]);
        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-tray", ['code' => 'CH-IMP'])->assertRedirect();
        $study = $this->estudio();
        $this->post("/ceye/loads/{$load->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true]);
        $this->post("/studies/{$study->id}/charolas", ['tray_id' => $tray->id])->assertRedirect()->assertSessionHasNoErrors();

        $this->get("/ceye/loads/{$load->id}/orden")->assertOk()
            ->assertSee('Orden de esterilización')->assertSee('CH-IMP')->assertSee('Kelly')
            ->assertSee('Vapor (autoclave)')->assertSee('18/12/2026 08:30')->assertSee('Entrega')->assertSee('Recibe (CEYE)');

        $this->get("/inventory/charolas/{$tray->id}/bitacora")->assertOk()
            ->assertSee('Bitácora de la charola CH-IMP')->assertSee('Asignada a cirugía (uso)')
            ->assertSee('#'.$study->id)->assertDontSee('Pacientez');

        $this->get('/inventory/charolas-bitacora?from=2020-01-01&to='.now()->addDay()->toDateString())->assertOk()
            ->assertSee('Bitácora de movimientos de charolas')->assertSee('CH-IMP')->assertDontSee('Pacientez');

        $this->assertSame(1, AuditLog::where('action', 'CEYE_ORDER_PRINT')->count());

        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'branch_id' => $this->branch->id]);
        $this->actingAs($medico)->get("/ceye/loads/{$load->id}/orden")->assertForbidden();
        $this->actingAs($medico)->get("/inventory/charolas/{$tray->id}/bitacora")->assertForbidden();
        $this->actingAs($medico)->get('/inventory/charolas-bitacora')->assertForbidden();
    }

    public function test_el_inventario_manda_la_vigencia_de_cada_charola(): void
    {
        $this->charola('CH-A', ['sterile_until' => now()->addDays(5), 'sterilization_method' => 'vapor']);
        $this->charola('CH-B', ['sterile_until' => now()->subDay(), 'sterilization_method' => 'plasma']);
        $this->charola('CH-C');

        $this->actingAs($this->admin)->get('/inventory')->assertOk()->assertInertia(fn ($page) => $page
            ->where('trays', fn ($trays) => collect($trays)->keyBy('code')->pipe(fn ($t) => $t['CH-A']['caducada'] === false && $t['CH-A']['sterile_until'] !== null
                && $t['CH-B']['caducada'] === true
                && $t['CH-C']['sin_fecha'] === true && $t['CH-C']['caducada'] === false))
            ->where('sterilizationMethods', fn ($m) => collect($m)->pluck('days', 'value')->all() === ['vapor' => 30, 'plasma' => 365]));
    }

    public function test_el_selector_del_procedimiento_recibe_estado_y_vigencia(): void
    {
        // sterilityInfo() en el navegador solo cuenta la vigencia si la charola llega con
        // status «disponible»; sin él, la caducada aparecía elegible en el selector.
        $this->charola('CH-V', ['sterile_until' => now()->addDays(5), 'sterilization_method' => 'vapor']);
        $this->charola('CH-X', ['sterile_until' => now()->subDay(), 'sterilization_method' => 'vapor']);

        $this->actingAs($this->admin)->get('/interpretations')->assertOk()->assertInertia(fn ($page) => $page
            ->where('availableTrays', fn ($trays) => collect($trays)->keyBy('code')->pipe(fn ($t) => $t['CH-V']['status'] === 'disponible' && $t['CH-V']['sterile_until'] !== null && $t['CH-V']['caducada'] === false
                && $t['CH-X']['status'] === 'disponible' && $t['CH-X']['caducada'] === true)));
    }
}
