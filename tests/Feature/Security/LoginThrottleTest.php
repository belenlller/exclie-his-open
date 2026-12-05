<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\LoginThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * `POST /login` CON LÍMITE DE INTENTOS.
 *
 * Era la única ruta pública que recibe una credencial sin freno (RESPUESTA 10-23 §5.2). Aquí se
 * prueba lo que cierra, no la pantalla: con el bloqueo puesto ni la contraseña CORRECTA entra,
 * el bloqueo de una IP no deja fuera a la cuenta desde otra, rociar una contraseña sobre muchos
 * correos apaga la IP, y entrar bien con una cuenta conocida no reinicia ese presupuesto.
 */
class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const IP_A = '203.0.113.7';

    private const IP_B = '198.51.100.20';

    protected function setUp(): void
    {
        parent::setUp();
        // ClinicMode lee Setting con caché estática; que no se filtre de otra prueba.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        User::forceCreate([
            'name' => 'Enfermera real', 'email' => 'enfermera@his.test', 'password' => Hash::make('secreto-de-verdad'),
            'role' => UserRole::ADMIN, 'active' => true, 'is_demo' => false,
        ]);
    }

    private function intentar(string $email, string $password, string $ip = self::IP_A)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email, 'password' => $password]);
    }

    private function fallar(int $veces, string $email = 'enfermera@his.test', string $ip = self::IP_A): void
    {
        for ($i = 0; $i < $veces; $i++) {
            $this->intentar($email, 'adivinanza-'.$i, $ip);
        }
    }

    private function errorDelCorreo(): string
    {
        // La sesión guarda el ViewErrorBag ya serializado (arreglo), no el objeto.
        $errores = session('errors');

        return (string) ($errores instanceof \Illuminate\Support\ViewErrorBag
            ? $errores->first('email')
            : ($errores['default']['messages']['email'][0] ?? ''));
    }

    public function test_cinco_fallos_bloquean_aunque_despues_llegue_la_contrasena_correcta(): void
    {
        $this->fallar(5);
        $this->assertStringContainsString('Demasiados intentos', $this->errorDelCorreo(), 'el 5º fallo debe avisar del bloqueo');

        $this->intentar('enfermera@his.test', 'secreto-de-verdad')->assertSessionHasErrors('email');

        // Si esto falla, el límite se puede saltar con la contraseña buena a media ráfaga.
        $this->assertGuest();
        $this->assertStringContainsString('Espere 1 minuto', $this->errorDelCorreo());
        // El intento bloqueado no llegó a la contraseña: no hay 6º LOGIN_FAILED, y un solo asiento de bloqueo.
        $this->assertSame(5, AuditLog::where('action', 'LOGIN_FAILED')->count());
        $this->assertSame(1, AuditLog::where('action', 'LOGIN_LOCKOUT')->count());
    }

    public function test_el_bloqueo_vence_y_la_contrasena_correcta_vuelve_a_entrar(): void
    {
        $this->fallar(5);
        $this->travel(61)->seconds();

        $this->intentar('enfermera@his.test', 'secreto-de-verdad')->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_equivocarse_y_luego_entrar_bien_borra_los_fallos(): void
    {
        $this->fallar(4);
        $this->intentar('enfermera@his.test', 'secreto-de-verdad');
        $this->assertAuthenticated();
        $this->post('/logout');

        // Otros cuatro errores no deben sumarse a los de antes del acierto.
        $this->fallar(4);
        $this->intentar('enfermera@his.test', 'secreto-de-verdad')->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_el_bloqueo_crece_con_la_insistencia(): void
    {
        $this->fallar(5);
        for ($i = 0; $i < 5; $i++) {          // fallos 6…10, esperando cada bloqueo de 1 minuto
            $this->travel(61)->seconds();
            $this->fallar(1);
        }

        $this->assertStringContainsString('Espere 5 minutos', $this->errorDelCorreo());
        $this->travel(61)->seconds();
        $this->intentar('enfermera@his.test', 'secreto-de-verdad');
        $this->assertGuest();
    }

    public function test_bloquear_la_cuenta_desde_una_ip_no_la_deja_fuera_desde_otra(): void
    {
        // Si la llave fuera sólo el correo, cualquiera dejaría fuera al personal con 5 intentos malos.
        $this->fallar(5, ip: self::IP_A);

        $this->intentar('enfermera@his.test', 'secreto-de-verdad', self::IP_B)->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_rociar_una_contrasena_sobre_muchos_correos_bloquea_la_ip(): void
    {
        // Cada correo falla UNA vez: la capa por correo no se entera; la de IP sí.
        for ($i = 1; $i <= 30; $i++) {
            $this->intentar("persona{$i}@his.test", 'password');
        }

        $this->intentar('enfermera@his.test', 'secreto-de-verdad', self::IP_A);
        $this->assertGuest();
        $this->assertStringContainsString('Demasiados intentos', $this->errorDelCorreo());
        $this->assertTrue(AuditLog::where('action', 'LOGIN_LOCKOUT')->where('description', 'like', 'IP bloqueada%')->exists());

        $this->intentar('enfermera@his.test', 'secreto-de-verdad', self::IP_B)->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_entrar_bien_no_reinicia_el_presupuesto_de_la_ip(): void
    {
        // La contraseña de las cuentas demo es pública: si un acierto reiniciara el
        // presupuesto de la IP, quien la conoce podría rociar sin límite intercalando entradas.
        for ($i = 1; $i <= 29; $i++) {
            $this->intentar("persona{$i}@his.test", 'password');
        }
        $this->intentar('enfermera@his.test', 'secreto-de-verdad');
        $this->assertAuthenticated();
        $this->post('/logout');

        $this->intentar('persona30@his.test', 'password');
        $this->intentar('enfermera@his.test', 'secreto-de-verdad');
        $this->assertGuest();
    }

    // ── En uso real (`clinic_live`): la cuenta demo cerrada también cuenta ─────────────

    private function cuentaDemoEnUsoReal(): void
    {
        User::forceCreate([
            'name' => 'Administrador demo', 'email' => 'admin@his.test', 'password' => Hash::make('password'),
            'role' => UserRole::ADMIN, 'active' => true, 'is_demo' => true,
        ]);
        Setting::set(\App\Support\ClinicMode::AJUSTE, true);
    }

    public function test_en_uso_real_insistir_con_una_cuenta_demo_se_bloquea_y_deja_de_escribir_bitacora(): void
    {
        // Antes la rama de la cuenta demo cerrada respondía sin contar el fallo: intentos sin
        // freno y un LOGIN_BLOCKED_DEMO_ACCOUNT por cada uno (el correo fue público).
        $this->cuentaDemoEnUsoReal();

        $this->fallar(4, 'admin@his.test');
        $this->assertStringContainsString('era de demostración', $this->errorDelCorreo());

        $this->fallar(6, 'admin@his.test');
        $this->assertStringContainsString('Demasiados intentos', $this->errorDelCorreo());
        $this->assertGuest();
        // El 5º abre el bloqueo; del 6º al 10º no llegan a la bitácora.
        $this->assertSame(5, AuditLog::where('action', 'LOGIN_BLOCKED_DEMO_ACCOUNT')->count());
        $this->assertSame(1, AuditLog::where('action', 'LOGIN_LOCKOUT')->count());
    }

    public function test_en_uso_real_los_intentos_con_cuenta_demo_gastan_el_presupuesto_de_la_ip(): void
    {
        $this->cuentaDemoEnUsoReal();

        for ($i = 1; $i <= 26; $i++) {
            $this->intentar("persona{$i}@his.test", 'password');
        }
        $this->fallar(4, 'admin@his.test');   // fallos 27…30 de esta IP

        $this->intentar('enfermera@his.test', 'secreto-de-verdad', self::IP_A);
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'LOGIN_LOCKOUT')->where('description', 'like', 'IP bloqueada%')->exists());
    }

    public function test_el_aviso_es_el_mismo_exista_o_no_la_cuenta(): void
    {
        $this->fallar(5, 'enfermera@his.test');
        $existe = $this->errorDelCorreo();

        $this->fallar(5, 'nadie@his.test', self::IP_B);
        $noExiste = $this->errorDelCorreo();

        $this->assertSame(LoginThrottle::mensaje(60), $existe);
        $this->assertSame($existe, $noExiste);
    }
}
