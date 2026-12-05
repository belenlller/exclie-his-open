<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\ConsentForm;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\NursingVitalSign;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyDiagnosis;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisión de seguridad (parte 1): las escrituras clínicas del procedimiento.
 *
 * Dos candados distintos, y la prueba cuida los dos:
 *  - QUÉ puede hacer el puesto: ver la pestaña no es escribir en ella (`can:editar` y, en
 *    enfermería y kárdex, la capacidad de su pestaña en el perfil).
 *  - EN QUÉ procedimiento: `StudyPolicy::view` — la misma regla de la bandeja. Antes,
 *    `ProcedureClinicalController` escribía en cualquier número de la URL.
 *
 * Y la mitad que más importa en producción: quien hoy trabaja con esas pantallas (enfermería
 * con su perfil, el médico asignado, la enfermera quirúrgica con sus consentimientos, como
 * lo enseña su manual) sigue pudiendo.
 */
class ClinicalWriteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);
        $this->study = $this->study();
    }

    private function study(?int $radiologistId = null): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad B7 '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular '.self::$seq, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            'gender' => 'Femenino', 'birth_date' => '1980-05-10', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1, 'radiologist_id' => $radiologistId,
        ]);
    }

    private function user(UserRole $role, ?int $branchId = null, ?string $perfil = null): User
    {
        $profileId = null;
        if ($perfil !== null) {
            if (! AccessProfile::where('slug', $perfil)->exists()) {
                $this->seed(AccessProfileSeeder::class);
            }
            $profileId = AccessProfile::where('slug', $perfil)->firstOrFail()->id;
        }

        return User::forceCreate([
            'name' => 'Usuario B7 '.(++self::$seq),
            'email' => 'b7-'.self::$seq.'@test.local',
            'password' => bcrypt('x'),
            'role' => $role,
            'branch_id' => $branchId ?? $this->study->branch_id,
            'access_profile_id' => $profileId,
            'active' => true,
        ]);
    }

    private function consentPayload(): array
    {
        return ['type' => 'procedimiento', 'content' => 'Texto de la clínica.'];
    }

    // ── EN QUÉ procedimiento ─────────────────────────────────────────────────────────

    public function test_medico_no_asignado_no_escribe_en_el_procedimiento_de_otro(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $asignado->id]);
        $otro = $this->user(UserRole::MEDICO);
        $id = $this->study->id;

        $this->actingAs($otro)->post("/studies/{$id}/consents", $this->consentPayload())->assertForbidden();
        $this->actingAs($otro)->post("/studies/{$id}/diagnoses", ['cie_title' => 'Hipertrofia mamaria', 'kind' => 'principal'])->assertForbidden();
        $this->actingAs($otro)->post("/studies/{$id}/kardex/med", ['medication' => 'Paracetamol'])->assertForbidden();
        $this->actingAs($otro)->put("/studies/{$id}/anesthesia", [])->assertForbidden();
        $this->actingAs($otro)->post("/studies/{$id}/lab-orders", ['tests' => ['bh']])->assertForbidden();

        $this->assertSame(0, ConsentForm::count());
        $this->assertSame(0, StudyDiagnosis::count());
        $this->assertSame(0, NursingKardexMed::count());
    }

    public function test_los_renglones_hijos_tampoco_se_tocan_desde_fuera(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $asignado->id]);
        $otro = $this->user(UserRole::MEDICO);

        $consent = ConsentForm::create([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id,
            'created_by' => $asignado->id, 'type' => 'procedimiento', 'content' => 'Texto.',
        ]);
        $diagnosis = $this->study->diagnoses()->create(['cie_title' => 'Ptosis mamaria', 'kind' => 'principal', 'created_by' => $asignado->id]);
        $kardex = NursingKardex::create(['study_id' => $this->study->id, 'patient_id' => $this->study->patient_id]);
        $med = $kardex->meds()->create(['medication' => 'Ketorolaco']);

        $this->actingAs($otro)->post("/consents/{$consent->id}/sign", ['witness' => 'Testigo'])->assertForbidden();
        $this->actingAs($otro)->post("/kardex-meds/{$med->id}/toggle")->assertForbidden();
        $this->actingAs($otro)->post("/kardex-meds/{$med->id}/void", ['reason' => 'Captura errónea'])->assertForbidden();

        $this->assertNull($consent->fresh()->signed_at);
        $this->assertFalse((bool) $med->fresh()->suspended);
        $this->assertNull($med->fresh()->voided_at);
        $this->assertNotNull($diagnosis->fresh());
    }

    public function test_usuario_de_otra_unidad_no_escribe_consentimientos(): void
    {
        $otraUnidad = DB::table('branches')->insertGetId(['name' => 'Otra unidad', 'created_at' => now(), 'updated_at' => now()]);
        $enfermera = $this->user(UserRole::ENFERMERIA, $otraUnidad);

        $this->actingAs($enfermera)->post("/studies/{$this->study->id}/consents", $this->consentPayload())->assertForbidden();
        $this->assertSame(0, ConsentForm::count());
    }

    // ── QUÉ puede hacer el puesto ────────────────────────────────────────────────────

    public function test_dependencia_ve_procedimientos_pero_no_escribe_documentacion_clinica(): void
    {
        $convenio = $this->user(UserRole::DEPENDENCIA);
        $id = $this->study->id;

        $this->actingAs($convenio)->post("/studies/{$id}/consents", $this->consentPayload())->assertForbidden();
        $this->actingAs($convenio)->post("/studies/{$id}/nursing-vitals", ['taken_at' => now(), 'fc' => 80])->assertForbidden();
        $this->actingAs($convenio)->post("/studies/{$id}/diagnoses", ['cie_title' => 'X', 'kind' => 'principal'])->assertForbidden();

        $this->assertSame(0, ConsentForm::count());
        $this->assertSame(0, NursingVitalSign::count());
        $this->assertSame(0, StudyDiagnosis::count());
    }

    public function test_un_perfil_sin_la_pestana_de_enfermeria_no_captura_enfermeria_ni_kardex(): void
    {
        // Admisión ve Procedimientos y tiene `accion.editar`, pero ni la pestaña de enfermería
        // ni el kárdex son suyos (AccessProfileSeeder::MATRIX['admision']).
        $admision = $this->user(UserRole::RECEPCION, perfil: 'admision');
        $id = $this->study->id;

        $this->actingAs($admision)->post("/studies/{$id}/nursing-vitals", ['taken_at' => now(), 'fc' => 80])->assertForbidden();
        $this->actingAs($admision)->post("/studies/{$id}/kardex/med", ['medication' => 'Paracetamol'])->assertForbidden();

        // Dentro de una pantalla (Inertia) no es un 403 en blanco: vuelve con el aviso.
        $this->actingAs($admision)
            ->withHeaders(['X-Inertia' => 'true'])
            ->from("/procedimientos")
            ->post("/studies/{$id}/nursing", ['type' => 'nota', 'content' => 'Nota'])
            ->assertRedirect('/procedimientos')
            ->assertSessionHasErrors('permiso');

        $this->assertSame(0, NursingVitalSign::count());
        $this->assertSame(0, NursingKardexMed::count());
    }

    // ── Y quien trabaja ahí, sigue trabajando ────────────────────────────────────────

    public function test_enfermeria_con_su_perfil_sigue_capturando_su_hoja_y_el_kardex(): void
    {
        $enfermera = $this->user(UserRole::ENFERMERIA, perfil: 'enfermeria');
        $id = $this->study->id;

        $this->actingAs($enfermera)->post("/studies/{$id}/nursing-vitals", ['taken_at' => now(), 'fc' => 80])->assertSessionHasNoErrors();
        $this->actingAs($enfermera)->post("/studies/{$id}/kardex/med", ['medication' => 'Paracetamol'])->assertSessionHasNoErrors();
        $med = NursingKardexMed::firstOrFail();
        $this->actingAs($enfermera)->post("/kardex-meds/{$med->id}/toggle")->assertSessionHasNoErrors();

        $this->assertSame(1, NursingVitalSign::count());
        $this->assertTrue((bool) $med->fresh()->suspended);
    }

    public function test_la_enfermera_quirurgica_sigue_generando_y_firmando_consentimientos_como_ensena_su_manual(): void
    {
        $eq = $this->user(UserRole::ENFERMERIA, perfil: 'enfermera-quirurgica');
        $id = $this->study->id;

        $this->actingAs($eq)->post("/studies/{$id}/consents", $this->consentPayload())->assertSessionHasNoErrors();
        $consent = ConsentForm::firstOrFail();
        $this->actingAs($eq)->post("/consents/{$consent->id}/sign", ['witness' => 'Testigo 1', 'witness2' => 'Testigo 2'])->assertSessionHasNoErrors();

        $this->assertNotNull($consent->fresh()->signed_at);
    }

    public function test_el_medico_asignado_sigue_escribiendo_en_su_procedimiento(): void
    {
        $medico = $this->user(UserRole::MEDICO, perfil: 'medico');
        $this->study->update(['radiologist_id' => $medico->id]);
        $id = $this->study->id;

        $this->actingAs($medico)->post("/studies/{$id}/consents", $this->consentPayload())->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("/studies/{$id}/diagnoses", ['cie_title' => 'Hipertrofia mamaria', 'kind' => 'principal'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("/studies/{$id}/kardex/med", ['medication' => 'Cefalexina'])->assertSessionHasNoErrors();

        $this->assertSame(1, ConsentForm::count());
        $this->assertSame(1, StudyDiagnosis::count());
        $this->assertSame(1, NursingKardexMed::count());
    }
}
