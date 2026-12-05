<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kárdex de enfermería (MAR): un renglón equivocado se ANULA con motivo; ya no se borra.
 *
 * Hasta el 31-oct-2026 `DELETE /kardex-meds/{id}` borraba la fila sin dejar asiento: lo que se
 * ordenó ministrar a la paciente podía desaparecer del expediente (NOM-004: la corrección no
 * borra el original). Ahora el renglón queda tachado, con quién, cuándo y por qué, y el
 * `audit_log` guarda cómo estaba. Suspender/reactivar también deja asiento.
 */
class KardexMedVoidTest extends TestCase
{
    use RefreshDatabase;

    private Study $study;

    private User $enfermera;

    private NursingKardexMed $med;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);

        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad Kárdex', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            'gender' => 'Femenino', 'birth_date' => '1980-05-10', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);
        $this->study = Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);

        $this->seed(AccessProfileSeeder::class);
        $this->enfermera = User::forceCreate([
            'name' => 'Enfermera Kárdex', 'email' => 'kardex@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ENFERMERIA, 'branch_id' => $branchId,
            'access_profile_id' => AccessProfile::where('slug', 'enfermeria')->firstOrFail()->id, 'active' => true,
        ]);

        $kardex = NursingKardex::create(['study_id' => $this->study->id, 'patient_id' => $this->study->patient_id]);
        $this->med = $kardex->meds()->create([
            'medication' => 'Ketorolaco', 'dose' => '30 mg', 'route' => 'IV', 'frequency' => 'c/8 h', 'created_by' => $this->enfermera->id,
        ]);
    }

    public function test_anular_deja_el_renglon_tachado_con_motivo_y_asiento_en_la_bitacora(): void
    {
        $this->actingAs($this->enfermera)
            ->post("/kardex-meds/{$this->med->id}/void", ['reason' => 'Capturado en el paciente equivocado'])
            ->assertSessionHasNoErrors();

        $med = $this->med->fresh();
        $this->assertNotNull($med, 'el renglón sigue en el kárdex');
        $this->assertNotNull($med->voided_at);
        $this->assertSame($this->enfermera->id, $med->voided_by);
        $this->assertSame('Capturado en el paciente equivocado', $med->void_reason);

        $asiento = AuditLog::where('action', 'KARDEX_MED_VOID')->sole();
        $this->assertSame($this->study->id, $asiento->study_id);
        $this->assertSame($this->study->patient_id, $asiento->patient_id);
        $this->assertStringContainsString('Ketorolaco · 30 mg · IV · c/8 h', $asiento->description);
        $this->assertStringContainsString('Capturado en el paciente equivocado', $asiento->description);
    }

    public function test_sin_motivo_no_se_anula(): void
    {
        $this->actingAs($this->enfermera)
            ->post("/kardex-meds/{$this->med->id}/void", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertNull($this->med->fresh()->voided_at);
        $this->assertSame(0, AuditLog::where('action', 'KARDEX_MED_VOID')->count());
    }

    public function test_ya_no_existe_el_borrado_fisico(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('procedures.kardex.destroy'));
        $this->actingAs($this->enfermera)->delete("/kardex-meds/{$this->med->id}")->assertNotFound();

        $this->assertSame(1, NursingKardexMed::count());
    }

    public function test_un_renglon_anulado_no_se_anula_dos_veces_ni_se_suspende(): void
    {
        $this->actingAs($this->enfermera)->post("/kardex-meds/{$this->med->id}/void", ['reason' => 'Duplicado']);
        $primera = $this->med->fresh()->voided_at;

        $this->actingAs($this->enfermera)
            ->post("/kardex-meds/{$this->med->id}/void", ['reason' => 'Otra vez'])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->enfermera)
            ->post("/kardex-meds/{$this->med->id}/toggle")
            ->assertSessionHasErrors('kardex');

        $med = $this->med->fresh();
        $this->assertSame('Duplicado', $med->void_reason);
        $this->assertTrue($primera->equalTo($med->voided_at));
        $this->assertFalse((bool) $med->suspended);
    }

    public function test_suspender_y_reactivar_dejan_asiento(): void
    {
        $this->actingAs($this->enfermera)->post("/kardex-meds/{$this->med->id}/toggle")->assertSessionHasNoErrors();
        $this->actingAs($this->enfermera)->post("/kardex-meds/{$this->med->id}/toggle")->assertSessionHasNoErrors();

        $this->assertSame(1, AuditLog::where('action', 'KARDEX_MED_SUSPEND')->where('study_id', $this->study->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'KARDEX_MED_RESUME')->where('study_id', $this->study->id)->count());
        $this->assertFalse((bool) $this->med->fresh()->suspended);
    }

    public function test_los_impresos_muestran_el_renglon_anulado_con_su_motivo(): void
    {
        $this->med->update(['voided_at' => now(), 'voided_by' => $this->enfermera->id, 'void_reason' => 'Dosis mal escrita']);

        $this->actingAs($this->enfermera)->get("/studies/{$this->study->id}/print/kardex")
            ->assertOk()->assertSee('Ketorolaco')->assertSee('Anulado: Dosis mal escrita');
        $this->actingAs($this->enfermera)->get("/studies/{$this->study->id}/print/registro-enfermeria")
            ->assertOk()->assertSee('Ketorolaco')->assertSee('Anulado: Dosis mal escrita');
    }
}
