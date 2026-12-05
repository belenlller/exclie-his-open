<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\ClinicalNote;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AUTORÍA DE LOS BORRADORES de las notas del procedimiento (`POST /studies/{id}/clinical-note`,
 * revisión 28-nov-2026). Mismo patrón que el expediente: otro usuario que
 * alcanza el procedimiento —aquí el primer ayudante con su ficha ligada— reescribía en sitio el
 * borrador del cirujano y la autoría pasaba a él. Ahora solo el autor edita su borrador; corregir
 * una nota FINALIZADA sigue creando la versión siguiente.
 *
 * Perfiles reales sembrados. Datos ficticios.
 */
class AutoriaBorradorProcedimientoTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $cirujano;

    private User $ayudante;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessProfileSeeder::class);
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);

        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad AutP '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
        $this->cirujano = $this->medico($branchId);
        $this->ayudante = $this->medico($branchId);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular AP'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Inés', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Procedimiento',
            'gender' => 'F', 'birth_date' => '1986-06-06', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000006',
        ]);
        $this->study = Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1, 'radiologist_id' => $this->cirujano->id,
        ]);
        // La ficha se liga a la cuenta solo por cédula (LigaCuentaPorCedula): cédula ficticia en las dos.
        $cedula = 'FICT-AP-'.self::$seq;
        $this->ayudante->forceFill(['professional_id' => $cedula])->save();
        $ficha = Surgeon::forceCreate(['name' => 'Dr. Ayudante Ficticio', 'branch_id' => $branchId, 'active' => true, 'professional_id' => $cedula, 'user_id' => $this->ayudante->id]);
        $this->assertSame($this->ayudante->id, (int) $ficha->user_id, 'Precondición: la ficha quedó ligada a la cuenta del ayudante.');
        Surgery::forceCreate([
            'study_id' => $this->study->id, 'branch_id' => $branchId, 'patient_id' => $patient->id,
            'assistant_surgeon_id' => $ficha->id, 'scheduled_start' => now(), 'status' => 'en_curso',
        ]);
    }

    private function medico(int $branchId): User
    {
        return User::forceCreate([
            'name' => 'Usuario AutP '.(++self::$seq), 'email' => 'autp-'.self::$seq.'@test.local',
            'password' => bcrypt('x'), 'role' => UserRole::MEDICO, 'branch_id' => $branchId, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', 'medico')->value('id'),
        ]);
    }

    private function nota(bool $finalizada = false): ClinicalNote
    {
        return ClinicalNote::forceCreate([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $this->cirujano->id,
            'type' => 'historia_clinica', 'content' => 'Diagnósticos: Dx original ficticio',
            'structured' => ['diagnosticos' => 'Dx original ficticio'],
            'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1,
            'finalized_at' => $finalizada ? now() : null, 'approved_by' => $finalizada ? $this->cirujano->id : null,
        ]);
    }

    private function guardar(User $quien, ClinicalNote $nota)
    {
        return $this->actingAs($quien)->from('/interpretations')->post("/studies/{$this->study->id}/clinical-note", [
            'type' => 'historia_clinica', 'structured' => ['diagnosticos' => 'Dx reescrito ficticio'], 'note_id' => $nota->id,
        ]);
    }

    public function test_el_ayudante_no_reescribe_el_borrador_del_cirujano(): void
    {
        $nota = $this->nota();
        $this->assertTrue($this->study->isAssignedTo($this->ayudante), 'El ayudante sí alcanza el procedimiento.');

        $this->guardar($this->ayudante, $nota)->assertForbidden();

        $nota->refresh();
        $this->assertSame('Dx original ficticio', $nota->structured['diagnosticos'] ?? null);
        $this->assertSame($this->cirujano->id, $nota->user_id, 'La autoría no cambia.');
    }

    public function test_el_autor_edita_su_borrador_y_la_finalizada_se_sigue_versionando(): void
    {
        $nota = $this->nota();
        $this->guardar($this->cirujano, $nota)->assertRedirect('/interpretations')->assertSessionHasNoErrors();
        $this->assertSame('Dx reescrito ficticio', $nota->fresh()->structured['diagnosticos'] ?? null);

        $finalizada = $this->nota(true);
        $this->guardar($this->ayudante, $finalizada)->assertRedirect('/interpretations')->assertSessionHasNoErrors();
        $this->assertSame('Dx original ficticio', $finalizada->fresh()->structured['diagnosticos'] ?? null, 'La finalizada no se toca.');
        $this->assertSame(2, ClinicalNote::where('note_group', $finalizada->note_group)->count());
    }
}
