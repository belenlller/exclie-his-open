<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Services\GeminiClient;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiWallet;
use App\Models\AuditLog;
use App\Models\ClinicalPhoto;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgery;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\ViewAccess;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * El servidor exige lo que la pantalla ya exige (6-dic-2026). Tres rutas respondían a cualquier sesión
 * que pasara el permiso general aunque la pantalla no le mostrara la pestaña o la unidad:
 *  - fotos clínicas: la pestaña de su `purpose` («Fotografías» o «Antes / Después»);
 *  - chat del Residente IA: el interruptor de Configuración y la pestaña «Residente»;
 *  - Reportes y Bitácora de quirófano: la unidad propia, salvo quien ve todas.
 * Cada candado con su caso negativo y el positivo de quien hoy lo usa. Datos ficticios.
 */
class ServidorExigeLaPantallaTest extends TestCase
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
        Setting::set('expediente_qx_enabled', true);
        ViewAccess::flush();
    }

    private function branch(): int
    {
        return DB::table('branches')->insertGetId(['name' => 'Unidad SP '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $perfil, UserRole $rol, int $branchId): User
    {
        return User::forceCreate([
            'name' => 'Usuario SP '.(++self::$seq), 'email' => 'sp-'.self::$seq.'@test.local', 'password' => bcrypt('x'),
            'role' => $rol, 'branch_id' => $branchId, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', $perfil)->value('id'),
        ]);
    }

    /** Apaga una pestaña para ESE usuario (ajuste por usuario de Configuración → Accesos). */
    private function sinPestana(User $user, string $llave): void
    {
        UserViewOverride::create(['user_id' => $user->id, 'view_key' => $llave, 'capability' => 'ver', 'enabled' => false]);
        ViewAccess::flush();
    }

    private function study(int $branchId, ?int $radiologistId): Study
    {
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular SP'.(++self::$seq), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Prueba'.self::$seq,
            'gender' => 'F', 'birth_date' => '1990-01-01', 'municipality' => 'Municipio de prueba', 'phone_primary' => '5500000000',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => StudyStatus::EN_PROCESO, 'radiologist_id' => $radiologistId,
        ]);
    }

    private function foto(Study $study, string $purpose): ClinicalPhoto
    {
        $path = "photos/{$study->id}/".$purpose.'-'.(++self::$seq).'.png';
        Storage::disk(config('filesystems.uploads_disk'))->put($path, UploadedFile::fake()->image('f.png')->getContent());

        return ClinicalPhoto::forceCreate([
            'study_id' => $study->id, 'patient_id' => $study->patient_id, 'category' => 'pre_qx', 'purpose' => $purpose,
            'path' => $path, 'original_name' => 'f.png', 'mime' => 'image/png', 'size' => 10, 'captured_at' => now(),
        ]);
    }

    // ── Fotos clínicas: la pestaña de su `purpose` ────────────────────────────────────────────

    public function test_fotos_sin_antes_despues_no_ve_ni_toca_el_set_comparativo(): void
    {
        $a = $this->branch();
        $medico = $this->user('medico', UserRole::MEDICO, $a);
        $study = $this->study($a, $medico->id);
        $comparativa = $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA);
        $expediente = $this->foto($study, ClinicalPhoto::PURPOSE_EXPEDIENTE);
        $this->sinPestana($medico, 'proc.antes_despues');

        $this->actingAs($medico)->getJson("/studies/{$study->id}/photos?purpose=comparativa")->assertNotFound();
        $this->actingAs($medico)->get("/photos/{$comparativa->id}/file")->assertNotFound();
        // Borrar pide `can:eliminar` (el médico no lo tiene: 403 de la ruta). Quien sí borra, sin la pestaña: 404.
        $this->actingAs($medico)->deleteJson("/photos/{$comparativa->id}")->assertForbidden();
        // (El administrador ve todo sin importar los ajustes por usuario: no sirve para esta prueba.)
        $borra = $this->user('medico', UserRole::MEDICO, $a);
        UserViewOverride::create(['user_id' => $borra->id, 'view_key' => 'accion.eliminar', 'capability' => 'ver', 'enabled' => true]);
        $study->forceFill(['radiologist_id' => $borra->id])->save();
        $this->sinPestana($borra, 'proc.antes_despues');
        $this->assertTrue($borra->can('eliminar'), 'Precondición: este usuario sí borra.');
        $this->actingAs($borra)->deleteJson("/photos/{$comparativa->id}")->assertNotFound();
        $study->forceFill(['radiologist_id' => $medico->id])->save();
        $this->actingAs($medico)->post("/studies/{$study->id}/photos", [
            'category' => 'pre_qx', 'purpose' => ClinicalPhoto::PURPOSE_COMPARATIVA,
            'file' => UploadedFile::fake()->image('nueva.png'),
        ])->assertNotFound();
        $this->assertSame(2, ClinicalPhoto::count());
        $this->assertFalse(AuditLog::where('action', 'CLINICAL_PHOTO_VIEW')->exists(), 'Un intento negado no es una consulta.');

        // La galería documental, que sí tiene, sigue igual.
        $this->actingAs($medico)->getJson("/studies/{$study->id}/photos")->assertOk()->assertJsonCount(1, 'photos');
        $this->actingAs($medico)->get("/photos/{$expediente->id}/file")->assertOk();
    }

    public function test_fotos_sin_fotografias_no_ve_la_galeria_y_sin_ninguna_la_ruta_no_existe(): void
    {
        $a = $this->branch();
        $medico = $this->user('medico', UserRole::MEDICO, $a);
        $study = $this->study($a, $medico->id);
        $expediente = $this->foto($study, ClinicalPhoto::PURPOSE_EXPEDIENTE);
        $this->sinPestana($medico, 'proc.fotografias');

        $this->actingAs($medico)->getJson("/studies/{$study->id}/photos")->assertNotFound();
        $this->actingAs($medico)->get("/photos/{$expediente->id}/file")->assertNotFound();
        $this->actingAs($medico)->getJson("/studies/{$study->id}/photos?purpose=comparativa")->assertOk();

        $this->sinPestana($medico, 'proc.antes_despues');
        $this->actingAs($medico)->getJson("/studies/{$study->id}/photos?purpose=comparativa")->assertNotFound();
    }

    public function test_fotos_quien_tiene_las_dos_pestanas_sigue_igual(): void
    {
        $a = $this->branch();
        $medico = $this->user('medico', UserRole::MEDICO, $a);
        $study = $this->study($a, $medico->id);
        $comparativa = $this->foto($study, ClinicalPhoto::PURPOSE_COMPARATIVA);
        $this->assertTrue(ViewAccess::allows($medico, 'proc.fotografias') && ViewAccess::allows($medico, 'proc.antes_despues'),
            'Precondición: el perfil Médico especialista trae las dos pestañas.');

        $this->actingAs($medico)->getJson("/studies/{$study->id}/photos?purpose=comparativa")->assertOk()->assertJsonCount(1, 'photos');
        $this->actingAs($medico)->get("/photos/{$comparativa->id}/file")->assertOk();
        $this->actingAs($medico)->from('/interpretations')->post("/studies/{$study->id}/photos", [
            'category' => 'pre_qx', 'purpose' => ClinicalPhoto::PURPOSE_COMPARATIVA, 'file' => UploadedFile::fake()->image('nueva.png'),
        ])->assertRedirect('/interpretations')->assertSessionHasNoErrors();
        $this->assertSame(2, ClinicalPhoto::where('purpose', ClinicalPhoto::PURPOSE_COMPARATIVA)->count());

        // Quien borra y tiene la pestaña, borra.
        $admin = $this->user('admin', UserRole::ADMIN, $a);
        $this->actingAs($admin)->from('/interpretations')->delete("/photos/{$comparativa->id}")->assertRedirect('/interpretations');
        $this->assertNull(ClinicalPhoto::find($comparativa->id));
    }

    // ── Residente IA: interruptor de Configuración y pestaña ──────────────────────────────────

    private function preparaResidente(): void
    {
        AiWallet::forceCreate(['branch_id' => null, 'balance' => 1000, 'grace_limit' => 0]);
        $provider = AiProvider::firstOrCreate(['slug' => 'google'], ['name' => 'Google (Gemini)']);
        AiModel::firstOrCreate(['slug' => AiFeature::RESIDENTE_CHAT->defaultModelSlug()], [
            'ai_provider_id' => $provider->id, 'model_string' => 'modelo-ficticio', 'display_name' => 'Modelo ficticio',
            'credits_per_1k_input' => 1, 'credits_per_1k_output' => 1,
        ]);
    }

    public function test_residente_con_el_interruptor_apagado_o_sin_ajuste_da_404_sin_llamar_a_la_ia(): void
    {
        $a = $this->branch();
        $medico = $this->user('medico', UserRole::MEDICO, $a);
        $study = $this->study($a, $medico->id);
        $this->preparaResidente();
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldNotReceive('generateContent'));

        // Sin el ajuste (así está una instalación que nunca lo tocó) y con el ajuste apagado.
        $this->actingAs($medico)->postJson('/interpretations/resident-chat', ['study_id' => $study->id, 'message' => '¿Antecedentes?'])->assertNotFound();
        Setting::set('residente_ia_enabled', false);
        $this->actingAs($medico)->postJson('/interpretations/resident-chat', ['study_id' => $study->id, 'message' => '¿Antecedentes?'])->assertNotFound();
        $this->assertFalse(ViewAccess::allows($medico, 'proc.residente'), 'Apagado, la pestaña tampoco se muestra.');
    }

    public function test_residente_sin_su_pestana_da_404_y_con_ella_responde(): void
    {
        $a = $this->branch();
        $medico = $this->user('medico', UserRole::MEDICO, $a);
        $study = $this->study($a, $medico->id);
        $this->preparaResidente();
        Setting::set('residente_ia_enabled', true);
        ViewAccess::flush();
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('generateContent')->once()
            ->andReturn(['text' => 'Respuesta ficticia', 'input_tokens' => 1, 'output_tokens' => 1, 'response_ms' => 1, 'raw' => []]));

        // El mismo médico, asignado al procedimiento: sin la pestaña, 404; con ella, responde.
        $this->sinPestana($medico, 'proc.residente');
        $this->actingAs($medico)->postJson('/interpretations/resident-chat', ['study_id' => $study->id, 'message' => '¿Antecedentes?'])->assertNotFound();
        UserViewOverride::where('user_id', $medico->id)->delete();
        ViewAccess::flush();

        $this->assertTrue(ViewAccess::allows($medico, 'proc.residente'), 'Precondición: encendido, el médico ve la pestaña.');
        $this->actingAs($medico)->postJson('/interpretations/resident-chat', ['study_id' => $study->id, 'message' => '¿Antecedentes?'])
            ->assertOk()->assertJsonPath('reply', 'Respuesta ficticia');
    }

    // ── Reportes y Bitácora de quirófano: la unidad propia ────────────────────────────────────

    /** Una cirugía de hoy en la unidad; la bitácora cuenta las que imprime. */
    private function cirugia(int $branchId): Surgery
    {
        $study = $this->study($branchId, null);

        return Surgery::forceCreate([
            'study_id' => $study->id, 'branch_id' => $branchId, 'patient_id' => $study->patient_id,
            'scheduled_start' => now()->startOfDay()->addHours(9), 'status' => 'confirmada',
        ]);
    }

    private function cirugiasImpresas(User $user, string $query = ''): string
    {
        AuditLog::where('action', 'SURGICAL_LOG_PRINT')->delete();
        $this->actingAs($user)->get('/agenda-qx/bitacora'.$query)->assertOk();

        return (string) AuditLog::where('action', 'SURGICAL_LOG_PRINT')->value('description');
    }

    private function unidadDelReporte(User $user, string $query = ''): mixed
    {
        $unidad = 'sin-respuesta';
        $this->actingAs($user)->get('/agenda-qx/reportes'.$query)->assertOk()
            ->assertInertia(function ($page) use (&$unidad) {
                $unidad = $page->toArray()['props']['filters']['branch_id'] ?? null;
            });

        return $unidad;
    }

    public function test_bitacora_y_reportes_no_salen_de_la_unidad_de_quien_no_ve_todas(): void
    {
        $a = $this->branch();
        $b = $this->branch();
        $this->cirugia($a);
        $this->cirugia($b);
        $this->cirugia($b);
        $medico = $this->user('medico', UserRole::MEDICO, $a);
        $this->assertFalse($medico->seesAllBranches(), 'Precondición: el médico no ve todas las unidades.');
        $this->assertTrue($medico->can('ver-agenda-qx'), 'Precondición: el médico abre AgendaQX.');

        $this->assertStringContainsString('(1 cirugías)', $this->cirugiasImpresas($medico, "?branch_id={$b}"));
        $this->assertSame($a, $this->unidadDelReporte($medico, "?branch_id={$b}"));
        // Sin pedir unidad, la suya, como antes.
        $this->assertStringContainsString('(1 cirugías)', $this->cirugiasImpresas($medico));
        $this->assertSame($a, $this->unidadDelReporte($medico));
    }

    public function test_bitacora_y_reportes_quien_ve_todas_sigue_eligiendo_unidad(): void
    {
        $a = $this->branch();
        $b = $this->branch();
        $this->cirugia($a);
        $this->cirugia($b);
        $this->cirugia($b);
        $admin = $this->user('admin', UserRole::ADMIN, $a);
        $this->assertTrue($admin->seesAllBranches(), 'Precondición: el administrador ve todas las unidades.');

        $this->assertStringContainsString('(2 cirugías)', $this->cirugiasImpresas($admin, "?branch_id={$b}"));
        $this->assertSame($b, $this->unidadDelReporte($admin, "?branch_id={$b}"));
        $this->assertStringContainsString('(3 cirugías)', $this->cirugiasImpresas($admin));
        $this->assertNull($this->unidadDelReporte($admin));
    }
}
