<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Services\GeminiClient;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiUsageLog;
use App\Models\AiWallet;
use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\ClinicalPhoto;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use App\Models\UserViewOverride;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Acceso clínico por id con perfiles reales (28-nov-2026): las pruebas anteriores
 * usaban el ROL legado sin perfil, y en producción nadie entra así. Aquí cada usuario lleva el
 * PERFIL sembrado (`AccessProfileSeeder`) que tiene en la clínica: «Médico especialista» con
 * rol MEDICO (los médicos activos), «Administrador», «Admisión», «Enfermera quirúrgica».
 *
 * Datos ficticios. Ninguna prueba sale a internet (`Http::preventStrayRequests`).
 */
class PerfilRealObjectAccessTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake((string) config('filesystems.uploads_disk', 'local'));
        config(['subidas.min_libre_gb' => 0]);
        $this->seed(AccessProfileSeeder::class);
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('quirofano_enabled', true);
    }

    private function branch(): int
    {
        return DB::table('branches')->insertGetId(['name' => 'Unidad PR '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Usuario con el PERFIL real (slug del seeder) y el rol con el que vive en producción. */
    private function user(string $perfil, UserRole $rol, int $branchId): User
    {
        return User::forceCreate([
            'name' => 'Usuario PR '.(++self::$seq),
            'email' => 'pr-'.self::$seq.'@test.local',
            'password' => bcrypt('x'),
            'role' => $rol,
            'branch_id' => $branchId,
            'active' => true,
            'access_profile_id' => AccessProfile::where('slug', $perfil)->value('id'),
        ]);
    }

    private function medico(int $branchId): User
    {
        return $this->user('medico', UserRole::MEDICO, $branchId);
    }

    private function patient(): Patient
    {
        return Patient::forceCreate([
            'first_name' => 'Elena', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Perfil',
            'gender' => 'F', 'birth_date' => '1985-03-03', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000003',
        ]);
    }

    private function study(int $branchId, ?int $radiologistId, ?Patient $patient = null): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular PR'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return Study::forceCreate([
            'patient_id' => ($patient ?? $this->patient())->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => StudyStatus::EN_PROCESO, 'radiologist_id' => $radiologistId,
        ]);
    }

    private function surgery(Study $study, ?int $surgeonId = null): Surgery
    {
        return Surgery::forceCreate([
            'study_id' => $study->id, 'branch_id' => $study->branch_id, 'patient_id' => $study->patient_id,
            'surgeon_id' => $surgeonId, 'scheduled_start' => now()->subHour(), 'status' => 'confirmada',
        ]);
    }

    // ── H2: AgendaQX (confirmar, tiempos, estatus) ──────────────────────────────────────────

    public function test_agenda_medico_de_otra_unidad_no_marca_tiempos_ni_cancela_ni_confirma(): void
    {
        $a = $this->branch();
        $surgery = $this->surgery($this->study($a, $this->medico($a)->id));
        $deOtraUnidad = $this->medico($this->branch());

        $this->assertTrue($deOtraUnidad->can('ver-agenda-qx'), 'El perfil Médico especialista abre AgendaQX.');
        $this->actingAs($deOtraUnidad)->post("/agenda-qx/surgeries/{$surgery->id}/times", ['mark' => 'entered_room'])->assertForbidden();
        $this->actingAs($deOtraUnidad)->post("/agenda-qx/surgeries/{$surgery->id}/status", ['status' => 'cancelada'])->assertForbidden();
        $this->actingAs($deOtraUnidad)->post("/agenda-qx/surgeries/{$surgery->id}/confirm", ['fasting_confirmed' => true])->assertForbidden();

        $surgery->refresh();
        $this->assertNull($surgery->entered_room_at);
        $this->assertSame('confirmada', $surgery->status);
        $this->assertNull($surgery->confirmed_at);
    }

    public function test_agenda_medico_no_asignado_de_la_misma_unidad_tampoco(): void
    {
        $a = $this->branch();
        $surgery = $this->surgery($this->study($a, $this->medico($a)->id));
        $ajeno = $this->medico($a);

        $this->actingAs($ajeno)->post("/agenda-qx/surgeries/{$surgery->id}/times", ['mark' => 'entered_room'])->assertForbidden();
        $this->actingAs($ajeno)->post("/agenda-qx/surgeries/{$surgery->id}/status", ['status' => 'cancelada'])->assertForbidden();
        $this->actingAs($ajeno)->post("/agenda-qx/surgeries/{$surgery->id}/confirm", ['fasting_confirmed' => true])->assertForbidden();

        $this->assertSame('confirmada', $surgery->fresh()->status);
    }

    public function test_agenda_cirugia_sin_procedimiento_respeta_la_unidad_y_deja_fuera_al_medico_limitado(): void
    {
        $a = $this->branch();
        $legada = Surgery::forceCreate([
            'study_id' => null, 'branch_id' => $a, 'patient_id' => $this->patient()->id,
            'scheduled_start' => now()->subHour(), 'status' => 'confirmada',
        ]);

        $this->actingAs($this->user('enfermera-quirurgica', UserRole::ENFERMERIA, $this->branch()))
            ->post("/agenda-qx/surgeries/{$legada->id}/status", ['status' => 'cancelada'])->assertForbidden();
        $this->actingAs($this->medico($a))
            ->post("/agenda-qx/surgeries/{$legada->id}/status", ['status' => 'cancelada'])->assertForbidden();
        $this->assertSame('confirmada', $legada->fresh()->status);

        $this->actingAs($this->user('enfermera-quirurgica', UserRole::ENFERMERIA, $a))->from('/agenda-qx')
            ->post("/agenda-qx/surgeries/{$legada->id}/status", ['status' => 'finalizada'])->assertRedirect('/agenda-qx');
        $this->assertSame('finalizada', $legada->fresh()->status);
    }

    public function test_agenda_quien_trabaja_la_cirugia_sigue_marcando_confirmando_y_cambiando_estatus(): void
    {
        $a = $this->branch();
        $tratante = $this->medico($a);
        $surgery = $this->surgery($this->study($a, $tratante->id));

        // Médico responsable del procedimiento.
        $this->actingAs($tratante)->from('/agenda-qx')
            ->post("/agenda-qx/surgeries/{$surgery->id}/times", ['mark' => 'entered_room'])->assertRedirect('/agenda-qx');
        $this->assertNotNull($surgery->fresh()->entered_room_at);

        // Cirujano del equipo con su ficha ligada a la cuenta (sin ser el responsable).
        $cirujano = $this->medico($a);
        // La ficha se liga a la cuenta solo por cédula (LigaCuentaPorCedula): cédula ficticia en las dos.
        $cirujano->forceFill(['professional_id' => 'FICT-PR-1'])->save();
        $ficha = Surgeon::forceCreate(['name' => 'Dr. Ficticio PR', 'branch_id' => $a, 'active' => true, 'professional_id' => 'FICT-PR-1', 'user_id' => $cirujano->id]);
        $this->assertSame($cirujano->id, (int) $ficha->user_id, 'Precondición: la ficha quedó ligada a la cuenta del cirujano.');
        $deEquipo = $this->surgery($this->study($a, null), $ficha->id);
        $this->actingAs($cirujano)->from('/agenda-qx')
            ->post("/agenda-qx/surgeries/{$deEquipo->id}/times", ['mark' => 'entered_room'])->assertRedirect('/agenda-qx');
        $this->assertNotNull($deEquipo->fresh()->entered_room_at);

        // Enfermería quirúrgica y admisión de la MISMA unidad: no están limitadas a asignados.
        $this->actingAs($this->user('enfermera-quirurgica', UserRole::ENFERMERIA, $a))->from('/agenda-qx')
            ->post("/agenda-qx/surgeries/{$surgery->id}/times", ['mark' => 'anesthesia'])->assertRedirect('/agenda-qx');
        $this->assertNotNull($surgery->fresh()->anesthesia_start);

        $porConfirmar = $this->surgery($this->study($a, $tratante->id));
        $porConfirmar->update(['status' => 'por_confirmar']);
        $this->actingAs($this->user('admision', UserRole::RECEPCION, $a))->from('/agenda-qx')
            ->post("/agenda-qx/surgeries/{$porConfirmar->id}/confirm", ['fasting_confirmed' => true, 'patient_arrived' => true])
            ->assertRedirect('/agenda-qx')->assertSessionHasNoErrors();
        $this->assertNotNull($porConfirmar->fresh()->confirmed_at);

        // El administrador ve todas las unidades.
        $this->actingAs($this->user('admin', UserRole::ADMIN, $this->branch()))->from('/agenda-qx')
            ->post("/agenda-qx/surgeries/{$surgery->id}/status", ['status' => 'finalizada'])->assertRedirect('/agenda-qx');
        $this->assertSame('finalizada', $surgery->fresh()->status);
    }

    // ── Reprogramar ──────────────────────────────────────────────────────────────────────────

    /** Cirugía confirmada en su quirófano, a dos días, lista para moverse. */
    private function cirugiaReprogramable(int $branchId): Surgery
    {
        $sala = OperatingRoom::create(['name' => 'Quirófano PR '.(++self::$seq), 'branch_id' => $branchId, 'active' => true]);

        return Surgery::forceCreate([
            'study_id' => $this->study($branchId, $this->medico($branchId)->id)->id, 'branch_id' => $branchId,
            'patient_id' => $this->patient()->id, 'operating_room_id' => $sala->id,
            'scheduled_start' => now()->addDays(2)->setTime(9, 0), 'scheduled_end' => now()->addDays(2)->setTime(11, 0),
            'status' => 'confirmada', 'confirmed_at' => now(), 'fasting_confirmed' => true,
        ]);
    }

    private function nuevaFecha(Surgery $surgery): array
    {
        return [
            'scheduled_start' => now()->addDays(5)->setTime(9, 0)->toDateTimeString(),
            'scheduled_end' => now()->addDays(5)->setTime(11, 0)->toDateTimeString(),
            'operating_room_id' => $surgery->operating_room_id, 'motivo' => 'Motivo ficticio',
        ];
    }

    public function test_reprogramar_desde_otra_unidad_no_mueve_la_cirugia(): void
    {
        $surgery = $this->cirugiaReprogramable($this->branch());
        $otra = $this->branch();

        foreach ([['admision', UserRole::RECEPCION], ['enfermera-quirurgica', UserRole::ENFERMERIA]] as [$perfil, $rol]) {
            $quien = $this->user($perfil, $rol, $otra);
            $this->assertTrue($quien->fresh()->can('ver-agenda-qx'));
            $this->actingAs($quien)->put("/agenda-qx/surgeries/{$surgery->id}/reprogramar", $this->nuevaFecha($surgery))->assertForbidden();
        }

        $surgery->refresh();
        $this->assertSame('confirmada', $surgery->status);
        $this->assertNotNull($surgery->confirmed_at, 'No se tumban las confirmaciones.');
        $this->assertSame(9, $surgery->scheduled_start->hour);
        $this->assertTrue($surgery->scheduled_start->isSameDay(now()->addDays(2)));
    }

    public function test_reprogramar_sigue_para_la_unidad_y_el_administrador(): void
    {
        $a = $this->branch();
        $deAdmision = $this->cirugiaReprogramable($a);
        $delAdmin = $this->cirugiaReprogramable($a);

        $this->actingAs($this->user('admision', UserRole::RECEPCION, $a))->from('/agenda-qx')
            ->put("/agenda-qx/surgeries/{$deAdmision->id}/reprogramar", $this->nuevaFecha($deAdmision))
            ->assertRedirect('/agenda-qx')->assertSessionHasNoErrors();
        $this->assertTrue($deAdmision->fresh()->scheduled_start->isSameDay(now()->addDays(5)));

        $this->actingAs($this->user('admin', UserRole::ADMIN, $this->branch()))->from('/agenda-qx')
            ->put("/agenda-qx/surgeries/{$delAdmin->id}/reprogramar", $this->nuevaFecha($delAdmin))
            ->assertRedirect('/agenda-qx')->assertSessionHasNoErrors();
        $this->assertSame('por_confirmar', $delAdmin->fresh()->status);
    }

    public function test_programar_solo_en_la_unidad_propia_salvo_quien_ve_todas(): void
    {
        $a = $this->branch();
        $b = $this->branch();
        $servicio = StudyType::factory()->create(['name' => 'Servicio quirúrgico ficticio', 'is_qx' => true]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular PRQ', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $programar = function (User $quien, int $unidad, int $hora) use ($servicio, $payerId) {
            $sala = OperatingRoom::create(['name' => 'Quirófano PRQ '.(++self::$seq), 'branch_id' => $unidad, 'active' => true]);

            return $this->actingAs($quien)->from('/agenda-qx')->post('/agenda-qx/surgeries', [
                'patient_id' => $this->patient()->id, 'branch_id' => $unidad, 'study_type_id' => $servicio->id,
                'payer_id' => $payerId, 'operating_room_id' => $sala->id,
                'scheduled_start' => now()->addDay()->setTime($hora, 0)->toDateTimeString(),
                'scheduled_end' => now()->addDay()->setTime($hora + 1, 0)->toDateTimeString(),
            ]);
        };
        $admision = $this->user('admision', UserRole::RECEPCION, $a);

        $programar($admision, $b, 9)->assertRedirect('/agenda-qx')->assertSessionHasErrors('branch_id');
        $this->assertSame(0, Surgery::count(), 'No nace una cirugía en la unidad ajena.');

        $programar($admision, $a, 9)->assertRedirect('/agenda-qx')->assertSessionHasNoErrors();
        $programar($this->user('admin', UserRole::ADMIN, $a), $b, 11)->assertRedirect('/agenda-qx')->assertSessionHasNoErrors();
        $this->assertSame(1, Surgery::where('branch_id', $b)->count());
        $this->assertSame(1, Surgery::where('branch_id', $a)->count());
    }

    // ── H3: borrar un adjunto del expediente ligado a un procedimiento ───────────────────────

    /** Ningún perfil sembrado salvo el administrador borra; la clínica lo concede por usuario. */
    private function conEliminar(User $user): User
    {
        UserViewOverride::create(['user_id' => $user->id, 'view_key' => 'accion.eliminar', 'capability' => 'ver', 'enabled' => true]);
        $this->assertTrue($user->fresh()->can('eliminar'));

        return $user->fresh();
    }

    private function adjunto(Study $study, bool $delProcedimiento = true): ClinicalFile
    {
        $path = 'expedientes/'.$study->patient_id.'/ficticio-'.(++self::$seq).'.pdf';
        Storage::disk((string) config('filesystems.uploads_disk', 'local'))->put($path, '%PDF-ficticio');

        return ClinicalFile::forceCreate([
            'patient_id' => $study->patient_id, 'study_id' => $delProcedimiento ? $study->id : null,
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Adjunto ficticio',
            'file_path' => $path, 'mime' => 'application/pdf', 'size' => 13,
        ]);
    }

    public function test_borrar_adjunto_respeta_la_unidad_y_la_asignacion_del_procedimiento(): void
    {
        $a = $this->branch();
        $study = $this->study($a, $this->medico($a)->id);
        $file = $this->adjunto($study);

        $admisionOtraUnidad = $this->conEliminar($this->user('admision', UserRole::RECEPCION, $this->branch()));
        $this->actingAs($admisionOtraUnidad)->deleteJson("/clinical-files/{$file->id}")->assertForbidden();

        $medicoNoAsignado = $this->conEliminar($this->medico($a));
        $this->actingAs($medicoNoAsignado)->deleteJson("/clinical-files/{$file->id}")->assertForbidden();

        $this->assertNotNull($file->fresh(), 'El adjunto sigue en el expediente.');
        $this->assertSame(0, AuditLog::where('action', 'CLINICAL_FILE_DELETE')->count(), 'Un intento negado no deja borrado en la bitácora.');
    }

    public function test_borrar_adjunto_sigue_para_la_unidad_y_el_administrador(): void
    {
        $a = $this->branch();
        $study = $this->study($a, $this->medico($a)->id);
        $deLaUnidad = $this->adjunto($study);
        $otro = $this->adjunto($study);

        $this->actingAs($this->conEliminar($this->user('admision', UserRole::RECEPCION, $a)))
            ->deleteJson("/clinical-files/{$deLaUnidad->id}")->assertOk();
        $this->assertNull($deLaUnidad->fresh());

        $this->actingAs($this->user('admin', UserRole::ADMIN, $this->branch()))
            ->deleteJson("/clinical-files/{$otro->id}")->assertOk();
        $this->assertNull($otro->fresh());
    }

    // ── H4(a): el adjunto del expediente no se cuelga del procedimiento de otro paciente ────

    public function test_adjunto_del_expediente_no_se_liga_al_procedimiento_de_otro_paciente(): void
    {
        $b = $this->branch();
        $admin = $this->user('admin', UserRole::ADMIN, $b);
        $propio = $this->study($b, null);
        $deOtro = $this->study($b, null);
        $pdf = fn () => UploadedFile::fake()->create('ficticio.pdf', 5, 'application/pdf');

        $this->actingAs($admin)->from('/x')->post("/patients/{$propio->patient_id}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Adjunto ficticio',
            'study_id' => $deOtro->id, 'file' => $pdf(),
        ])->assertRedirect('/x')->assertSessionHasErrors('study_id');
        $this->assertSame(0, ClinicalFile::count());

        $this->actingAs($admin)->from('/x')->post("/patients/{$propio->patient_id}/files", [
            'kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Adjunto ficticio',
            'study_id' => $propio->id, 'file' => $pdf(),
        ])->assertRedirect('/x')->assertSessionHasNoErrors();
        $this->assertSame($propio->id, ClinicalFile::sole()->study_id);
    }

    // ── H4(b): el Residente IA solo manda al proveedor lo que quien pregunta puede ver ─────────

    /** Prompt que el Residente le mandaría al proveedor (el proveedor se sustituye aquí). */
    private function promptDelResidente(User $user, Study $abierto): string
    {
        AiWallet::forceCreate(['branch_id' => null, 'balance' => 1000, 'grace_limit' => 0]);
        $provider = AiProvider::firstOrCreate(['slug' => 'google'], ['name' => 'Google (Gemini)']);
        AiModel::firstOrCreate(['slug' => AiFeature::RESIDENTE_CHAT->defaultModelSlug()], [
            'ai_provider_id' => $provider->id, 'model_string' => 'modelo-ficticio', 'display_name' => 'Modelo ficticio',
            'credits_per_1k_input' => 1, 'credits_per_1k_output' => 1,
        ]);

        $prompt = null;
        $this->mock(GeminiClient::class, function ($mock) use (&$prompt) {
            $mock->shouldReceive('generateContent')->once()->andReturnUsing(function (string $modelString, array $parts) use (&$prompt) {
                $prompt = $parts[0]['text'];

                return ['text' => 'Respuesta ficticia', 'input_tokens' => 1, 'output_tokens' => 1, 'response_ms' => 1, 'raw' => []];
            });
        });

        // Clínica con el Residente encendido en Configuración (apagado, la ruta da 404: ResidenteInterruptorTest).
        Setting::set('residente_ia_enabled', true);
        $this->actingAs($user)->postJson('/interpretations/resident-chat', [
            'study_id' => $abierto->id, 'message' => '¿Qué procedimientos previos tiene?',
        ])->assertOk();

        return (string) $prompt;
    }

    public function test_residente_ia_manda_solo_los_procedimientos_que_el_medico_ve(): void
    {
        $a = $this->branch();
        $medico = $this->medico($a);
        $paciente = $this->patient();
        $abierto = $this->study($a, $medico->id, $paciente);
        $deOtroMedico = $this->study($a, $this->medico($a)->id, $paciente);
        $deOtraUnidad = $this->study($this->branch(), $medico->id, $paciente);

        $prompt = $this->promptDelResidente($medico, $abierto);

        $this->assertStringContainsString("Folio #{$abierto->id} [ESTE ES EL PROCEDIMIENTO ABIERTO AHORA]", $prompt);
        $this->assertStringNotContainsString("Folio #{$deOtroMedico->id} ·", $prompt, 'No viaja el procedimiento de otro médico.');
        $this->assertStringNotContainsString("Folio #{$deOtraUnidad->id} ·", $prompt, 'Ni el de otra unidad.');
    }

    public function test_residente_ia_al_administrador_le_manda_todo_el_historico(): void
    {
        $a = $this->branch();
        $paciente = $this->patient();
        $abierto = $this->study($a, $this->medico($a)->id, $paciente);
        $otro = $this->study($this->branch(), null, $paciente);

        $prompt = $this->promptDelResidente($this->user('admin', UserRole::ADMIN, $a), $abierto);

        $this->assertStringContainsString("Folio #{$abierto->id} [ESTE ES EL PROCEDIMIENTO ABIERTO AHORA]", $prompt);
        $this->assertStringContainsString("Folio #{$otro->id} ·", $prompt);
    }

    // ── Candados que no tenían prueba ─────────────────────────────────────────────────────────

    public function test_medico_no_asignado_no_sube_fotos_ni_dicta_informe_de_aseguradora(): void
    {
        $a = $this->branch();
        $tratante = $this->medico($a);
        $study = $this->study($a, $tratante->id);
        $ajeno = $this->medico($a);
        AiWallet::forceCreate(['branch_id' => null, 'balance' => 1000, 'grace_limit' => 0]);

        // ClinicalPhotoController::store
        $this->actingAs($ajeno)->post("/studies/{$study->id}/photos", [
            'category' => 'pre_qx', 'file' => UploadedFile::fake()->image('ficticia.jpg', 8, 8),
        ])->assertForbidden();
        $this->assertSame(0, ClinicalPhoto::count());

        // InsuranceReportController::dictate (antes de tocar al proveedor de IA)
        $this->actingAs($ajeno)->post("/interpretations/{$study->id}/aseguradoras/dictate", [
            'aseguradora_key' => 'AXA', 'audio' => UploadedFile::fake()->create('dictado.webm', 4, 'audio/webm'),
        ])->assertForbidden();
        $this->assertSame(0, AiUsageLog::count());

        // El tratante sí sube la foto.
        $this->actingAs($tratante)->from('/interpretations')->post("/studies/{$study->id}/photos", [
            'category' => 'pre_qx', 'file' => UploadedFile::fake()->image('ficticia.jpg', 8, 8),
        ])->assertRedirect('/interpretations')->assertSessionHasNoErrors();
        $this->assertSame(1, ClinicalPhoto::where('study_id', $study->id)->count());
    }
}
