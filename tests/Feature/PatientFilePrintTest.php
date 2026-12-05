<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\PatientFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «IMPRIMIR FICHA» (21-oct-2026): los impresos que firma el paciente, de una vez.
 *
 * La selección es DE LA CLÍNICA. Lo que se fija aquí: que mientras no la definan no hay nada
 * que imprimir (el botón sale deshabilitado), que sólo el administrador la define y sólo con
 * impresos que existen, y que la página de la ficha NO pinta PHI: cada impreso lo pide el
 * navegador a su ruta de siempre, con su guardia de pestaña.
 */
class PatientFilePrintTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function user(UserRole $role): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role->name, 'email' => 'ficha'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'), 'role' => $role, 'active' => true,
        ]);
    }

    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate(['first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'gender' => 'Femenino', 'birth_date' => '1980-01-01', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567']);

        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return Study::forceCreate(['patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId, 'study_date' => now(), 'status' => 1]);
    }

    public function test_sin_lista_definida_la_ficha_esta_vacia(): void
    {
        $this->assertSame([], PatientFile::selected());
        $study = $this->study();

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/ficha")
            ->assertOk()
            ->assertSee('La ficha todavía no está definida');
    }

    public function test_el_admin_define_la_ficha_en_orden_y_queda_en_bitacora(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))
            ->put('/configuracion/ficha-paciente', ['impresos' => ['consentimiento', 'ficha-identificacion', 'legal/privacy_notice']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['consentimiento', 'ficha-identificacion', 'legal/privacy_notice'], PatientFile::selected());
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_FILE_CONFIGURED']);
    }

    public function test_no_acepta_impresos_que_no_existen(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))
            ->put('/configuracion/ficha-paciente', ['impresos' => ['ficha-identificacion', 'otra-cosa']])
            ->assertSessionHasErrors('impresos.1');

        $this->assertSame([], PatientFile::selected());
    }

    public function test_solo_el_admin_define_la_ficha(): void
    {
        $this->actingAs($this->user(UserRole::MEDICO))
            ->put('/configuracion/ficha-paciente', ['impresos' => ['ficha-identificacion']])
            ->assertForbidden();

        $this->assertSame([], PatientFile::selected());
    }

    public function test_la_pagina_pide_cada_impreso_a_su_ruta_en_el_orden_elegido_sin_pintar_phi(): void
    {
        Setting::set(PatientFile::SETTING, ['legal/privacy_notice', 'ficha-identificacion']);
        $study = $this->study();

        $html = $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/ficha?print=1")
            ->assertOk()
            ->getContent();

        $aviso = strpos($html, "studies\\/{$study->id}\\/print\\/legal\\/privacy_notice");
        $ficha = strpos($html, "studies\\/{$study->id}\\/print\\/ficha-identificacion");
        $this->assertNotFalse($aviso);
        $this->assertNotFalse($ficha);
        $this->assertLessThan($ficha, $aviso, 'La ficha no respeta el orden que eligió la clínica.');
        // La página sólo rotula el folio: el nombre del paciente sale en cada impreso, no aquí.
        $this->assertStringNotContainsString('Pérez', $html);
        $this->assertDatabaseHas('audit_log', ['action' => 'PROC_PATIENT_FILE_PRINT', 'study_id' => $study->id]);
    }

    public function test_un_slug_retirado_del_catalogo_no_rompe_la_ficha(): void
    {
        Setting::set(PatientFile::SETTING, ['ya-no-existe', 'consentimiento']);

        $this->assertSame(['consentimiento'], PatientFile::selected());
    }
}
