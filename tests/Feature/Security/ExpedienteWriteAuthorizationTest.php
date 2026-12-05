<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\ClinicalFile;
use App\Models\ClinicalNote;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\PatientAntecedent;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use App\Models\UserViewOverride;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * ESCRITURAS en el EXPEDIENTE (revisiones del 23 y del 28-nov-2026).
 *
 * La primera versión de estas pruebas usaba el ROL legado sin perfil, que no tiene la pantalla
 * Pacientes; con él `PatientPolicy::view` decía que no y todo parecía cerrado. En producción los
 * médicos entran con el perfil «Médico especialista», que SÍ trae Pacientes: `view` les dice que
 * sí con cualquier paciente, y un médico que no atiende a la paciente escribía notas, FINALIZABA
 * (sellaba con su nombre) la del tratante y subía o borraba adjuntos. Aquí todo va con el perfil
 * real y las escrituras pasan por `PatientPolicy::write`: el médico limitado a «solo mis
 * asignados» escribe solo si tiene un procedimiento de esa paciente en su bandeja. La lectura se
 * queda como hoy.
 *
 * Datos ficticios.
 */
class ExpedienteWriteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private Study $study;

    private User $asignado;

    private User $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.uploads_disk', 'local'));
        config(['subidas.min_libre_gb' => 0]);
        $this->seed(AccessProfileSeeder::class);

        $this->branchId = $this->branch();
        $this->asignado = $this->user('medico', UserRole::MEDICO, $this->branchId);
        $this->ajeno = $this->user('medico', UserRole::MEDICO, $this->branchId);
        $this->study = $this->study($this->branchId, $this->asignado->id);
    }

    private function branch(): int
    {
        return DB::table('branches')->insertGetId(['name' => 'Unidad Exp '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function study(int $branchId, ?int $radiologistId, ?int $patientId = null): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular E'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patientId ??= Patient::forceCreate([
            'first_name' => 'Marta', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Prueba',
            'gender' => 'F', 'birth_date' => '1979-07-21', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000001',
        ])->id;

        return Study::forceCreate([
            'patient_id' => $patientId, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1, 'radiologist_id' => $radiologistId,
        ]);
    }

    /** Usuario con el PERFIL real (slug del seeder); sin perfil = camino legado por rol. */
    private function user(?string $perfil, UserRole $role, int $branchId): User
    {
        return User::forceCreate([
            'name' => 'Usuario Exp '.(++self::$seq),
            'email' => 'exp-'.self::$seq.'@test.local',
            'password' => bcrypt('x'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
            'access_profile_id' => $perfil ? AccessProfile::where('slug', $perfil)->value('id') : null,
        ]);
    }

    private function borrador(User $autor): ClinicalNote
    {
        return ClinicalNote::forceCreate([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $autor->id,
            'type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Borrador ficticio',
            'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1,
        ]);
    }

    private function adjunto(?int $studyId = null): ClinicalFile
    {
        $path = 'expedientes/'.$this->study->patient_id.'/ficticio-'.(++self::$seq).'.pdf';
        Storage::disk((string) config('filesystems.uploads_disk', 'local'))->put($path, '%PDF-ficticio');

        return ClinicalFile::forceCreate([
            'patient_id' => $this->study->patient_id, 'study_id' => $studyId,
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Adjunto ficticio',
            'file_path' => $path, 'mime' => 'application/pdf', 'size' => 13,
        ]);
    }

    private function nota(): array
    {
        return ['type' => array_key_first(ClinicalNote::TYPES), 'content' => 'Nota ficticia'];
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->create('ficticio.pdf', 10, 'application/pdf');
    }

    public function test_medico_no_asignado_con_pantalla_pacientes_no_escribe_finaliza_adjunta_ni_borra(): void
    {
        $patientId = $this->study->patient_id;
        $borrador = $this->borrador($this->asignado);
        // Adjunto SIN procedimiento: lo único que lo protege es la regla de escritura del paciente.
        $adjunto = $this->adjunto();
        // «Eliminar registros» concedido por usuario: en la siembra solo lo tiene el administrador.
        UserViewOverride::create(['user_id' => $this->ajeno->id, 'view_key' => 'accion.eliminar', 'capability' => 'ver', 'enabled' => true]);
        $ajeno = $this->ajeno->fresh();

        $this->assertTrue($ajeno->can('ver-pacientes'), 'El perfil Médico especialista trae la pantalla Pacientes.');
        $this->assertTrue($ajeno->can('eliminar'));

        $this->actingAs($ajeno)->post("/patients/{$patientId}/notes", $this->nota())->assertForbidden();
        $this->actingAs($ajeno)->post("/clinical-notes/{$borrador->id}/finalize")->assertForbidden();
        $this->actingAs($ajeno)->post("/patients/{$patientId}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Adjunto ficticio', 'file' => $this->pdf(),
        ])->assertForbidden();
        $this->actingAs($ajeno)->deleteJson("/clinical-files/{$adjunto->id}")->assertForbidden();

        $this->assertSame(1, ClinicalNote::where('patient_id', $patientId)->count(), 'No se crea nota.');
        $this->assertNull($borrador->fresh()->finalized_at, 'La nota del tratante no se finaliza.');
        $this->assertSame(0, DocumentSeal::count(), 'Ni se sella.');
        $this->assertSame(1, ClinicalFile::count(), 'Ni se sube ni se borra un adjunto.');
    }

    public function test_medico_no_asignado_sigue_leyendo_el_expediente_en_solo_lectura(): void
    {
        $adjunto = $this->adjunto();

        $this->actingAs($this->ajeno)->get("/patients/{$this->study->patient_id}/expediente")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Expediente')->where('canWriteNotes', false));
        $this->actingAs($this->ajeno)->get("/clinical-files/{$adjunto->id}")->assertOk();

        $this->actingAs($this->asignado)->get("/patients/{$this->study->patient_id}/expediente")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canWriteNotes', true));
    }

    public function test_asignado_en_otra_unidad_no_escribe(): void
    {
        // La única cirugía de esta paciente que lo nombra es de OTRA unidad: su bandeja no la
        // muestra y StudyPolicy no le deja abrirla.
        $deOtraUnidad = $this->study($this->branch(), $this->ajeno->id);

        $this->actingAs($this->ajeno)->post("/patients/{$deOtraUnidad->patient_id}/notes", $this->nota())->assertForbidden();
        $this->assertSame(0, ClinicalNote::count());
    }

    public function test_medico_ajeno_no_lista_ni_anexa_archivos_del_expediente_desde_el_procedimiento(): void
    {
        $id = $this->study->id;

        $this->actingAs($this->ajeno)->getJson("/studies/{$id}/files")->assertForbidden();
        $this->actingAs($this->ajeno)->post("/studies/{$id}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Archivo ficticio', 'file' => $this->pdf(),
        ])->assertForbidden();

        $this->assertSame(0, ClinicalFile::count());
    }

    public function test_la_nota_no_se_cuelga_del_procedimiento_de_otro_paciente(): void
    {
        $otro = $this->study($this->branchId, $this->asignado->id);

        $this->actingAs($this->asignado)->from("/patients/{$this->study->patient_id}/expediente")
            ->post("/patients/{$this->study->patient_id}/notes", $this->nota() + ['study_id' => $otro->id])
            ->assertRedirect("/patients/{$this->study->patient_id}/expediente")->assertSessionHasErrors('study_id');

        $this->assertSame(0, ClinicalNote::count());
    }

    public function test_el_medico_asignado_sigue_escribiendo_finalizando_y_anexando(): void
    {
        $patientId = $this->study->patient_id;
        $id = $this->study->id;

        $this->actingAs($this->asignado)->from('/interpretations')
            ->post("/patients/{$patientId}/notes", $this->nota() + ['study_id' => $id])
            ->assertRedirect('/interpretations')->assertSessionHasNoErrors();

        $nota = ClinicalNote::where('patient_id', $patientId)->sole();
        $this->assertSame($id, $nota->study_id);

        $this->actingAs($this->asignado)->from('/interpretations')
            ->post("/clinical-notes/{$nota->id}/finalize")->assertRedirect('/interpretations');
        $this->assertNotNull($nota->fresh()->finalized_at);

        $this->actingAs($this->asignado)->post("/studies/{$id}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Archivo ficticio', 'file' => $this->pdf(),
        ])->assertCreated();
        $this->actingAs($this->asignado)->from("/patients/{$patientId}/expediente")->post("/patients/{$patientId}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Archivo ficticio 2', 'file' => $this->pdf(),
        ])->assertRedirect("/patients/{$patientId}/expediente")->assertSessionHasNoErrors();
        $this->actingAs($this->asignado)->getJson("/studies/{$id}/files")->assertOk()->assertJsonCount(2, 'files');
    }

    public function test_el_cirujano_del_equipo_con_ficha_ligada_tambien_escribe(): void
    {
        $cirujano = $this->user('medico', UserRole::MEDICO, $this->branchId);
        // La ficha se liga a la cuenta solo por cédula (LigaCuentaPorCedula): cédula ficticia en las dos.
        $cirujano->forceFill(['professional_id' => 'FICT-EXP-1'])->save();
        $ficha = Surgeon::forceCreate(['name' => 'Dr. Ficticio Exp', 'branch_id' => $this->branchId, 'active' => true, 'professional_id' => 'FICT-EXP-1', 'user_id' => $cirujano->id]);
        $this->assertSame($cirujano->id, (int) $ficha->user_id, 'Precondición: la ficha quedó ligada a la cuenta del cirujano.');
        Surgery::forceCreate([
            'study_id' => $this->study->id, 'branch_id' => $this->branchId, 'patient_id' => $this->study->patient_id,
            'surgeon_id' => $ficha->id, 'scheduled_start' => now(), 'status' => 'en_curso',
        ]);

        $this->actingAs($cirujano)->from('/interpretations')
            ->post("/patients/{$this->study->patient_id}/notes", $this->nota())
            ->assertRedirect('/interpretations')->assertSessionHasNoErrors();
        $this->assertSame(1, ClinicalNote::count());
    }

    public function test_quien_no_esta_limitado_a_sus_asignados_escribe_como_hoy(): void
    {
        $patientId = $this->study->patient_id;

        $this->actingAs($this->user('enfermeria', UserRole::ENFERMERIA, $this->branchId))->from('/x')
            ->post("/patients/{$patientId}/notes", $this->nota())->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->actingAs($this->user('admin', UserRole::ADMIN, $this->branch()))->from('/x')
            ->post("/patients/{$patientId}/notes", $this->nota())->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->actingAs($this->user('admision', UserRole::RECEPCION, $this->branchId))->from('/x')->post("/patients/{$patientId}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Adjunto ficticio', 'file' => $this->pdf(),
        ])->assertRedirect('/x')->assertSessionHasNoErrors();

        $this->assertSame(2, ClinicalNote::count());
        $this->assertSame(1, ClinicalFile::count());
    }

    public function test_alergias_y_antecedentes_siguen_la_misma_regla_de_escritura(): void
    {
        $patientId = $this->study->patient_id;
        $patient = Patient::findOrFail($patientId);
        $alergia = $patient->allergies()->create(['substance' => 'Sustancia ficticia']);
        $antecedente = $patient->antecedents()->create(['type' => array_key_first(PatientAntecedent::TYPES), 'description' => 'Antecedente ficticio']);
        UserViewOverride::create(['user_id' => $this->ajeno->id, 'view_key' => 'accion.eliminar', 'capability' => 'ver', 'enabled' => true]);
        $ajeno = $this->ajeno->fresh();

        $this->actingAs($ajeno)->post("/patients/{$patientId}/allergies", ['substance' => 'Otra sustancia ficticia'])->assertForbidden();
        $this->actingAs($ajeno)->post("/patients/{$patientId}/antecedents", [
            'type' => array_key_first(PatientAntecedent::TYPES), 'description' => 'Otro antecedente ficticio',
        ])->assertForbidden();
        $this->actingAs($ajeno)->delete("/allergies/{$alergia->id}")->assertForbidden();
        $this->actingAs($ajeno)->delete("/antecedents/{$antecedente->id}")->assertForbidden();
        $this->assertSame(1, $patient->allergies()->count());
        $this->assertSame(1, $patient->antecedents()->count());

        // El tratante registra; el administrador (único con «Eliminar» en la siembra) borra.
        $this->actingAs($this->asignado)->from('/x')->post("/patients/{$patientId}/allergies", ['substance' => 'Otra sustancia ficticia'])
            ->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->actingAs($this->asignado)->from('/x')->post("/patients/{$patientId}/antecedents", [
            'type' => array_key_first(PatientAntecedent::TYPES), 'description' => 'Otro antecedente ficticio',
        ])->assertRedirect('/x')->assertSessionHasNoErrors();
        $admin = $this->user('admin', UserRole::ADMIN, $this->branchId);
        $this->actingAs($admin)->from('/x')->delete("/allergies/{$alergia->id}")->assertRedirect('/x');
        $this->actingAs($admin)->from('/x')->delete("/antecedents/{$antecedente->id}")->assertRedirect('/x');
        $this->assertSame(1, $patient->allergies()->count());
        $this->assertSame(1, $patient->antecedents()->count());
    }

    public function test_el_medico_con_rol_legado_sin_perfil_sigue_fuera(): void
    {
        $legado = $this->user(null, UserRole::MEDICO, $this->branchId);
        $borrador = $this->borrador($this->asignado);

        $this->actingAs($legado)->post("/patients/{$this->study->patient_id}/notes", $this->nota())->assertForbidden();
        $this->actingAs($legado)->post("/clinical-notes/{$borrador->id}/finalize")->assertForbidden();
        $this->assertNull($borrador->fresh()->finalized_at);
    }
}
