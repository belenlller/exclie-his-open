<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov-2026: una cuenta DADA DE BAJA (`users.active = false`,
 * Configuración › Usuarios) no entra y pierde la sesión que tenía abierta.
 *
 * Antes, `AuthController::login` llamaba `Auth::attempt` solo con correo y contraseña: la
 * baja ocultaba a la persona de las listas, pero seguía entrando. Y quien tenía la sesión
 * abierta al darlo de baja seguía navegando con todos sus permisos hasta que venciera.
 *
 * El rechazo dice LO MISMO que una contraseña equivocada (no confirma qué correos existen) y
 * cuenta para el límite de intentos (`LoginThrottle`, que ya existía).
 *
 * Datos ficticios.
 */
class InactiveAccountTest extends TestCase
{
    use RefreshDatabase;

    private const GENERICO = 'Las credenciales proporcionadas no coinciden con nuestros registros.';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function cuenta(bool $activa): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate([
            'name' => "Cuenta baja {$n}", 'email' => "baja{$n}@test.local", 'password' => bcrypt('la-buena-123'),
            'role' => UserRole::RECEPCION, 'active' => $activa,
        ]);
    }

    public function test_la_cuenta_dada_de_baja_no_entra_con_su_contrasena(): void
    {
        $baja = $this->cuenta(false);

        $this->from('/login')->post('/login', ['email' => $baja->email, 'password' => 'la-buena-123'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => self::GENERICO]);

        $this->assertGuest();
        $this->assertSame(0, AuditLog::where('action', 'LOGIN_SUCCESS')->count());
    }

    public function test_el_rechazo_dice_lo_mismo_que_una_contrasena_equivocada(): void
    {
        $baja = $this->cuenta(false);
        $activa = $this->cuenta(true);

        $this->from('/login')->post('/login', ['email' => $activa->email, 'password' => 'otra-cosa'])
            ->assertSessionHasErrors(['email' => self::GENERICO]);
        $this->from('/login')->post('/login', ['email' => $baja->email, 'password' => 'la-buena-123'])
            ->assertSessionHasErrors(['email' => self::GENERICO]);
    }

    public function test_insistir_con_la_cuenta_de_baja_tambien_topa_con_el_limite(): void
    {
        $baja = $this->cuenta(false);

        for ($i = 1; $i <= 5; $i++) {
            $r = $this->from('/login')->post('/login', ['email' => $baja->email, 'password' => 'la-buena-123']);
        }

        $r->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertSame(1, AuditLog::where('action', 'LOGIN_LOCKOUT')->count(), 'El quinto fallo abre el bloqueo.');
        $this->assertSame(5, AuditLog::where('action', 'LOGIN_FAILED')->count());
        $this->assertGuest();
    }

    public function test_la_sesion_viva_se_cierra_en_la_siguiente_peticion(): void
    {
        $persona = $this->cuenta(true);

        $this->actingAs($persona)->get('/dashboard')->assertOk();

        $persona->forceFill(['active' => false])->save();

        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(1, AuditLog::where('action', 'SESSION_CLOSED_INACTIVE_ACCOUNT')->where('user_id', $persona->id)->count());
    }

    public function test_la_sesion_viva_de_una_peticion_json_recibe_401(): void
    {
        $persona = $this->cuenta(false);

        $this->actingAs($persona)->getJson('/alerts')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_la_cuenta_activa_sigue_entrando_y_trabajando(): void
    {
        $activa = $this->cuenta(true);

        $this->post('/login', ['email' => $activa->email, 'password' => 'la-buena-123'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($activa);
        $this->get('/dashboard')->assertOk();
    }
}
