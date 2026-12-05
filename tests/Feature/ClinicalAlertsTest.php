<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Services\ClinicalAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Revisión de seguridad — Motor de alertas: las señales clínicas críticas (laboratorio fuera de rango,
 * egreso con Aldrete bajo, ASA alto) generan alerta automática para el equipo que alcanza el
 * procedimiento (StudyPolicy::view), sin el nombre de la paciente en el texto guardado.
 * Y la página pública de marketing no pinta contenido con v-html (XSS almacenado).
 */
class ClinicalAlertsTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private int $otherBranchId;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad A', 'created_at' => now(), 'updated_at' => now()]);
        $this->otherBranchId = DB::table('branches')->insertGetId(['name' => 'Unidad B', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(UserRole $role, ?int $branchId = null, bool $active = true): User
    {
        return User::forceCreate([
            'name' => 'Usuario '.(++self::$seq), 'email' => 'b8-'.self::$seq.'@test.local',
            'password' => bcrypt('secret'), 'role' => $role, 'active' => $active,
            'branch_id' => $branchId ?? $this->branchId,
        ]);
    }

    private function study(): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Lucía', 'paternal_last_name' => 'Montes', 'gender' => 'Femenino', 'birth_date' => '1980-05-01',
            'municipality' => 'Chihuahua', 'phone_primary' => '6141112233',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $this->branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    private function labItem(Study $study, User $by): LabOrderItem
    {
        $order = LabOrder::forceCreate([
            'study_id' => $study->id, 'patient_id' => $study->patient_id, 'ordered_by' => $by->id, 'status' => 'pendiente',
        ]);

        return LabOrderItem::forceCreate([
            'lab_order_id' => $order->id, 'test_key' => 'bh', 'test_name' => 'Biometría hemática', 'status' => 'pendiente',
        ]);
    }

    private function intervals(int $salidaColoracion): array
    {
        $row = fn ($m, $t, $c) => ['moment' => $m, 't' => $t, 'actividad' => 2, 'respiracion' => 2,
            'circulacion' => 2, 'conciencia' => 1, 'coloracion' => $c, 'saturacion' => 0, 'eva' => 2];

        return [$row('entrada', '10:00', 1), $row('salida', '11:00', $salidaColoracion)];
    }

    public function test_laboratorio_fuera_de_rango_alerta_al_equipo_que_alcanza_el_procedimiento(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN);
        $nurse = $this->user(UserRole::ENFERMERIA);
        $surgeon = $this->user(UserRole::CIRUJANO);
        $outsider = $this->user(UserRole::ENFERMERIA, $this->otherBranchId);
        $inactive = $this->user(UserRole::ANESTESIOLOGO, null, false);
        $reception = $this->user(UserRole::RECEPCION);
        // Precondición: la enfermera de otra unidad NO alcanza el procedimiento.
        $this->assertTrue(Gate::forUser($outsider)->denies('view', $study), 'precondición: candado por unidad');

        $item = $this->labItem($study, $admin);
        $this->actingAs($admin)->post("/lab-items/{$item->id}/result", ['values' => [
            ['label' => 'Hemoglobina', 'value' => '7.1', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16],
            ['label' => 'Leucocitos', 'value' => '8.0', 'unit' => '10³/µL', 'ref_low' => 4, 'ref_high' => 11],
        ]])->assertSessionHasNoErrors();

        $alerts = Alert::where('kind', ClinicalAlertService::KIND_LAB)->where('study_id', $study->id)->get();
        $this->assertEqualsCanonicalizing([$nurse->id, $surgeon->id], $alerts->pluck('target_user_id')->all(),
            'Solo personal clínico activo de la unidad; ni recepción, ni inactivos, ni otra unidad, ni quien capturó.');
        $a = $alerts->first();
        $this->assertSame('critical', $a->severity);
        $this->assertNull($a->created_by);
        $this->assertNull($a->target_role, 'Nunca a un rol completo: saltaría el candado de StudyPolicy.');
        $this->assertStringContainsString('Hemoglobina 7.1 g/dL', $a->message);
        $this->assertStringNotContainsString('Leucocitos', $a->message);
        $this->assertStringNotContainsString('Montes', $a->title.' '.$a->message, 'El nombre no se guarda en el texto.');
        $this->assertTrue(AuditLog::where('action', 'ALERT_AUTO')->where('study_id', $study->id)->exists());
        foreach ([$outsider, $inactive, $reception, $admin] as $u) {
            $this->assertFalse(Alert::where('target_user_id', $u->id)->exists());
        }
    }

    public function test_laboratorio_en_rango_no_alerta(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN);
        $this->user(UserRole::ENFERMERIA);
        $item = $this->labItem($study, $admin);
        $this->actingAs($admin)->post("/lab-items/{$item->id}/result", ['values' => [
            ['label' => 'Hemoglobina', 'value' => '13.5', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(0, Alert::count());
    }

    public function test_egreso_con_aldrete_bajo_alerta_y_en_minimo_no(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $nurse = $this->user(UserRole::ENFERMERIA);

        $bajo = $this->study();
        $this->actingAs($admin)->put("/studies/{$bajo->id}/recovery", [
            'intervals' => $this->intervals(0), 'authorize_discharge' => true,
            'discharge_override_reason' => 'Indicación del médico',
        ])->assertSessionHasNoErrors();
        $a = Alert::where('kind', ClinicalAlertService::KIND_ALDRETE)->where('study_id', $bajo->id)->sole();
        $this->assertSame($nurse->id, $a->target_user_id);
        $this->assertSame('Egreso con Aldrete 7 (mínimo 8)', $a->title);

        $ok = $this->study();
        $this->actingAs($admin)->put("/studies/{$ok->id}/recovery", [
            'intervals' => $this->intervals(2), 'authorize_discharge' => true,
        ])->assertSessionHasNoErrors();
        $this->assertFalse(Alert::where('study_id', $ok->id)->exists());
    }

    public function test_asa_alto_alerta_una_sola_vez_y_respeta_el_umbral_configurable(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $anest = $this->user(UserRole::ANESTESIOLOGO);
        $study = $this->study();

        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", ['asa' => 'II'])->assertSessionHasNoErrors();
        $this->assertSame(0, Alert::count(), 'ASA II no alerta con el umbral por omisión (III).');

        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", ['asa' => 'III'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", ['asa' => 'III'])->assertSessionHasNoErrors();
        $a = Alert::where('kind', ClinicalAlertService::KIND_ASA)->sole();
        $this->assertSame([$anest->id, 'warning', 'Riesgo anestésico ASA III'], [$a->target_user_id, $a->severity, $a->title]);

        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", ['asa' => 'IV-E'])->assertSessionHasNoErrors();
        $this->assertSame('critical', Alert::where('title', 'Riesgo anestésico ASA IV E')->sole()->severity);

        Setting::set(ClinicalAlertService::ASA_SETTING, 'II');
        $otro = $this->study();
        $this->assertSame(1, app(ClinicalAlertService::class)->asaHigh($otro, 'ii', $admin->id));
    }

    public function test_nivel_asa_se_lee_de_lo_escrito_a_mano(): void
    {
        foreach (['III' => 3, 'iii e' => 3, '3' => 3, 'IV-E' => 4, 'ASA II' => 2, 'V' => 5, 'I' => 1] as $raw => $lvl) {
            $this->assertSame($lvl, ClinicalAlertService::asaLevel($raw), $raw);
        }
        foreach ([null, '', 'X', 'IIII', '7', 'tres'] as $raw) {
            $this->assertNull(ClinicalAlertService::asaLevel($raw), (string) $raw);
        }
    }

    public function test_la_campana_pinta_el_nombre_al_leer_y_oculta_lo_que_ya_no_se_alcanza(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $nurse = $this->user(UserRole::ENFERMERIA);
        $study = $this->study();
        app(ClinicalAlertService::class)->asaHigh($study, 'IV', $admin->id);

        $alert = collect($this->actingAs($nurse)->getJson('/alerts')->assertOk()->json('alerts'))
            ->firstWhere('title', 'Riesgo anestésico ASA IV');
        $this->assertNotNull($alert);
        $this->assertSame('Sistema', $alert['creator'] ?? 'Sistema');
        $this->assertStringContainsString('Montes', (string) $alert['patient']);
        $this->assertSame("/interpretations?patient_id={$study->patient_id}&abrir={$study->id}", $alert['url']);

        // La enfermera cambia de unidad: la alerta deja de mostrarse (el candado se evalúa al leer).
        $nurse->forceFill(['branch_id' => $this->otherBranchId])->save();
        $this->assertTrue(Gate::forUser($nurse->fresh())->denies('view', $study), 'precondición: candado por unidad');
        $titles = collect($this->actingAs($nurse->fresh())->getJson('/alerts')->assertOk()->json('alerts'))->pluck('title');
        $this->assertNotContains('Riesgo anestésico ASA IV', $titles);
    }

    public function test_la_pagina_publica_de_marketing_no_usa_v_html(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/MarketingPublic.vue'));
        $this->assertStringNotContainsString('v-html', $vue, 'Contenido editable en ruta pública: solo interpolación escapada.');
    }
}
