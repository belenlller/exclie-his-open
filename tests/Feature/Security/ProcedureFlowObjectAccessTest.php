<?php

namespace Tests\Feature\Security;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AiWallet;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyInsuranceReport;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov-2026: acciones del flujo de Procedimientos que tomaban el
 * procedimiento de la URL o del cuerpo sin pasar por `StudyPolicy::view`.
 *
 * - `POST /interpretations/resident-chat`: el Residente IA lee TODO el histórico del paciente y
 *   lo manda al proveedor; bastaba cambiar `study_id` para resumir a cualquier paciente.
 * - `POST /interpretations` y `POST /interpretations/{id}/approve`: escribir y FIRMAR en un
 *   procedimiento ajeno.
 * - Informes de aseguradora (dictado y generación), horas del trans-operatorio desde la hoja de
 *   enfermería, abrir/cancelar el procedimiento y el GUARDAR de recepción.
 *
 * Datos ficticios. Ninguna prueba sale a internet (`Http::preventStrayRequests`).
 */
class ProcedureFlowObjectAccessTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private Study $study;

    private User $asignado;

    private User $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $branchId = $this->branch();
        $this->asignado = $this->user(UserRole::MEDICO, $branchId);
        $this->ajeno = $this->user(UserRole::MEDICO, $branchId);
        $this->study = $this->study($branchId, $this->asignado->id);
    }

    private function branch(): int
    {
        return DB::table('branches')->insertGetId(['name' => 'Unidad Flujo '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function study(int $branchId, ?int $radiologistId): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular F'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Rosa', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Prueba',
            'gender' => 'F', 'birth_date' => '1990-11-12', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000002',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => StudyStatus::AGENDADO, 'radiologist_id' => $radiologistId,
        ]);
    }

    private function user(UserRole $role, int $branchId): User
    {
        return User::forceCreate([
            'name' => 'Usuario Flujo '.(++self::$seq),
            'email' => 'flujo-'.self::$seq.'@test.local',
            'password' => bcrypt('x'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    private function borrador(): Interpretation
    {
        return Interpretation::create([
            'study_id' => $this->study->id, 'study_type_id' => StudyType::factory()->create()->id,
            'user_id' => $this->asignado->id, 'text' => 'Borrador ficticio', 'kind' => 'oficial',
            'is_current' => true, 'version' => 1, 'status' => 9,
        ]);
    }

    public function test_el_residente_ia_no_resume_a_un_paciente_ajeno(): void
    {
        AiWallet::forceCreate(['branch_id' => null, 'balance' => 1000, 'grace_limit' => 0]);
        // Con el Residente encendido: así el candado que se prueba es el del procedimiento, no el interruptor.
        Setting::set('residente_ia_enabled', true);

        $this->actingAs($this->ajeno)->postJson('/interpretations/resident-chat', [
            'study_id' => $this->study->id, 'message' => '¿Qué antecedentes tiene?',
        ])->assertForbidden();
    }

    public function test_medico_ajeno_no_escribe_ni_firma_la_nota_del_procedimiento(): void
    {
        $borrador = $this->borrador();

        $this->actingAs($this->ajeno)->post('/interpretations', [
            'study_id' => $this->study->id, 'study_type_id' => $borrador->study_type_id, 'text' => 'Texto ajeno',
        ])->assertForbidden();
        $this->actingAs($this->ajeno)->post("/interpretations/{$borrador->id}/approve")->assertForbidden();

        $this->assertSame(1, Interpretation::where('study_id', $this->study->id)->count());
        $this->assertNull($borrador->fresh()->approved_at, 'Una nota ajena no se firma.');
    }

    public function test_medico_ajeno_no_genera_informe_de_aseguradora_ni_abre_el_procedimiento(): void
    {
        $this->actingAs($this->ajeno)->postJson("/interpretations/{$this->study->id}/aseguradoras/generate", [
            'aseguradora_key' => 'AXA', 'fields' => ['nombre' => 'X'],
        ])->assertForbidden();
        $this->actingAs($this->ajeno)->post("/studies/{$this->study->id}/open")->assertForbidden();

        $this->assertSame(0, StudyInsuranceReport::count());
        $this->assertSame(StudyStatus::AGENDADO, $this->study->fresh()->status);
    }

    public function test_medico_ajeno_no_marca_horas_del_transoperatorio(): void
    {
        Setting::set('quirofano_enabled', true);
        $surgery = Surgery::forceCreate([
            'study_id' => $this->study->id, 'branch_id' => $this->study->branch_id, 'patient_id' => $this->study->patient_id,
            'scheduled_start' => now()->subHour(), 'status' => 'confirmada',
        ]);

        $this->actingAs($this->ajeno)->post("/studies/{$this->study->id}/surgery-times", ['mark' => 'entered_room'])->assertForbidden();

        $this->assertNull($surgery->fresh()->entered_room_at);
    }

    public function test_recepcion_de_otra_unidad_no_cancela_ni_reescribe_el_procedimiento(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION, $this->branch());

        $this->actingAs($recepcion)->post("/studies/{$this->study->id}/cancel", ['cancel_reason' => 'Motivo ficticio'])->assertForbidden();
        $this->actingAs($recepcion)->put("/studies/{$this->study->id}", [
            'patient_id' => $this->study->patient_id, 'payer_id' => $this->study->payer_id,
            'study_date' => now()->toDateString(), 'study_type_ids' => [StudyType::factory()->create()->id],
        ])->assertForbidden();

        $this->assertSame(StudyStatus::AGENDADO, $this->study->fresh()->status);
    }

    public function test_el_medico_asignado_sigue_abriendo_escribiendo_y_firmando(): void
    {
        $tipo = StudyType::factory()->create();

        $this->actingAs($this->asignado)->post("/studies/{$this->study->id}/open")->assertNoContent();
        $this->assertSame(StudyStatus::EN_PROCESO, $this->study->fresh()->status);

        $this->actingAs($this->asignado)->from('/interpretations')->post('/interpretations', [
            'study_id' => $this->study->id, 'study_type_id' => $tipo->id, 'text' => 'Nota ficticia',
        ])->assertRedirect('/interpretations');

        $nota = Interpretation::where('study_id', $this->study->id)->sole();
        $this->actingAs($this->asignado)->from('/interpretations')
            ->post("/interpretations/{$nota->id}/approve")->assertRedirect('/interpretations');
        $this->assertNotNull($nota->fresh()->approved_at);
    }
}
