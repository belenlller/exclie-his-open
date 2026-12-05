<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\Formatter\JsonFormatter;
use Tests\TestCase;

/**
 * Content-Security-Policy: Report-Only por omisión, nonce por petición
 * que llevan los scripts del layout, modos `enforce`/`off`, y el endpoint de avisos sin PHI.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    private string $logPath;

    /** El canal `csp` a un archivo propio de la prueba, en JSON por línea. */
    private function useCspLog(): void
    {
        $this->logPath = sys_get_temp_dir().'/csp-test-'.bin2hex(random_bytes(6)).'.log';
        config(['logging.channels.csp' => [
            'driver' => 'single', 'path' => $this->logPath, 'level' => 'warning', 'formatter' => JsonFormatter::class,
        ]]);
    }

    /** @return list<array<string, mixed>> contexto de cada aviso asentado */
    private function loggedViolations(): array
    {
        if (! is_file($this->logPath)) {
            return [];
        }
        $out = [];
        foreach (file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $record = json_decode($line, true);
            $this->assertSame('csp-violation', $record['message']);
            $out[] = $record['context'];
        }
        @unlink($this->logPath);

        return $out;
    }

    private function nonceFrom(string $policy): string
    {
        $this->assertSame(1, preg_match("/script-src 'self' 'nonce-([A-Za-z0-9]{40})'/", $policy, $m), $policy);

        return $m[1];
    }

    public function test_por_omision_sale_en_report_only_con_nonce_que_lleva_ziggy(): void
    {
        $response = $this->get('https://localhost/login')->assertOk();

        $response->assertHeaderMissing('Content-Security-Policy');
        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');
        $nonce = $this->nonceFrom($policy);

        foreach (["default-src 'self'", "object-src 'self'", "frame-ancestors 'self'", "base-uri 'self'",
            "form-action 'self'", 'report-uri /csp-report', 'report-to csp'] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }
        // Sin 'unsafe-inline' ni 'unsafe-eval' para scripts.
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*unsafe/", $policy);
        $response->assertHeader('Reporting-Endpoints', 'csp="/csp-report"');

        // El <script> de Ziggy (@routes) lleva el mismo nonce de la cabecera.
        $this->assertStringContainsString('<script type="text/javascript" nonce="'.$nonce.'"', $response->getContent());
    }

    public function test_cada_peticion_estrena_nonce(): void
    {
        $a = $this->nonceFrom((string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only'));
        $b = $this->nonceFrom((string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only'));

        $this->assertNotSame($a, $b);
    }

    public function test_modo_enforce_y_modo_off(): void
    {
        config(['csp.mode' => 'enforce']);
        $this->get('/login')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only')
            ->assertHeader('Content-Security-Policy');

        config(['csp.mode' => 'off']);
        $this->get('/login')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Reporting-Endpoints')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        // Un valor desconocido no apaga la política: cae a report.
        config(['csp.mode' => 'loquesea']);
        $this->get('/login')->assertHeader('Content-Security-Policy-Report-Only');
    }

    public function test_los_impresos_no_traen_manejadores_en_linea_y_sus_scripts_llevan_nonce(): void
    {
        $views = resource_path('views');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views));
        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php') || str_contains($file->getPathname(), '/emails/')) {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            $rel = substr($file->getPathname(), strlen($views) + 1);

            $this->assertDoesNotMatchRegularExpression('/\son(click|load|change|submit|input)\s*=/i', $src, "$rel tiene un manejador en línea");
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bnonce=)(?![^>]*type="application\/json")[^>]*>/i', $src, "$rel tiene un <script> sin nonce");
        }
    }

    public function test_el_aviso_report_uri_se_asienta_sin_query_ni_muestra(): void
    {
        $this->useCspLog();

        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
            'csp-report' => [
                'document-uri' => 'https://his.example.com/interpretations?patient_id=77&abrir=12#x',
                'violated-directive' => 'script-src-elem',
                'effective-directive' => 'script-src-elem',
                'blocked-uri' => 'https://evil.example.com:8443/x.js?nombre=Maria%20Lopez',
                'source-file' => 'https://his.example.com/print/receta/5?print=1',
                'line-number' => 229,
                'disposition' => 'report',
                'script-sample' => 'Maria Lopez alergia a penicilina',
            ],
        ]))->assertNoContent();

        $logged = $this->loggedViolations();
        $this->assertSame([[
            'directive' => 'script-src-elem',
            'blocked' => 'https://evil.example.com:8443/x.js',
            'document' => 'https://his.example.com/interpretations',
            'source' => 'https://his.example.com/print/receta/5',
            'line' => 229,
            'disposition' => 'report',
        ]], $logged);
        $this->assertStringNotContainsString('Maria', json_encode($logged));
        $this->assertStringNotContainsString('patient_id', json_encode($logged));
    }

    public function test_el_aviso_report_to_en_lote_y_los_valores_especiales(): void
    {
        $this->useCspLog();

        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode([
            ['type' => 'csp-violation', 'url' => 'https://his.example.com/agenda-qx?fecha=2026-11-09',
                'body' => ['effectiveDirective' => 'script-src-attr', 'blockedURL' => 'inline', 'disposition' => 'report', 'sample' => 'window.print()']],
            ['type' => 'csp-violation', 'url' => 'https://his.example.com/',
                'body' => ['effectiveDirective' => 'img-src', 'blockedURL' => 'blob:https://his.example.com/4b1c-uuid', 'documentURL' => 'https://his.example.com/patients/3']],
            ['type' => 'deprecation', 'body' => ['id' => 'x']],
        ]))->assertNoContent();

        $logged = $this->loggedViolations();
        $this->assertCount(2, $logged);
        $this->assertSame(['script-src-attr', 'inline', 'https://his.example.com/agenda-qx'],
            [$logged[0]['directive'], $logged[0]['blocked'], $logged[0]['document']]);
        $this->assertSame(['img-src', 'blob', 'https://his.example.com/patients/3'],
            [$logged[1]['directive'], $logged[1]['blocked'], $logged[1]['document']]);
        $this->assertStringNotContainsString('window.print', json_encode($logged));
    }

    public function test_el_endpoint_desecha_basura_y_cargas_enormes_sin_csrf(): void
    {
        $this->useCspLog();

        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], 'no es json')->assertNoContent();
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '')->assertNoContent();
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
            'csp-report' => ['violated-directive' => 'img-src', 'blocked-uri' => str_repeat('a', 20000)],
        ]))->assertNoContent();

        $this->assertSame([], $this->loggedViolations());
    }

    public function test_el_endpoint_tiene_throttle_propio(): void
    {
        $this->useCspLog();

        for ($i = 0; $i < 120; $i++) {
            $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '{}')->assertNoContent();
        }
        $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '{}')->assertStatus(429);

        // El throttle del aviso no consume el del login rápido ni el de otras rutas.
        $this->get('/login')->assertOk();
    }
}
