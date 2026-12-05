<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad globales del grupo `web` (SGSI).
 * Corre por fuera de los middleware de ruta: NO pisa lo que ya puso uno más específico
 * (p. ej. `PortalSecurityHeaders` fija `Referrer-Policy: no-referrer` en el portal).
 *
 * CSP (§D-2): por omisión en Report-Only (`config/csp.php`), con nonce por petición. El nonce
 * se fija ANTES de renderizar para que `@vite`, `@routes` y los `<script>` de los impresos lo
 * lleven; los estilos en línea se permiten (impresos con `<style>`, atributos de Vue/Reka).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $cspMode = $this->cspMode();
        if ($cspMode !== 'off') {
            Vite::useCspNonce();
        }

        $response = $next($request);
        $headers = $response->headers;

        // HSTS solo sobre HTTPS (trustProxies ya resuelve el esquema detrás del proxy).
        if ($request->isSecure() && ! $headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        foreach ([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ] as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        // Con el servidor de Vite en caliente (solo local) los módulos vienen de otro origen
        // y por websocket: ahí no se manda CSP.
        if ($cspMode !== 'off'
            && ! Vite::isRunningHot()
            && ! $headers->has('Content-Security-Policy')
            && ! $headers->has('Content-Security-Policy-Report-Only')) {
            $headers->set(
                $cspMode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only',
                $this->policy((string) Vite::cspNonce()),
            );
            $headers->set('Reporting-Endpoints', 'csp="'.$this->reportPath().'"');
        }

        // Defensa en profundidad: la imagen ya trae expose_php=Off.
        $headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        return $response;
    }

    private function cspMode(): string
    {
        $mode = strtolower((string) config('csp.mode', 'report'));

        return in_array($mode, ['off', 'report', 'enforce'], true) ? $mode : 'report';
    }

    private function reportPath(): string
    {
        return (string) config('csp.report_path', '/csp-report');
    }

    /**
     * Lo que la app usa hoy, y nada más:
     *  - scripts: archivos propios + los que traen el nonce (Vite, Ziggy, impresos);
     *  - estilos: propios + en línea (los impresos llevan `<style>` y la ficha los inyecta);
     *  - imágenes: propias + `data:` (QR y logos embebidos) + `blob:` (vistas previas de subidas);
     *  - `object-src 'self'`: el `<embed>` del PDF de aseguradora (InsuranceReports.vue);
     *  - `frame-ancestors 'self'`: el mismo candado que `X-Frame-Options: SAMEORIGIN`.
     */
    private function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'self' blob:",
            "object-src 'self'",
            "frame-src 'self' blob:",
            "worker-src 'self' blob:",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            'report-uri '.$this->reportPath(),
            'report-to csp',
        ]);
    }
}
