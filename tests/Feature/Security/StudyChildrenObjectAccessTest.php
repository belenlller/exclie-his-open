<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicalPhoto;
use App\Models\Followup;
use App\Models\Implant;
use App\Models\PathologyStudy;
use App\Models\Patient;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov-2026: lo que cuelga de un procedimiento (fotos clínicas,
 * implantes, histopatología, seguimientos) pasa por `StudyPolicy::view`, igual que Terapias.
 *
 * Antes bastaba el gate de rol `ver-interpretaciones`: un médico sin «Ver todos» abría la foto
 * clínica de cualquier paciente cambiando el número de `/photos/{id}/file`, y escribía o
 * borraba implantes y muestras de procedimientos que no eran suyos.
 *
 * Datos ficticios.
 */
class StudyChildrenObjectAccessTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private Study $study;

    private User $asignado;

    private User $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.uploads_disk', 'local'));

        $branchId = $this->branch();
        $this->asignado = $this->user(UserRole::MEDICO, $branchId);
        $this->ajeno = $this->user(UserRole::MEDICO, $branchId);
        $this->study = $this->study($branchId, $this->asignado->id);
    }

    private function branch(): int
    {
        return DB::table('branches')->insertGetId(['name' => 'Unidad Hijos '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function study(int $branchId, ?int $radiologistId): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular H'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Lucía', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Prueba',
            'gender' => 'F', 'birth_date' => '1985-02-03', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000000',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1, 'radiologist_id' => $radiologistId,
        ]);
    }

    private function user(UserRole $role, int $branchId): User
    {
        return User::forceCreate([
            'name' => 'Usuario Hijos '.(++self::$seq),
            'email' => 'hijos-'.self::$seq.'@test.local',
            'password' => bcrypt('x'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    private function photo(): ClinicalPhoto
    {
        $disk = Storage::disk((string) config('filesystems.uploads_disk', 'local'));
        $disk->put("photos/{$this->study->id}/ficticia.jpg", 'jpeg-ficticio');

        return ClinicalPhoto::forceCreate([
            'study_id' => $this->study->id, 'patient_id' => $this->study->patient_id,
            'category' => 'pre_qx', 'purpose' => 'expediente',
            'path' => "photos/{$this->study->id}/ficticia.jpg", 'mime' => 'image/jpeg',
        ]);
    }

    private function implant(): Implant
    {
        return Implant::forceCreate([
            'study_id' => $this->study->id, 'patient_id' => $this->study->patient_id,
            'description' => 'Implante ficticio', 'quantity' => 1,
        ]);
    }

    private function pathology(): PathologyStudy
    {
        return PathologyStudy::forceCreate([
            'study_id' => $this->study->id, 'patient_id' => $this->study->patient_id, 'specimen' => 'Pieza ficticia',
        ]);
    }

    private function followup(): Followup
    {
        return Followup::forceCreate([
            'study_id' => $this->study->id, 'patient_id' => $this->study->patient_id,
            'label' => 'Control ficticio', 'due_date' => now()->addWeek()->toDateString(),
        ]);
    }

    public function test_medico_no_asignado_no_abre_la_foto_clinica_por_su_numero(): void
    {
        $photo = $this->photo();

        $this->actingAs($this->ajeno)->get("/photos/{$photo->id}/file")->assertForbidden();
        $this->actingAs($this->ajeno)->getJson("/studies/{$this->study->id}/photos")->assertForbidden();

        $this->assertSame(0, AuditLog::where('action', 'CLINICAL_PHOTO_VIEW')->count(),
            'Un intento negado no se asienta como consulta de la foto.');
    }

    public function test_medico_no_asignado_no_lee_ni_escribe_implantes_muestras_ni_seguimientos(): void
    {
        $id = $this->study->id;
        $implant = $this->implant();
        $pathology = $this->pathology();
        $followup = $this->followup();

        $this->actingAs($this->ajeno)->getJson("/studies/{$id}/implants")->assertForbidden();
        $this->actingAs($this->ajeno)->getJson("/studies/{$id}/followups")->assertForbidden();
        $this->actingAs($this->ajeno)->post("/studies/{$id}/implants", ['description' => 'X', 'quantity' => 1])->assertForbidden();
        $this->actingAs($this->ajeno)->post("/implants/{$implant->id}/card-delivered")->assertForbidden();
        $this->actingAs($this->ajeno)->post("/studies/{$id}/pathology", ['specimen' => 'X'])->assertForbidden();
        $this->actingAs($this->ajeno)->post("/pathology/{$pathology->id}/status", ['status' => 'en_proceso'])->assertForbidden();
        $this->actingAs($this->ajeno)->post("/studies/{$id}/followups", ['label' => 'X', 'due_date' => now()->toDateString()])->assertForbidden();
        $this->actingAs($this->ajeno)->post("/studies/{$id}/followups/generate")->assertForbidden();
        $this->actingAs($this->ajeno)->post("/followups/{$followup->id}/done", ['score' => 10])->assertForbidden();

        $this->assertSame(1, Implant::where('study_id', $id)->count());
        $this->assertNull($implant->fresh()->card_delivered_at);
        $this->assertSame('solicitado', $pathology->fresh()->status);
        $this->assertNull($followup->fresh()->done_at);
    }

    public function test_el_borrado_tambien_respeta_la_unidad(): void
    {
        // `eliminar` es de administración; un administrativo casado a OTRA unidad no borra aquí.
        $otraUnidad = $this->user(UserRole::ADMINISTRATIVO, $this->branch());
        $photo = $this->photo();
        $implant = $this->implant();
        $pathology = $this->pathology();
        $followup = $this->followup();

        $this->actingAs($otraUnidad)->delete("/photos/{$photo->id}")->assertForbidden();
        $this->actingAs($otraUnidad)->delete("/implants/{$implant->id}")->assertForbidden();
        $this->actingAs($otraUnidad)->delete("/pathology/{$pathology->id}")->assertForbidden();
        $this->actingAs($otraUnidad)->delete("/followups/{$followup->id}")->assertForbidden();

        $this->assertNotNull($photo->fresh());
        $this->assertNotNull($implant->fresh());
        $this->assertNotNull($pathology->fresh());
        $this->assertNotNull($followup->fresh());
    }

    public function test_el_medico_asignado_y_enfermeria_de_la_unidad_siguen_trabajando(): void
    {
        $id = $this->study->id;
        $photo = $this->photo();
        $enfermera = $this->user(UserRole::ENFERMERIA, $this->study->branch_id);

        $this->actingAs($this->asignado)->get("/photos/{$photo->id}/file")->assertOk();
        $this->actingAs($this->asignado)->getJson("/studies/{$id}/photos")->assertOk()->assertJsonCount(1, 'photos');
        $this->actingAs($this->asignado)->getJson("/studies/{$id}/implants")->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'CLINICAL_PHOTO_VIEW')->count());

        $this->actingAs($enfermera)->getJson("/studies/{$id}/followups")->assertOk();
        $this->actingAs($enfermera)->from('/interpretations')
            ->post("/studies/{$id}/implants", ['description' => 'Implante ficticio 2', 'quantity' => 1])
            ->assertRedirect('/interpretations');
        $this->actingAs($enfermera)->from('/interpretations')
            ->post("/studies/{$id}/pathology", ['specimen' => 'Pieza ficticia 2'])
            ->assertRedirect('/interpretations');

        $this->assertSame(1, Implant::where('study_id', $id)->count());
        $this->assertSame(1, PathologyStudy::where('study_id', $id)->count());
    }
}
