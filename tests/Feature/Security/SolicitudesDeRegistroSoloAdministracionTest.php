<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CredentialRequest;
use App\Models\Doctor;
use App\Models\Nurse;
use App\Models\User;
use App\Support\ViewAccess;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Las solicitudes del registro público (médicos, anestesiólogos y enfermería) las lista, aprueba
 * y rechaza SOLO administración.
 *
 * Por qué: aprobar crea la cuenta de acceso de la persona y muestra su contraseña temporal, y
 * dar de alta cuentas ya era solo de administración (`can:es-admin` en Catálogos › Usuarios).
 * Antes bastaba `gestionar-medicos`, que también tienen Admisión, Recepción, Técnico,
 * Capturista y Administrativo.
 *
 * «Administrador» es el gate `es-admin` y nada más: con perfil, la bandera `is_admin` de un
 * perfil activo; sin perfil, el rol ADMIN. No se inventa otra definición.
 *
 * Todos los datos son ficticios.
 */
class SolicitudesDeRegistroSoloAdministracionTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);

        // Los perfiles van antes que las personas: el seeder solo estampa perfil a quien ya
        // existe, y las cuentas «por rol» de abajo deben quedarse sin perfil (camino legado).
        $this->seed(AccessProfileSeeder::class);
        ViewAccess::flush();

        $this->branch = Branch::factory()->create(['name' => 'Unidad ficticia']);
    }

    private function solicitudPendiente(string $kind = 'medico', string $correo = 'persona.ficticia@ejemplo.test'): CredentialRequest
    {
        return CredentialRequest::create([
            'kind' => $kind,
            'status' => 'pendiente',
            'name' => 'Persona Ficticia de Prueba',
            'email' => $correo,
            'specialty' => $kind === 'enfermeria' ? 'Enfermería' : 'Cirugía plástica',
            'cedula_federal' => $kind === 'enfermeria' ? '9999002' : '9999001',
            'submitted_at' => now(),
        ]);
    }

    private function cuenta(string $quien): User
    {
        $base = ['branch_id' => $this->branch->id, 'active' => true];
        $perfil = fn (string $slug) => AccessProfile::where('slug', $slug)->firstOrFail()->id;

        return match ($quien) {
            // Con perfil, el rol se deja en algo que no abre nada: si pasa o rebota es por el perfil.
            'perfil Admisión' => User::factory()->create($base + ['role' => UserRole::DEPENDENCIA, 'access_profile_id' => $perfil('admision')]),
            'perfil Admisión con rol Técnico' => User::factory()->create($base + ['role' => UserRole::TECNICO, 'access_profile_id' => $perfil('admision')]),
            'perfil Administrador' => User::factory()->create($base + ['role' => UserRole::DEPENDENCIA, 'access_profile_id' => $perfil('admin')]),
            'rol Recepción' => User::factory()->create($base + ['role' => UserRole::RECEPCION]),
            'rol Técnico' => User::factory()->create($base + ['role' => UserRole::TECNICO]),
            'rol Capturista' => User::factory()->create($base + ['role' => UserRole::CAPTURISTA]),
            'rol Administrativo' => User::factory()->create($base + ['role' => UserRole::ADMINISTRATIVO]),
            'rol Administrador' => User::factory()->create($base + ['role' => UserRole::ADMIN]),
        };
    }

    /** Quien gestiona médicos pero no es administración. */
    public static function noAdministradores(): array
    {
        return [
            'Admisión (perfil)' => ['perfil Admisión'],
            'Admisión (perfil) con rol Técnico' => ['perfil Admisión con rol Técnico'],
            'Recepción (rol, sin perfil)' => ['rol Recepción'],
            'Técnico (rol, sin perfil)' => ['rol Técnico'],
            'Capturista (rol, sin perfil)' => ['rol Capturista'],
            // `Administrativo` no es administrador para el sistema: `es-admin` sin perfil es
            // solo el rol ADMIN, y Catálogos › Usuarios tampoco se lo abre.
            'Administrativo (rol, sin perfil)' => ['rol Administrativo'],
        ];
    }

    public static function administradores(): array
    {
        return [
            'Administrador (perfil)' => ['perfil Administrador'],
            'Administrador (rol, sin perfil)' => ['rol Administrador'],
        ];
    }

    // ── Negativas ────────────────────────────────────────────────────────────

    #[DataProvider('noAdministradores')]
    public function test_quien_no_es_administracion_no_lista_las_solicitudes(string $quien): void
    {
        $this->solicitudPendiente();
        $persona = $this->cuenta($quien);
        // Precondición: sí gestiona médicos, así que el 403 lo da la regla nueva y no otra puerta.
        $this->assertTrue($persona->can('gestionar-medicos'), "{$quien} debería gestionar médicos");
        $this->assertFalse($persona->can('es-admin'));

        $this->actingAs($persona)->get('/medicos/solicitudes')->assertForbidden();
    }

    #[DataProvider('noAdministradores')]
    public function test_quien_no_es_administracion_no_aprueba_ni_ve_la_contrasena(string $quien): void
    {
        $persona = $this->cuenta($quien);
        $this->assertTrue($persona->can('gestionar-medicos'), "{$quien} debería gestionar médicos");

        foreach (['medico' => 'medico.ficticio@ejemplo.test', 'enfermeria' => 'enfermeria.ficticia@ejemplo.test'] as $kind => $correo) {
            $solicitud = $this->solicitudPendiente($kind, $correo);
            $usuarios = User::count();

            $respuesta = $this->actingAs($persona)
                ->post("/medicos/solicitudes/{$solicitud->id}/aprobar", ['con_faltantes' => 1]);

            $respuesta->assertForbidden();
            $respuesta->assertSessionMissing('success');
            $this->assertStringNotContainsString('contraseña temporal', (string) $respuesta->getContent());

            $solicitud->refresh();
            $this->assertSame('pendiente', $solicitud->status, "{$quien} aprobó una solicitud de {$kind}");
            $this->assertNull($solicitud->reviewed_by);
            $this->assertNull($solicitud->user_id);
            $this->assertSame($usuarios, User::count(), 'Se creó una cuenta de acceso');
            $this->assertFalse(User::where('email', $correo)->exists());
        }

        $this->assertSame(0, Doctor::count());
        $this->assertSame(0, Nurse::count());
        $this->assertFalse(AuditLog::where('action', 'CREDENTIAL_REQUEST_APPROVED')->exists());
    }

    #[DataProvider('noAdministradores')]
    public function test_quien_no_es_administracion_no_rechaza(string $quien): void
    {
        $solicitud = $this->solicitudPendiente();
        $persona = $this->cuenta($quien);
        $this->assertTrue($persona->can('gestionar-medicos'), "{$quien} debería gestionar médicos");

        $this->actingAs($persona)
            ->post("/medicos/solicitudes/{$solicitud->id}/rechazar", ['review_notes' => 'Motivo ficticio de rechazo.'])
            ->assertForbidden();

        $solicitud->refresh();
        $this->assertSame('pendiente', $solicitud->status);
        $this->assertNull($solicitud->reviewed_by);
        $this->assertFalse(AuditLog::where('action', 'CREDENTIAL_REQUEST_REJECTED')->exists());
    }

    #[DataProvider('noAdministradores')]
    public function test_el_aviso_de_pendientes_no_le_llega_a_quien_no_las_resuelve(string $quien): void
    {
        $this->solicitudPendiente();
        $persona = $this->cuenta($quien);

        $this->actingAs($persona)->get('/medicos')->assertOk()->assertInertia(fn ($p) => $p
            ->where('solicitudesPendientes', 0)
            ->where('menuBadges', fn ($b) => ! isset($b['menu.medicos'])));
    }

    public function test_el_controlador_niega_aunque_la_ruta_pierda_su_candado(): void
    {
        $solicitud = $this->solicitudPendiente();
        $admision = $this->cuenta('perfil Admisión');

        // Sin `can:` en ninguna ruta: queda solo la defensa del controlador (y `cap:`, que
        // Admisión sí tiene). Si alguien quita el middleware, aprobar tiene que seguir negando.
        $this->withoutMiddleware(\Illuminate\Auth\Middleware\Authorize::class);

        $this->actingAs($admision)->get('/medicos/solicitudes')->assertForbidden();
        $this->actingAs($admision)->post("/medicos/solicitudes/{$solicitud->id}/aprobar", ['con_faltantes' => 1])->assertForbidden();
        $this->actingAs($admision)->post("/medicos/solicitudes/{$solicitud->id}/rechazar", ['review_notes' => 'Motivo ficticio de rechazo.'])->assertForbidden();

        $this->assertSame('pendiente', $solicitud->fresh()->status);
        $this->assertFalse(User::where('email', 'persona.ficticia@ejemplo.test')->exists());
    }

    // ── Positivas ────────────────────────────────────────────────────────────

    #[DataProvider('administradores')]
    public function test_administracion_lista_aprueba_y_rechaza(string $quien): void
    {
        $admin = $this->cuenta($quien);
        $aprobar = $this->solicitudPendiente('medico', 'medico.ficticio@ejemplo.test');
        $rechazar = $this->solicitudPendiente('enfermeria', 'enfermeria.ficticia@ejemplo.test');

        $this->actingAs($admin)->get('/medicos/solicitudes')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Medicos/Solicitudes')->has('solicitudes', 2));

        $this->actingAs($admin)->get('/medicos')->assertOk()->assertInertia(fn ($p) => $p
            ->where('solicitudesPendientes', 2)
            ->where('menuBadges', fn ($b) => ($b['menu.medicos'] ?? 0) === 2));

        $this->actingAs($admin)
            ->post("/medicos/solicitudes/{$aprobar->id}/aprobar", ['con_faltantes' => 1])
            ->assertRedirect(route('medicos.solicitudes.show', $aprobar))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'contraseña temporal'));

        $aprobar->refresh();
        $this->assertSame('aprobada', $aprobar->status);
        $this->assertSame($admin->id, $aprobar->reviewed_by);
        $this->assertTrue(User::where('email', 'medico.ficticio@ejemplo.test')->exists());

        $this->actingAs($admin)
            ->post("/medicos/solicitudes/{$rechazar->id}/rechazar", ['review_notes' => 'Motivo ficticio de rechazo.'])
            ->assertRedirect(route('medicos.solicitudes.show', $rechazar))
            ->assertSessionHasNoErrors();

        $rechazar->refresh();
        $this->assertSame('rechazada', $rechazar->status);
        $this->assertSame($admin->id, $rechazar->reviewed_by);
        $this->assertFalse(User::where('email', 'enfermeria.ficticia@ejemplo.test')->exists());
    }

    public function test_un_perfil_de_administrador_desactivado_ya_no_aprueba(): void
    {
        $admin = $this->cuenta('perfil Administrador');
        $solicitud = $this->solicitudPendiente();
        AccessProfile::where('slug', 'admin')->update(['active' => false]);
        ViewAccess::flush();

        $this->actingAs($admin->fresh())
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar", ['con_faltantes' => 1])
            ->assertForbidden();

        $this->assertSame('pendiente', $solicitud->fresh()->status);
    }
}
