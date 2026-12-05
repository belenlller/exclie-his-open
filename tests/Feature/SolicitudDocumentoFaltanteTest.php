<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CredentialRequest;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 05-nov-2026: la solicitud #4 trajo quince documentos pero no la fotografía. Sin fotografía no se
 * aprueba, sin aprobar no hay cuenta, y la clínica no tenía cómo agregarla: el médico no podía
 * entrar. Ahora la clínica sube lo que falta desde la solicitud pendiente, y queda en la bitácora.
 */
class SolicitudDocumentoFaltanteTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);

        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    /** Una solicitud de médico con todo menos la fotografía. */
    private function solicitudSinFoto(): CredentialRequest
    {
        $this->post('/registro/medico', [
            'name' => 'Beta Prueba Medico',
            'email' => 'beta.medico@ejemplo.test',
            'specialty' => 'Cirugía plástica',
            'cedula_federal' => '1234567',
            'acepta_aviso' => '1',
            'documentos' => [
                ['type' => 'titulo_medicina', 'side' => 'frente', 'file' => UploadedFile::fake()->create('titulo.pdf', 120, 'application/pdf')],
                ['type' => 'cedula_federal_profesional', 'side' => 'frente', 'file' => UploadedFile::fake()->image('cedula.jpg')],
                ['type' => 'identificacion', 'side' => 'frente', 'file' => UploadedFile::fake()->image('ine.jpg')],
            ],
        ])->assertSessionHasNoErrors();

        return CredentialRequest::firstOrFail();
    }

    public function test_la_clinica_sube_la_fotografia_que_falta_y_ya_se_puede_aprobar(): void
    {
        $solicitud = $this->solicitudSinFoto();
        $this->assertSame(['fotografia'], $solicitud->documentosFaltantes());

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/documentos", [
                'type' => 'fotografia',
                'side' => 'frente',
                'file' => UploadedFile::fake()->image('foto.jpg'),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Ya se puede aprobar'));

        $foto = $solicitud->documents()->where('type', 'fotografia')->first();
        $this->assertNotNull($foto, 'La fotografía no quedó en la solicitud.');
        $this->assertNull($foto->side, 'La fotografía no tiene lados: el «frente» del formulario no aplica.');
        Storage::disk('local')->assertExists($foto->file_path);
        $this->assertSame(4, $solicitud->documents()->count(), 'Agregar no debe tocar lo que subió la persona.');

        $constancia = AuditLog::where('action', 'CREDENTIAL_REQUEST_DOC_ADDED')->first();
        $this->assertNotNull($constancia, 'No quedó en la bitácora que el documento lo agregó la clínica.');
        $this->assertSame($this->admin->id, $constancia->user_id);

        // Y con eso ya se aprueba: expediente, cuenta y la fotografía en su ficha.
        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar")
            ->assertSessionHasNoErrors();

        $this->assertSame('aprobada', $solicitud->fresh()->status);
        $doctor = Doctor::firstOrFail();
        $this->assertTrue($doctor->documents()->where('name', 'Fotografía reciente')->exists());
        $this->assertNotNull(User::where('email', 'beta.medico@ejemplo.test')->first(), 'Aprobar no le creó su cuenta.');
    }

    public function test_el_lado_se_respeta_en_los_documentos_de_dos_caras(): void
    {
        $solicitud = $this->solicitudSinFoto();

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/documentos", [
                'type' => 'identificacion',
                'side' => 'reverso',
                'file' => UploadedFile::fake()->image('ine-reverso.jpg'),
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue($solicitud->documents()->where('type', 'identificacion')->where('side', 'reverso')->exists());
        $this->assertTrue($solicitud->documents()->where('type', 'identificacion')->where('side', 'frente')->exists(),
            'Subir el reverso no debe quitar el frente que subió la persona.');
        $this->assertSame(['fotografia'], $solicitud->fresh()->load('documents')->documentosFaltantes());
    }

    public function test_solo_tipos_del_puesto_y_formatos_admitidos(): void
    {
        $solicitud = $this->solicitudSinFoto();

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/documentos", [
                'type' => 'titulo_enfermeria',
                'file' => UploadedFile::fake()->image('foto.jpg'),
            ])
            ->assertSessionHasErrors('type');

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/documentos", [
                'type' => 'fotografia',
                'file' => UploadedFile::fake()->create('foto.exe', 10, 'application/octet-stream'),
            ])
            ->assertSessionHasErrors('file');

        $this->assertSame(3, $solicitud->documents()->count());
    }

    public function test_ya_resuelta_no_se_le_agregan_documentos(): void
    {
        $solicitud = $this->solicitudSinFoto();
        $solicitud->forceFill(['status' => 'rechazada', 'review_notes' => 'Prueba de rechazo'])->save();

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/documentos", [
                'type' => 'fotografia',
                'file' => UploadedFile::fake()->image('foto.jpg'),
            ])
            ->assertStatus(422);

        $this->assertSame(3, $solicitud->documents()->count());
    }

    public function test_quien_no_gestiona_medicos_no_agrega_documentos(): void
    {
        $solicitud = $this->solicitudSinFoto();
        $enfermeria = User::factory()->create(['role' => UserRole::ENFERMERIA, 'branch_id' => $this->branch->id]);

        $this->actingAs($enfermeria)
            ->post("/medicos/solicitudes/{$solicitud->id}/documentos", [
                'type' => 'fotografia',
                'file' => UploadedFile::fake()->image('foto.jpg'),
            ])
            ->assertForbidden();

        $this->assertSame(3, $solicitud->documents()->count());
    }

    public function test_la_pantalla_dice_que_falta_y_la_hora_local_de_llegada(): void
    {
        $solicitud = $this->solicitudSinFoto();
        // Llegó a las 09:19 en la hora del sistema (America/Chihuahua, UTC-6). El arreglo de la
        // solicitud la manda en UTC (15:19Z), que es lo que la pantalla enseñaba.
        $solicitud->forceFill(['submitted_at' => Carbon::parse('2026-11-05 09:19:00')])->save();

        $this->actingAs($this->admin)
            ->get("/medicos/solicitudes/{$solicitud->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Medicos/Solicitud')
                ->where('recibida', '05/11/2026 09:19')
                ->where('solicitud.submitted_at', fn ($v) => str_starts_with((string) $v, '2026-11-05T15:19'))
                ->where('tiposFaltantes', ['fotografia'])
                ->has('tiposDocumento'));
    }
    public function test_se_aprueba_con_lo_que_mando_si_se_confirma_y_queda_anotado_lo_que_falto(): void
    {
        $solicitud = $this->solicitudSinFoto();

        // Sin confirmar, se dice qué falta y no se aprueba: nadie aprueba sin haberlo visto.
        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar")
            ->assertRedirect()
            ->assertSessionHasErrors('aprobar');
        $this->assertSame('pendiente', $solicitud->fresh()->status);

        // Confirmado: se aprueba con lo que mandó (decisión de producto, 05-nov: «se tienen que guardar con lo que pongan»).
        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar", ['con_faltantes' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Fotografía reciente'));

        $solicitud->refresh();
        $this->assertSame('aprobada', $solicitud->status);
        $this->assertStringContainsString('Aprobada con faltantes: Fotografía reciente', (string) $solicitud->review_notes);
        $this->assertNotNull(User::where('email', 'beta.medico@ejemplo.test')->first(), 'Aprobado sin su cuenta no puede usar la plataforma.');
        $this->assertSame(3, Doctor::firstOrFail()->documents()->count(), 'Sus tres documentos pasan a la ficha.');
        $this->assertTrue(AuditLog::where('action', 'CREDENTIAL_REQUEST_APPROVED')
            ->where('description', 'like', '%Aprobada con faltantes: Fotografía reciente%')->exists());
    }

    public function test_un_patologo_se_aprueba_y_recibe_su_cuenta(): void
    {
        $solicitud = $this->solicitudSinFoto();
        $solicitud->forceFill(['specialty' => 'Anatomía patológica'])->save();
        $solicitud->documents()->create(['type' => 'fotografia', 'file_path' => 'x/foto.jpg', 'original_name' => 'foto.jpg', 'mime' => 'image/jpeg', 'size_bytes' => 10]);

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertSame('aprobada', $solicitud->status, 'Aprobar a un patólogo tronaba con 500 (pathologists no tiene user_id).');
        $this->assertNotNull($solicitud->user_id);
        $this->assertTrue(\App\Models\Pathologist::where('name', 'Beta Prueba Medico')->exists(), 'No entró al catálogo de patólogos.');
    }
}
