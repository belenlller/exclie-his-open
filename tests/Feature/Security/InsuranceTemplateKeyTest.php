<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\InsuranceReportService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Clave de aseguradora en los informes (revisión de seguridad 2026-11-25).
 *
 * La clave llegaba del cliente validada solo como `string` y se pegaba en rutas de archivo:
 * `{clave}.pdf` y `{clave}_fields.json` bajo la carpeta de plantillas (lectura) y
 * `generados/{clave}_...pdf` (escritura de python3). Con `../` se salía de la carpeta de
 * plantillas. Ahora la clave tiene que ser una de las plantillas que existen y, si no lo es,
 * no corre ningún proceso ni se guarda nada.
 */
class InsuranceTemplateKeyTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVES_MALAS = [
        '../insurance-templates/DEMO-ACROFORM',
        '../../storage/app/private/informes/generados/x',
        'DEMO-ACROFORM/../DEMO-ACROFORM',
        'NoExiste',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        // Plantillas ficticias: el repositorio no trae formatos de aseguradoras.
        config(['informes.templates_path' => base_path('tests/Fixtures/insurance-templates')]);
    }

    private function admin(Branch $branch): User
    {
        return User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $branch->id]);
    }

    public function test_generar_con_una_clave_que_no_es_plantilla_no_llega_a_python(): void
    {
        Process::fake();
        $branch = Branch::factory()->create();
        $study = Study::factory()->create(['branch_id' => $branch->id]);
        $admin = $this->admin($branch);

        foreach (self::CLAVES_MALAS as $clave) {
            $this->actingAs($admin)->postJson("/interpretations/{$study->id}/aseguradoras/generate", [
                'aseguradora_key' => $clave, 'fields' => ['Nombres' => 'Ficticia'],
            ])->assertStatus(422);
        }

        Process::assertNothingRan();
        $this->assertDatabaseCount('study_insurance_reports', 0);
    }

    public function test_dictar_con_una_clave_que_no_es_plantilla_no_llega_a_la_ia(): void
    {
        Process::fake();
        $branch = Branch::factory()->create();
        $study = Study::factory()->create(['branch_id' => $branch->id]);
        $admin = $this->admin($branch);

        // La ruta pide saldo de IA (`ai.balance`): se prueba el servicio directo, que es donde
        // vive la validación y por donde pasa la ruta.
        $service = app(InsuranceReportService::class);
        foreach (self::CLAVES_MALAS as $clave) {
            try {
                $service->dictateFields('audio-ficticio', 'audio/webm', $clave, $study, $admin->id, $branch->id);
                $this->fail("la clave {$clave} debió rechazarse");
            } catch (AiProviderException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }

        Process::assertNothingRan();
        $this->assertDatabaseCount('ai_usage_logs', 0);
    }

    public function test_el_servicio_conoce_las_plantillas_instaladas(): void
    {
        $service = app(InsuranceReportService::class);
        $claves = array_column($service->availableTemplates(), 'key');
        $this->assertContains('DEMO-ACROFORM', $claves);

        $service->assertTemplateKey('DEMO-ACROFORM'); // no lanza

        $this->expectException(AiProviderException::class);
        $this->expectExceptionCode(422);
        $service->fillPdf('../insurance-templates/DEMO-ACROFORM', [], 1);
    }
}
