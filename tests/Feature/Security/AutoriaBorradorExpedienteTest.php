<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\ClinicalNote;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\Study;
use App\Models\User;
use App\Policies\PatientPolicy;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AUTORÍA DE LOS BORRADORES del expediente (revisión 28-nov-2026).
 *
 * Un médico que sí atiende a la paciente —asignado a OTRO procedimiento suyo— reescribía el
 * borrador del tratante (el texto se pisaba en sitio, sin versión, y `user_id` pasaba a él) y lo
 * finalizaba (`approved_by` y el sello quedaban a su nombre). Ahora solo el autor edita o
 * finaliza su borrador; los demás escriben su propia nota. Las notas FINALIZADAS y su mecanismo
 * de versiones no cambian.
 *
 * Perfiles reales sembrados. Datos ficticios.
 */
class AutoriaBorradorExpedienteTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private User $tratante;

    private User $otro;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessProfileSeeder::class);

        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad Aut '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
        $this->tratante = $this->medico();
        $this->otro = $this->medico();
        $this->study = $this->study($this->tratante->id);
        // El otro médico atiende a la MISMA paciente en otro procedimiento: pasa la regla de escritura.
        $this->study($this->otro->id, $this->study->patient_id);
    }

    private function medico(): User
    {
        return User::forceCreate([
            'name' => 'Usuario Aut '.(++self::$seq), 'email' => 'aut-'.self::$seq.'@test.local',
            'password' => bcrypt('x'), 'role' => UserRole::MEDICO, 'branch_id' => $this->branchId, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', 'medico')->value('id'),
        ]);
    }

    private function study(?int $radiologistId, ?int $patientId = null): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular A'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patientId ??= Patient::forceCreate([
            'first_name' => 'Lucía', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Autoría',
            'gender' => 'F', 'birth_date' => '1982-05-05', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000005',
        ])->id;

        return Study::forceCreate([
            'patient_id' => $patientId, 'branch_id' => $this->branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1, 'radiologist_id' => $radiologistId,
        ]);
    }

    private function borrador(?Carbon $finalizada = null): ClinicalNote
    {
        return ClinicalNote::forceCreate([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $this->tratante->id,
            'type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Texto original del tratante',
            'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1,
            'finalized_at' => $finalizada, 'approved_by' => $finalizada ? $this->tratante->id : null,
        ]);
    }

    private function editar(User $quien, ClinicalNote $nota)
    {
        return $this->actingAs($quien)->from('/x')->post("/patients/{$this->study->patient_id}/notes", [
            'type' => $nota->type, 'content' => 'Texto reescrito', 'note_id' => $nota->id,
        ]);
    }

    public function test_otro_medico_no_reescribe_ni_finaliza_el_borrador_del_tratante(): void
    {
        $nota = $this->borrador();

        $this->editar($this->otro, $nota)->assertForbidden();
        $this->actingAs($this->otro)->post("/clinical-notes/{$nota->id}/finalize")->assertForbidden();

        $nota->refresh();
        $this->assertSame('Texto original del tratante', $nota->content);
        $this->assertSame($this->tratante->id, $nota->user_id, 'La autoría no cambia.');
        $this->assertNull($nota->finalized_at);
        $this->assertNull($nota->approved_by);
        $this->assertSame(0, DocumentSeal::count(), 'Ni se sella.');
    }

    public function test_el_autor_sigue_editando_y_finalizando_su_borrador(): void
    {
        $nota = $this->borrador();

        $this->editar($this->tratante, $nota)->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->assertSame('Texto reescrito', $nota->fresh()->content);

        $this->actingAs($this->tratante)->from('/x')->post("/clinical-notes/{$nota->id}/finalize")->assertRedirect('/x');
        $this->assertSame($this->tratante->id, $nota->fresh()->approved_by);
        $this->assertSame(1, DocumentSeal::count());
    }

    public function test_los_demas_escriben_su_propia_nota_y_versionan_la_finalizada_como_hoy(): void
    {
        $this->actingAs($this->otro)->from('/x')->post("/patients/{$this->study->patient_id}/notes", [
            'type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Nota propia del otro médico',
        ])->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->assertSame(1, ClinicalNote::where('user_id', $this->otro->id)->count());

        // Mecanismo de versiones intacto: corregir una FINALIZADA crea la versión siguiente.
        $finalizada = $this->borrador(now());
        $this->editar($this->otro, $finalizada)->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->assertSame('Texto original del tratante', $finalizada->fresh()->content, 'La finalizada no se toca.');
        $this->assertSame(2, ClinicalNote::where('note_group', $finalizada->note_group)->count());
    }

    public function test_el_autor_que_ya_no_atiende_a_la_paciente_tampoco_finaliza(): void
    {
        // La regla de escritura sigue mandando antes que la autoría: el tratante al que se le
        // reasignaron los procedimientos de la paciente deja de escribir en su expediente. Sin
        // esta prueba, el candado `write` de finalizar quedaría tapado por el de autoría. Depende
        // del commit de PatientPolicy::write (opción aparte): sin él no aplica.
        if (! method_exists(PatientPolicy::class, 'write')) {
            $this->markTestSkipped('Sin PatientPolicy::write la lectura y la escritura son la misma regla.');
        }
        $nota = $this->borrador();
        Study::where('patient_id', $this->study->patient_id)->update(['radiologist_id' => $this->otro->id]);

        $this->actingAs($this->tratante)->post("/clinical-notes/{$nota->id}/finalize")->assertForbidden();
        $this->assertNull($nota->fresh()->finalized_at);
    }
}
