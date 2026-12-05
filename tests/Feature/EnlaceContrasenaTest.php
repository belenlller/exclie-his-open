<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * ENLACE PARA NUEVA CONTRASEÑA DESDE CONFIGURACIÓN › USUARIOS (28-oct-2026).
 *
 * Producción no envía correos: una persona de administración que olvidó su contraseña (tres
 * intentos fallidos) no tenía cómo recuperarla. El administrador genera el enlace de restablecimiento y se
 * lo hace llegar. Un solo uso, 24 h; la contraseña no cambia hasta que se usa y, si la persona
 * escribe la misma de antes, se queda la misma.
 */
class EnlaceContrasenaTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(UserRole $rol, array $extra = []): User
    {
        static $n = 0;

        return User::forceCreate($extra + [
            'name' => 'Usuario '.(++$n), 'email' => "enlace{$n}@test.local", 'password' => bcrypt('la-misma-123'),
            'role' => $rol, 'active' => true,
        ]);
    }

    public function test_el_admin_genera_el_enlace_y_la_persona_pone_la_misma_contrasena(): void
    {
        $admin = $this->usuario(UserRole::ADMIN);
        $persona = $this->usuario(UserRole::ADMIN, ['email' => 'administracion@test.local', 'name' => 'Administración']);

        $r = $this->actingAs($admin)->postJson("/configuracion/usuarios/{$persona->id}/enlace-contrasena")->assertOk();
        $this->assertStringContainsString('/reset-password/', $r->json('url'));
        $this->assertStringContainsString('email=administracion%40test.local', $r->json('url'));
        $this->assertSame(1, AuditLog::where('action', 'PASSWORD_LINK_CREATED')->count());
        $this->assertStringNotContainsString(basename(parse_url($r->json('url'), PHP_URL_PATH)),
            (string) AuditLog::where('action', 'PASSWORD_LINK_CREATED')->value('description'), 'La bitácora no guarda el enlace.');

        // Generar el enlace no cambia nada: sigue entrando con la de antes.
        $this->assertTrue(Auth::validate(['email' => 'administracion@test.local', 'password' => 'la-misma-123']));

        Auth::logout();
        $token = basename(parse_url($r->json('url'), PHP_URL_PATH));
        $this->post('/reset-password', [
            'token' => $token, 'email' => 'administracion@test.local',
            'password' => 'la-misma-123', 'password_confirmation' => 'la-misma-123',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Auth::validate(['email' => 'administracion@test.local', 'password' => 'la-misma-123']), 'Si pone la misma, se queda la misma.');

        // Un solo uso.
        $this->post('/reset-password', [
            'token' => $token, 'email' => 'administracion@test.local',
            'password' => 'otra-distinta-1', 'password_confirmation' => 'otra-distinta-1',
        ])->assertSessionHasErrors();
    }

    public function test_solo_el_admin_y_solo_para_cuentas_activas_que_no_son_demo(): void
    {
        $admin = $this->usuario(UserRole::ADMIN);
        $recepcion = $this->usuario(UserRole::RECEPCION);
        $inactiva = $this->usuario(UserRole::RECEPCION, ['active' => false]);
        $demo = $this->usuario(UserRole::RECEPCION, ['is_demo' => true]);

        $this->actingAs($recepcion)->postJson("/configuracion/usuarios/{$admin->id}/enlace-contrasena")->assertForbidden();
        $this->actingAs($admin)->postJson("/configuracion/usuarios/{$inactiva->id}/enlace-contrasena")->assertStatus(422);
        $this->actingAs($admin)->postJson("/configuracion/usuarios/{$demo->id}/enlace-contrasena")->assertStatus(422);
    }

    public function test_el_enlace_dura_24_horas(): void
    {
        $this->assertSame(1440, (int) config('auth.passwords.users.expire'));
    }
}
