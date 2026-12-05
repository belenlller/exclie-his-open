<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AnesthesiaRecord;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClinicalFile;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\Surgery;
use App\Models\User;
use App\Support\ViewAccess;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * CHECKLIST PREOPERATORIO: UN DOCUMENTO PUEDE CUMPLIR UN REQUISITO (recorrido del 30-nov-2026).
 *
 * La clínica subió los resultados en «Documentos del procedimiento (PDF)» y el checklist los
 * seguía marcando faltantes: solo contaba un resultado cargado en una solicitud de laboratorio.
 * Tampoco la valoración preanestésica que subieron en PDF. Ahora quien sube el documento dice
 * qué requisito cumple (nunca se adivina por el título) y el checklist lo muestra «por
 * documento». Perfiles sembrados reales (`AccessProfileSeeder`); datos ficticios.
 */
class ChecklistPreoperatorioPorDocumentoTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $payer;

    private User $medico;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
        ViewAccess::flush();

        $this->seed(AccessProfileSeeder::class);
        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->payer = Payer::factory()->create(['name' => 'Particular']);
        $this->medico = $this->conPerfil('medico', UserRole::MEDICO);
        $this->recepcion = $this->conPerfil('admision', UserRole::RECEPCION);
    }

    private function conPerfil(string $slug, UserRole $rol): User
    {
        return User::factory()->create([
            'role' => $rol, 'branch_id' => $this->branch->id, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', $slug)->firstOrFail()->id,
        ]);
    }

    /** Cirugía de hoy que ya pasó recepción, a nombre del médico. */
    private function procedimiento(?Patient $patient = null): Study
    {
        $patient ??= Patient::factory()->create();
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => now(), 'status' => StudyStatus::EN_PROCESO, 'radiologist_id' => $this->medico->id,
        ]);
        Surgery::create([
            'study_id' => $study->id, 'patient_id' => $patient->id, 'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id, 'scheduled_start' => now(), 'scheduled_end' => now()->addHours(2),
            'status' => 'confirmada',
        ]);

        return $study;
    }

    private function subir(User $quien, Study $study, array $datos = [], ?int $pacienteId = null): TestResponse
    {
        return $this->actingAs($quien)->post('/patients/'.($pacienteId ?? $study->patient_id).'/files', array_merge([
            'title' => 'Resultados externos', 'kind' => 'laboratorio', 'study_id' => $study->id,
            'file' => UploadedFile::fake()->create('resultado.pdf', 20, 'application/pdf'),
        ], $datos));
    }

    /** El checklist que la bandeja de Procedimientos manda para ese procedimiento, por clave. */
    private function checklistEnProcedimientos(User $quien, Study $study): array
    {
        $lista = null;
        $this->actingAs($quien)->get('/procedimientos')->assertOk()
            ->assertInertia(function ($page) use (&$lista, $study) {
                $lista = collect($page->toArray()['props']['studies'])->firstWhere('id', $study->id)['preop_checklist'] ?? null;
            });
        $this->assertIsArray($lista, 'La bandeja no trae el checklist preoperatorio del procedimiento.');

        return collect($lista)->keyBy('key')->all();
    }

    public function test_un_pdf_marcado_con_sus_estudios_los_cumple_por_documento(): void
    {
        $study = $this->procedimiento();
        $antes = $this->checklistEnProcedimientos($this->medico, $study);
        $this->assertFalse($antes['bh']['ok']);

        $this->subir($this->medico, $study, ['preop_requirements' => ['bh', 'qs']])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertStringContainsString('Cuenta en el checklist preoperatorio como: Biometría hemática completa, Química sanguínea.', session('success'));

        $file = ClinicalFile::sole();
        $this->assertSame(['bh', 'qs'], $file->preop_requirements);
        $this->assertSame($study->id, $file->study_id);

        $despues = $this->checklistEnProcedimientos($this->medico, $study);
        $this->assertTrue($despues['bh']['ok']);
        $this->assertSame('documento', $despues['bh']['via']);
        $this->assertSame($file->id, $despues['bh']['documento']['id']);
        $this->assertSame('documento', $despues['qs']['via']);
        $this->assertFalse($despues['tiempos']['ok'], 'Un requisito que no se marcó no se da por cumplido.');
        $this->assertFalse($despues['ego']['ok']);

        // El impreso de laboratorios dice lo mismo que la pantalla.
        $this->actingAs($this->medico)->get("/studies/{$study->id}/print/laboratorios")->assertOk()
            ->assertSee('Biometría hemática completa (por documento)')
            ->assertDontSee('Tiempos de coagulación (TP/TTPa/INR) (por documento)');

        // Quién marcó cada requisito y con qué documento.
        $asientos = AuditLog::where('action', 'PREOP_REQUIREMENT_BY_DOCUMENT')->orderBy('id')->get();
        $this->assertSame(['bh', 'qs'], $asientos->pluck('new_values.requisito')->all());
        foreach ($asientos as $a) {
            $this->assertSame($this->medico->id, $a->user_id);
            $this->assertSame($study->id, $a->study_id);
            $this->assertSame(ClinicalFile::class, $a->model_type);
            $this->assertSame($file->id, $a->model_id);
        }
    }

    public function test_la_solicitud_de_laboratorio_sigue_contando_y_gana_sobre_el_documento(): void
    {
        $study = $this->procedimiento();
        $orden = LabOrder::forceCreate(['study_id' => $study->id, 'patient_id' => $study->patient_id, 'ordered_by' => $this->medico->id, 'status' => 'parcial']);
        LabOrderItem::forceCreate(['lab_order_id' => $orden->id, 'test_key' => 'tiempos', 'test_name' => 'Tiempos', 'status' => 'cargado']);
        $this->subir($this->medico, $study, ['preop_requirements' => ['tiempos']])->assertSessionHasNoErrors();

        $lista = $this->checklistEnProcedimientos($this->medico, $study);
        $this->assertTrue($lista['tiempos']['ok']);
        $this->assertSame('solicitud', $lista['tiempos']['via']);
    }

    public function test_no_se_adivina_por_el_titulo(): void
    {
        $study = $this->procedimiento();
        $this->subir($this->medico, $study, ['title' => 'Valoración preanestésica', 'kind' => 'laboratorio'])->assertSessionHasNoErrors();

        $lista = $this->checklistEnProcedimientos($this->medico, $study);
        $this->assertFalse($lista['valoracion_preanestesica']['ok'], 'Sin marcarlo, el título no cumple el requisito.');
        $this->assertNull(ClinicalFile::sole()->preop_requirements);
        $this->assertSame(0, AuditLog::where('action', 'PREOP_REQUIREMENT_BY_DOCUMENT')->count());
    }

    public function test_valoracion_preanestesica_por_anestesia_o_por_documento(): void
    {
        // Vía anestesia, formato estructurado: el plan anestésico capturado (antes Procedimientos
        // solo miraba el texto libre y la marcaba faltante).
        $conPlan = $this->procedimiento();
        AnesthesiaRecord::create(['study_id' => $conPlan->id, 'pre_eval' => ['plan' => 'Anestesia general balanceada']]);
        // Vía anestesia, texto libre.
        $conTexto = $this->procedimiento();
        AnesthesiaRecord::create(['study_id' => $conTexto->id, 'pre_assessment' => 'Paciente apta, ASA I']);
        // Registro de anestesia sin valoración (solo el ASA que viene de la agenda): no cuenta.
        $soloAsa = $this->procedimiento();
        AnesthesiaRecord::create(['study_id' => $soloAsa->id, 'asa' => 'I']);
        // Vía documento.
        $conDocumento = $this->procedimiento();
        $this->subir($this->medico, $conDocumento, ['title' => 'Valoración preanestésica externa', 'kind' => 'otro', 'preop_requirements' => ['valoracion_preanestesica']])
            ->assertSessionHasNoErrors();

        $this->assertSame('anestesia', $this->checklistEnProcedimientos($this->medico, $conPlan)['valoracion_preanestesica']['via']);
        $this->assertSame('anestesia', $this->checklistEnProcedimientos($this->medico, $conTexto)['valoracion_preanestesica']['via']);
        $this->assertFalse($this->checklistEnProcedimientos($this->medico, $soloAsa)['valoracion_preanestesica']['ok']);
        $porDoc = $this->checklistEnProcedimientos($this->medico, $conDocumento)['valoracion_preanestesica'];
        $this->assertTrue($porDoc['ok']);
        $this->assertSame('documento', $porDoc['via']);
    }

    public function test_consentimiento_y_ayuno_no_se_cumplen_con_documento(): void
    {
        $study = $this->procedimiento();
        foreach (['consentimiento', 'ayuno'] as $requisito) {
            $this->subir($this->medico, $study, ['preop_requirements' => [$requisito]])
                ->assertSessionHasErrors('preop_requirements.0');
        }
        $this->assertSame(0, ClinicalFile::count());
        $lista = $this->checklistEnProcedimientos($this->medico, $study);
        $this->assertFalse($lista['consentimiento']['ok']);
        $this->assertFalse($lista['ayuno']['ok']);
    }

    public function test_no_se_cuelga_de_un_procedimiento_de_otro_paciente(): void
    {
        $study = $this->procedimiento();
        $otroPaciente = Patient::factory()->create();
        // El médico también lleva un procedimiento del otro paciente: sin eso PatientPolicy::write
        // lo frena antes (403) y aquí se prueba el candado de `study_id`.
        $this->procedimiento($otroPaciente);

        $this->subir($this->medico, $study, ['preop_requirements' => ['bh']], $otroPaciente->id)
            ->assertSessionHasErrors('study_id');
        $this->subir($this->medico, $study, [], $otroPaciente->id)->assertSessionHasErrors('study_id');
        $this->assertSame(0, ClinicalFile::count());
    }

    public function test_un_medico_no_asignado_no_marca_requisitos_de_ese_procedimiento(): void
    {
        $study = $this->procedimiento();
        $ajeno = $this->conPerfil('medico', UserRole::MEDICO);

        $this->subir($ajeno, $study, ['preop_requirements' => ['bh']])->assertForbidden();
        $this->assertSame(0, ClinicalFile::count());
    }

    public function test_un_documento_de_otro_procedimiento_del_mismo_paciente_no_cuenta(): void
    {
        $primero = $this->procedimiento();
        $segundo = $this->procedimiento($primero->patient);
        $this->subir($this->medico, $primero, ['preop_requirements' => ['ego']])->assertSessionHasNoErrors();

        $this->assertTrue($this->checklistEnProcedimientos($this->medico, $primero)['ego']['ok']);
        $this->assertFalse($this->checklistEnProcedimientos($this->medico, $segundo)['ego']['ok']);
    }

    public function test_en_la_lista_de_trabajo_recepcion_lo_marca_y_ve_la_misma_regla(): void
    {
        $study = $this->procedimiento();
        $this->subir($this->recepcion, $study, ['preop_requirements' => ['ego', 'valoracion_preanestesica']])
            ->assertSessionHasNoErrors()->assertRedirect();

        $lista = null;
        $this->actingAs($this->recepcion)->get('/main')->assertOk()
            ->assertInertia(function ($page) use (&$lista, $study) {
                $props = $page->toArray()['props'];
                $this->assertArrayHasKey('valoracion_preanestesica', $props['preopDocRequirements']);
                $lista = collect(collect($props['studies'])->firstWhere('id', $study->id)['preop_checklist'])->keyBy('key');
            });
        $this->assertSame('documento', $lista['ego']['via']);
        $this->assertSame('documento', $lista['valoracion_preanestesica']['via']);
        $this->assertFalse($lista['bh']['ok']);
    }
}
