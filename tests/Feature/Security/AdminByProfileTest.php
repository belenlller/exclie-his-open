<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\ComplianceItem;
use App\Models\User;
use App\Support\ViewAccess;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov-2026: «administrador» en Configuración es el gate
 * `es-admin`, no el rol.
 *
 * Desde el 28-ago el PERFIL manda y asignar un perfil no toca el rol. Las cuentas reales
 * nacieron como Administrador (el arranque las pasa al perfil `admin`); el día que la clínica
 * las mueva a su puesto, `SettingsController` seguía comparando `role === 1` y esa persona
 * podía crear usuarios con rol de administrador, cambiarse permisos o sacar el enlace de
 * contraseña de otra cuenta. Perfiles de acceso y Catálogos › Usuarios ya usaban `es-admin`.
 *
 * Datos ficticios.
 */
class AdminByProfileTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessProfileSeeder::class);
        ViewAccess::flush();
    }

    private function user(UserRole $role, ?string $perfil): User
    {
        return User::forceCreate([
            'name' => 'Cuenta Perfil '.(++self::$seq),
            'email' => 'perfil-'.self::$seq.'@test.local',
            'password' => bcrypt('x'),
            'role' => $role,
            'access_profile_id' => $perfil ? AccessProfile::where('slug', $perfil)->firstOrFail()->id : null,
            'active' => true,
        ]);
    }

    private function altaDeAdmin(): array
    {
        return [
            'name' => 'Cuenta nueva', 'email' => 'nueva-'.(++self::$seq).'@test.local', 'password' => 'secreta-123',
            'role' => UserRole::ADMIN->value, 'show_kpis' => true, 'active' => true,
        ];
    }

    public function test_rol_administrador_con_perfil_de_puesto_no_administra_configuracion(): void
    {
        // El administrador «de verdad» existe (el sistema nunca queda sin llaves).
        $this->user(UserRole::ADMIN, 'admin');
        $movida = $this->user(UserRole::ADMIN, 'admision');
        $otra = $this->user(UserRole::RECEPCION, 'admision');
        $antes = User::count();

        $this->actingAs($movida)->post('/configuracion/usuarios', $this->altaDeAdmin())->assertForbidden();
        $this->actingAs($movida)->put("/configuracion/usuarios/{$movida->id}/permisos", [
            'overrides' => ['menu.finanzas|ver' => 'on'],
        ])->assertForbidden();
        $this->actingAs($movida)->postJson("/configuracion/usuarios/{$otra->id}/enlace-contrasena")->assertForbidden();
        $this->actingAs($movida)->put('/configuracion/roles/permisos', ['role' => UserRole::RECEPCION->value, 'settings' => []])->assertForbidden();
        $this->actingAs($movida)->put('/configuracion/sistema', [
            'worklist_enabled' => true, 'quirofano_enabled' => true, 'expediente_qx_enabled' => true,
            'inventario_avanzado_enabled' => true, 'residente_ia_enabled' => true,
        ])->assertForbidden();
        $this->actingAs($movida)->post('/configuracion/cumplimiento', [
            'category' => 'Licencias', 'name' => 'Requisito ficticio', 'status' => 'vigente',
        ])->assertForbidden();
        $this->actingAs($movida)->post('/configuracion/dashboard-defaults', ['role' => 1, 'widgets' => []])->assertForbidden();

        $this->assertSame($antes, User::count(), 'No se creó ninguna cuenta.');
        $this->assertSame(0, ComplianceItem::count());

        // Y la pantalla ya no le manda la lista de usuarios con sus PIN.
        $props = $this->actingAs($movida)->get('/configuracion')->assertOk()->viewData('page')['props'];
        $this->assertFalse($props['isAdmin']);
        $this->assertSame([], $props['users']);
    }

    public function test_el_perfil_administrador_administra_aunque_el_rol_sea_otro(): void
    {
        $admin = $this->user(UserRole::RECEPCION, 'admin');
        $datos = $this->altaDeAdmin();

        $this->actingAs($admin)->from('/configuracion')->post('/configuracion/usuarios', $datos)
            ->assertRedirect('/configuracion')->assertSessionHasNoErrors();

        $this->assertTrue(User::where('email', $datos['email'])->exists());
        $props = $this->actingAs($admin)->get('/configuracion')->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['isAdmin']);
    }

    public function test_sin_perfil_sigue_mandando_el_rol(): void
    {
        $legado = $this->user(UserRole::ADMIN, null);
        $recepcion = $this->user(UserRole::RECEPCION, null);
        $datos = $this->altaDeAdmin();

        $this->actingAs($recepcion)->post('/configuracion/usuarios', $this->altaDeAdmin())->assertForbidden();
        $this->actingAs($legado)->from('/configuracion')->post('/configuracion/usuarios', $datos)
            ->assertRedirect('/configuracion');

        $this->assertTrue(User::where('email', $datos['email'])->exists());
    }

    public function test_un_perfil_administrador_desactivado_ya_no_administra(): void
    {
        $this->user(UserRole::ADMIN, 'admin');
        $segundo = AccessProfile::forceCreate([
            'name' => 'Administración temporal', 'slug' => 'admin-temporal', 'is_admin' => true,
            'is_system' => false, 'active' => false,
        ]);
        $cuenta = User::forceCreate([
            'name' => 'Cuenta temporal', 'email' => 'temporal@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::RECEPCION, 'access_profile_id' => $segundo->id, 'active' => true,
        ]);

        $this->assertFalse($cuenta->can('es-admin'));
        $this->actingAs($cuenta)->get('/perfiles')->assertForbidden();
        $this->actingAs($cuenta)->post('/configuracion/usuarios', $this->altaDeAdmin())->assertForbidden();
    }
}
