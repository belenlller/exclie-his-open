<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OBSERVACIONES DE ADMISIÓN (27-oct-2026, «Cambios de la clínica»).
 *
 * 1. «Los médicos sólo proporcionan el nombre y la edad del paciente en ocasiones; el sistema
 *    solicita obligatoriamente nombre, fecha de nacimiento y número telefónico.» Ahora basta el
 *    nombre en la alta rápida; la fecha puede ser sólo la edad (se guarda aproximada y marcada) y
 *    el teléfono es opcional. NOM-004 pide la EDAD en la ficha de identificación, no la fecha.
 * 2. «El nombre del paciente debe aparecer precargado en los consentimientos, ya que aparecen en
 *    blanco.» El consentimiento que admisión imprime antes de generarlo en pantalla sale con el
 *    nombre, el diagnóstico y el procedimiento de la cirugía.
 */
class ObservacionesAdmisionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('expediente_qx_enabled', true);
        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad Principal', 'created_at' => now(), 'updated_at' => now()]);
        $this->admin = User::forceCreate([
            'name' => 'Admisión', 'email' => 'admision.obs@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'branch_id' => $this->branchId, 'active' => true,
        ]);
    }

    public function test_alta_rapida_con_solo_el_nombre(): void
    {
        $r = $this->actingAs($this->admin)->postJson('/patients/quick', [
            'first_name' => 'Lucía', 'paternal_last_name' => 'Nombre', 'phone_primary' => '', 'birth_date' => '',
        ])->assertCreated();

        $p = Patient::findOrFail($r->json('id'));
        $this->assertNull($p->phone_primary);
        $this->assertNull($p->birth_date);
        $this->assertStringContainsString('sin teléfono', $r->json('label'));
        $this->assertSame(['teléfono', 'edad o fecha de nacimiento'], $p->datosPendientes());
    }

    public function test_alta_rapida_con_la_edad_guarda_una_fecha_aproximada_y_marcada(): void
    {
        $r = $this->actingAs($this->admin)->postJson('/patients/quick', [
            'first_name' => 'Rosa', 'paternal_last_name' => 'Edad', 'edad' => 47,
        ])->assertCreated();

        $p = Patient::findOrFail($r->json('id'));
        $this->assertTrue($p->birth_date_estimated);
        $this->assertSame(47, $p->age);
        $this->assertContains('fecha de nacimiento (sólo se sabe la edad)', $p->datosPendientes());
    }

    public function test_el_expediente_acepta_edad_en_lugar_de_fecha_y_sin_telefono(): void
    {
        $base = ['first_name' => 'Elena', 'paternal_last_name' => 'Exp', 'gender' => 'F',
            'state' => 'CHIHUAHUA', 'municipality' => 'CHIHUAHUA'];

        // Ni fecha ni edad: la NOM-004 pide la edad, así que una de las dos es obligatoria.
        $this->actingAs($this->admin)->post('/patients', $base)->assertSessionHasErrors('birth_date');

        $this->actingAs($this->admin)->post('/patients', $base + ['edad' => 30])->assertSessionHasNoErrors();
        $p = Patient::where('first_name', 'Elena')->firstOrFail();
        $this->assertTrue($p->birth_date_estimated);
        $this->assertSame(30, $p->age);
        $this->assertNull($p->phone_primary);

        // Cuando llega la fecha real, deja de ser aproximada.
        $this->actingAs($this->admin)->post('/patients', $base + ['id' => $p->id, 'birth_date' => '1996-02-10'])->assertSessionHasNoErrors();
        $this->assertFalse($p->fresh()->birth_date_estimated);
        $this->assertSame('1996-02-10', $p->fresh()->birth_date->toDateString());
    }

    public function test_la_ficha_no_imprime_la_fecha_aproximada_como_real(): void
    {
        $study = $this->estudio(['birth_date' => now()->subYears(52)->toDateString(), 'birth_date_estimated' => true]);

        $html = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/consentimiento")->assertOk()->getContent();
        $this->assertStringContainsString('No proporcionada (edad aprox.)', $html);

        // Ficha de identificación: día/mes/año en blanco para llenarse a mano, con la edad aproximada.
        $ficha = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/ficha-identificacion")->assertOk()->getContent();
        $this->assertStringContainsString('edad aprox. 52', $ficha);
    }

    public function test_el_consentimiento_impreso_en_blanco_ya_trae_paciente_diagnostico_y_procedimiento(): void
    {
        $study = $this->estudio();
        Surgery::forceCreate([
            'study_id' => $study->id, 'branch_id' => $this->branchId, 'patient_id' => $study->patient_id,
            'scheduled_start' => now()->addDay(), 'scheduled_end' => now()->addDay()->addHours(2),
            'status' => 'programada', 'diagnosis_pre' => 'Desviación del tabique nasal',
            'procedure_planned' => 'Rinoplastia funcional',
        ]);

        $html = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/consentimiento")->assertOk()->getContent();

        $this->assertStringContainsString('<strong>Ana Pérez Ruiz</strong>', $html, 'El «Yo» sale con el nombre de la paciente.');
        $this->assertStringContainsString('Desviación del tabique nasal', $html);
        $this->assertStringContainsString('Rinoplastia funcional', $html);
    }

    public function test_si_la_paciente_es_menor_el_yo_queda_para_su_representante(): void
    {
        $study = $this->estudio(['birth_date' => now()->subYears(15)->toDateString()]);

        $html = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/consentimiento")->assertOk()->getContent();
        $this->assertStringNotContainsString('<strong>Ana Pérez Ruiz</strong>', $html);
    }

    private function estudio(array $paciente = []): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $p = Patient::forceCreate($paciente + [
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            'gender' => 'F', 'birth_date' => '1985-05-05', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $p->id, 'branch_id' => $this->branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }
}
