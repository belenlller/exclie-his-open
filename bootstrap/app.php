<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Solo FOR, HOST y PROTO (revisión 23-nov-2026). Sin `headers:`, Laravel acepta además
        // `X-Forwarded-Prefix`, `-Port` y `-AWS-ELB`, y con `at: '*'` cualquiera las mandaba: un
        // `X-Forwarded-Prefix` entraba en todas las ligas que genera la app, incluida la de
        // recuperación de contraseña. Producción va detrás de nginx con TLS; el puerto sale del
        // `Host` y del esquema. Prueba: TrustedProxyHeadersTest.
        //
        // Solo el proxy de este mismo equipo (revisión 25-nov-2026). El frontal reescribe Host,
        // X-Forwarded-For, -Host y -Proto (`frontal-proxy.inc`), y el nginx interno ya entrega la
        // IP real en REMOTE_ADDR (`real_ip`) y el esquema en HTTPS (`$fwd_https`): PHP no necesita
        // esas cabeceras. Con `*`, quien llegara a PHP sin pasar por el frontal elegía la IP de la
        // bitácora y del límite de intentos, y el dominio de las ligas que arma la app.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->web(append: [
            // HSTS, nosniff, anti-framing y Referrer-Policy en todo el grupo web.
            \App\Http\Middleware\SecurityHeaders::class,
            // con datos reales, una sesión ya abierta de cuenta demo se cierra aquí;
            // el bloqueo del login solo vigila la entrada.
            \App\Http\Middleware\CloseDemoSessionsWhenLive::class,
            // Cuenta dada de baja (`active = false`): pierde la sesión abierta en la siguiente
            // petición; el login ya no la deja entrar (revisión de seguridad 23-nov-2026).
            \App\Http\Middleware\CloseInactiveUserSessions::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);

        // antes de mandar al login, deja constancia si el invitado traía una sesión que se perdió.
        $middleware->redirectGuestsTo(function (Request $request) {
            \App\Support\LostSessionProbe::record($request);

            return route('login');
        });

        // Alias para gatear rutas que consumen IA por saldo de créditos.
        $middleware->alias([
            'ai.balance' => \App\Http\Middleware\CheckAiBalance::class,
            // Portal público de resultados: cabeceras noindex/no-store. Es PHI servida sin
            // sesión de personal; no debe indexarse ni quedarse en cachés intermedias.
            'portal.secure' => \App\Http\Middleware\PortalSecurityHeaders::class,
            // Portal del paciente: exige la sesión del guard `patient` SIN cambiar el guard por
            // defecto (`auth:patient` lo haría, y lo compartido con Inertia leería al paciente
            // como si fuera personal).
            'patient.auth' => \App\Http\Middleware\EnsurePatientAuthenticated::class,
            // Feature flag RIS/LIS: bloquea rutas DICOM/Worklist si está desactivado.
            'feature.worklist' => \App\Http\Middleware\EnsureWorklistEnabled::class,
            // Feature flag Quirófanos: bloquea catálogo de quirófanos + AgendaQX si está desactivado.
            'feature.quirofano' => \App\Http\Middleware\EnsureQuirofanoEnabled::class,
            // Feature flag Expediente Quirúrgico: bloquea notas/recetas Qx en /interpretations.
            'feature.expediente_qx' => \App\Http\Middleware\EnsureExpedienteQxEnabled::class,
            // Interruptor «Residente IA» (`residente_ia_enabled`): apagado, el chat del Residente da 404.
            'feature.residente' => \App\Http\Middleware\EnsureResidenteEnabled::class,
            // Feature flag Inventario avanzado: bloquea proveedores/lotes/OC si está desactivado.
            'feature.inventario_avanzado' => \App\Http\Middleware\EnsureInventarioAvanzadoEnabled::class,
            // Feature flag Personal (art. 132 LFT): apaga expediente laboral, asistencia
            // y el kiosco de checado. El kiosco es ruta PÚBLICA con PIN de 4 dígitos:
            // sin este candado, el módulo apagado seguiría aceptando PINes del personal.
            'feature.personal' => \App\Http\Middleware\EnsurePersonalEnabled::class,
            // Control de vistas por usuario/rol: `view:<llave>` → 404 si el usuario no la tiene.
            'view' => \App\Http\Middleware\EnsureViewAllowed::class,
            // Capacidad por vista: `cap:<llave>,<crear|editar|eliminar>` → 403 si no la tiene.
            'cap' => \App\Http\Middleware\EnsureCapAllowed::class,
        ]);

        // El webhook de Stripe llega sin token CSRF; se valida por firma en el controlador.
        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
            'tasks/*', // disparadores de Cloud Scheduler (protegidos por token compartido)
            'csp-report', // avisos de CSP del navegador (§D-2): sin sesión útil, con tope y throttle
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
