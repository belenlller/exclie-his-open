<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Recibe los avisos de Content-Security-Policy (§D-2) y los asienta en el canal `csp`.
 *
 * Es público (lo llama el navegador, sin token CSRF) y por eso desconfía: tope de tamaño,
 * throttle por IP en la ruta, y SIN PHI en la bitácora — de cada URL se guarda solo origen
 * y ruta (la query puede traer `patient_id`, folios o nombres), y nunca la muestra de
 * código (`script-sample`), que podría contener datos del expediente.
 *
 * Acepta los dos formatos que mandan los navegadores:
 *  - `report-uri` → `application/csp-report`: `{"csp-report": {...}}` con llaves en kebab-case;
 *  - `report-to`  → `application/reports+json`: `[{"type": "csp-violation", "body": {...}}]`.
 */
class CspReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $raw = $request->getContent();
        if ($raw === '' || strlen($raw) > (int) config('csp.max_report_bytes', 16384)) {
            return response()->noContent();
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response()->noContent();
        }

        foreach ($this->violations($payload) as $violation) {
            Log::channel('csp')->warning('csp-violation', $violation);
        }

        return response()->noContent();
    }

    /** @return list<array<string, mixed>> */
    private function violations(array $payload): array
    {
        if (isset($payload['csp-report']) && is_array($payload['csp-report'])) {
            $r = $payload['csp-report'];

            return [$this->normalize(
                $r['effective-directive'] ?? $r['violated-directive'] ?? null,
                $r['blocked-uri'] ?? null,
                $r['document-uri'] ?? null,
                $r['source-file'] ?? null,
                $r['line-number'] ?? null,
                $r['disposition'] ?? null,
            )];
        }

        if (! array_is_list($payload)) {
            return [];
        }

        $out = [];
        foreach (array_slice($payload, 0, 20) as $report) {
            if (! is_array($report) || ($report['type'] ?? null) !== 'csp-violation' || ! is_array($report['body'] ?? null)) {
                continue;
            }
            $b = $report['body'];
            $out[] = $this->normalize(
                $b['effectiveDirective'] ?? null,
                $b['blockedURL'] ?? null,
                $b['documentURL'] ?? $report['url'] ?? null,
                $b['sourceFile'] ?? null,
                $b['lineNumber'] ?? null,
                $b['disposition'] ?? null,
            );
        }

        return $out;
    }

    private function normalize(mixed $directive, mixed $blocked, mixed $document, mixed $source, mixed $line, mixed $disposition): array
    {
        return [
            'directive' => $this->short($directive),
            'blocked' => $this->stripUrl($blocked),
            'document' => $this->stripUrl($document),
            'source' => $this->stripUrl($source),
            'line' => is_numeric($line) ? (int) $line : null,
            'disposition' => $this->short($disposition),
        ];
    }

    /** `inline`, `eval`, `data`, `blob`… pasan tal cual; de una URL solo quedan origen y ruta. */
    private function stripUrl(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^(data|blob|filesystem):/i', $value, $m)) {
            return strtolower($m[1]);
        }
        if (! str_contains($value, '://')) {
            return $this->short(strtok($value, ':?#') ?: $value);
        }
        $parts = parse_url($value);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $this->short($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? ''));
    }

    private function short(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 200) : null;
    }
}
