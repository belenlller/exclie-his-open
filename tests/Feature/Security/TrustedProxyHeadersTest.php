<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov-2026: cabeceras `X-Forwarded-*` que la app acepta.
 *
 * `bootstrap/app.php` confiaba en cualquier proxy (`trustProxies(at: '*')`) y, sin `headers:`,
 * Laravel acepta también `X-Forwarded-Prefix`, `-Port` y `-AWS-ELB`. Con eso, quien mandara
 * `X-Forwarded-Prefix: /otra-ruta` metía ese prefijo en todas las ligas que la app genera,
 * incluida la de recuperación de contraseña. Producción va detrás de nginx con TLS: lo que se
 * necesita es FOR, HOST y PROTO, nada más. Desde el 25-nov solo se confía en el proxy de
 * loopback (pruebas del final).
 *
 * Datos ficticios.
 */
class TrustedProxyHeadersTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIJO = '/prefijo-ajeno';

    private function cuentas(): array
    {
        $admin = User::forceCreate([
            'name' => 'Admin proxy', 'email' => 'admin-proxy@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN, 'active' => true,
        ]);
        $persona = User::forceCreate([
            'name' => 'Persona proxy', 'email' => 'persona-proxy@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::RECEPCION, 'active' => true,
        ]);

        return [$admin, $persona];
    }

    public function test_x_forwarded_prefix_no_entra_en_la_liga_de_contrasena(): void
    {
        [$admin, $persona] = $this->cuentas();

        $url = $this->actingAs($admin)
            ->withHeaders(['X-Forwarded-Prefix' => self::PREFIJO])
            ->postJson("/configuracion/usuarios/{$persona->id}/enlace-contrasena")
            ->assertOk()->json('url');

        $this->assertStringNotContainsString(self::PREFIJO, $url);
        $this->assertSame('/reset-password/', substr((string) parse_url($url, PHP_URL_PATH), 0, 16));
    }

    public function test_x_forwarded_prefix_no_entra_en_las_ligas_de_la_pagina_publica(): void
    {
        $html = $this->withHeaders(['X-Forwarded-Prefix' => self::PREFIJO])
            ->get('/forgot-password')->assertOk()->getContent();

        $this->assertStringNotContainsString(self::PREFIJO, $html);
    }

    public function test_x_forwarded_proto_https_se_sigue_respetando(): void
    {
        [$admin, $persona] = $this->cuentas();

        $resp = $this->actingAs($admin)
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->postJson("/configuracion/usuarios/{$persona->id}/enlace-contrasena")
            ->assertOk();

        $this->assertStringStartsWith('https://', $resp->json('url'));
        // `SecurityHeaders` solo manda HSTS cuando la petición se ve segura.
        $this->assertSame('max-age=31536000', $resp->headers->get('Strict-Transport-Security'));
    }

    // ─── Revisión del 25-nov-2026: solo se confía en el proxy de loopback ───────────────────────
    //
    // Cadena en el servidor (configuración de nginx de la instalación):
    //  - frontal (`frontal/exclie-demos.conf:10` + `frontal-proxy.inc`): termina TLS y pasa a
    //    127.0.0.1:8088 REESCRIBIENDO `Host $host`, `X-Forwarded-For $remote_addr`,
    //    `X-Forwarded-Host $host` y `X-Forwarded-Proto https`; vacía Prefix y Port.
    //  - interno (`nginx.conf:14-15`, `servers/exclie-his-app.conf:17`): `set_real_ip_from
    //    127.0.0.1` + `real_ip_header X-Forwarded-For`, así que PHP recibe en REMOTE_ADDR la IP
    //    del cliente; `HTTPS` sale de `$fwd_https` (on si el frontal dijo https).
    // Con eso PHP ya sabe IP, esquema y host sin las cabeceras: confiar en ellas solo hace falta
    // si REMOTE_ADDR es el propio equipo. IPs de documentación (RFC 5737).

    private const IP_CLIENTE = '203.0.113.9';

    private const IP_AJENA = '198.51.100.7';

    private const DOMINIO = 'his.example.com';

    public function test_x_forwarded_host_ajeno_desde_fuera_del_proxy_no_cambia_la_liga_de_contrasena(): void
    {
        [$admin, $persona] = $this->cuentas();

        $url = $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => self::IP_AJENA])
            ->withHeaders(['X-Forwarded-Host' => 'otro-dominio.example'])
            ->postJson("/configuracion/usuarios/{$persona->id}/enlace-contrasena")
            ->assertOk()->json('url');

        $this->assertStringNotContainsString('otro-dominio.example', $url);
        $this->assertSame(parse_url((string) config('app.url'), PHP_URL_HOST), parse_url($url, PHP_URL_HOST));
    }

    public function test_x_forwarded_for_falso_desde_fuera_del_proxy_no_cambia_la_ip(): void
    {
        // Login fallido: la bitácora y el límite de intentos usan `$request->ip()`.
        $this->withServerVariables(['REMOTE_ADDR' => self::IP_AJENA])
            ->withHeader('X-Forwarded-For', self::IP_CLIENTE)
            ->post('/login', ['email' => 'nadie@hospital.example', 'password' => 'x'])
            ->assertRedirect();

        $this->assertSame(self::IP_AJENA, AuditLog::where('action', 'LOGIN_FAILED')->value('ip_address'));
    }

    public function test_la_peticion_como_llega_en_produccion_arma_ligas_https_con_su_dominio_y_la_ip_real(): void
    {
        [$admin, $persona] = $this->cuentas();
        $this->actingAs($admin);

        $resp = $this->comoLlegaDelNginxInterno("/configuracion/usuarios/{$persona->id}/enlace-contrasena", [
            'REMOTE_ADDR' => self::IP_CLIENTE, // real_ip ya la puso
        ])->assertOk();

        $this->assertStringStartsWith('https://'.self::DOMINIO.'/reset-password/', $resp->json('url'));
        $this->assertStringNotContainsString(':8088', $resp->json('url'));
        $this->assertSame('max-age=31536000', $resp->headers->get('Strict-Transport-Security'));
        $this->assertSame(self::IP_CLIENTE, AuditLog::where('action', 'PASSWORD_LINK_CREATED')->value('ip_address'));
    }

    public function test_si_el_nginx_interno_no_aplicara_real_ip_la_ip_sigue_saliendo_del_proxy_local(): void
    {
        // Red de seguridad: si un día el interno pierde `real_ip`, REMOTE_ADDR sería 127.0.0.1 (el
        // frontal) y la IP real llegaría solo en X-Forwarded-For. Debe seguir saliendo la buena.
        [$admin, $persona] = $this->cuentas();
        $this->actingAs($admin);

        $resp = $this->comoLlegaDelNginxInterno("/configuracion/usuarios/{$persona->id}/enlace-contrasena", [
            'REMOTE_ADDR' => '127.0.0.1',
        ])->assertOk();

        $this->assertStringStartsWith('https://'.self::DOMINIO.'/reset-password/', $resp->json('url'));
        $this->assertSame(self::IP_CLIENTE, AuditLog::where('action', 'PASSWORD_LINK_CREATED')->value('ip_address'));
    }

    /**
     * POST tal como lo entrega a PHP-FPM el nginx interno de la clínica (ver arriba). Se arma a mano
     * porque `postJson()` fija el puerto del esquema (443) y en producción PHP ve el del interno.
     */
    private function comoLlegaDelNginxInterno(string $ruta, array $server): TestResponse
    {
        $symfony = SymfonyRequest::create('https://'.self::DOMINIO.$ruta, 'POST', [], [], [], array_merge([
            'HTTPS' => 'on',                                // fastcgi_param HTTPS $fwd_https
            'SERVER_NAME' => self::DOMINIO,
            'HTTP_HOST' => self::DOMINIO,                   // proxy_set_header Host $host
            'HTTP_X_FORWARDED_FOR' => self::IP_CLIENTE,     // proxy_set_header X-Forwarded-For $remote_addr
            'HTTP_X_FORWARDED_HOST' => self::DOMINIO,       // proxy_set_header X-Forwarded-Host $host
            'HTTP_X_FORWARDED_PROTO' => 'https',            // proxy_set_header X-Forwarded-Proto https
            'HTTP_X_REAL_IP' => self::IP_CLIENTE,
            'HTTP_ACCEPT' => 'application/json',
        ], $server));
        $symfony->server->set('SERVER_PORT', 8088);         // listen 127.0.0.1:8088

        $kernel = $this->app->make(HttpKernel::class);
        $request = Request::createFromBase($symfony);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }
}
