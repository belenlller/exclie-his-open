<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Concerns\Sealable;
use App\Models\DocumentSeal;
use App\Services\DocumentSealService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Console\Command;

/**
 * Verifica la cadena tamper-evident de document_seals de punta a punta y FALLA
 * RUIDOSAMENTE (exit != 0) ante cualquier ruptura. Cierra el hueco de que la
 * cadena SHA-256 encadenada (prev_hash) se generaba pero jamás se comprobaba:
 * un DELETE/UPDATE en un sello quedaba invisible.
 *
 * Dos comprobaciones por sello, en orden de id (= orden de creación):
 *   1. Eslabón: prev_hash almacenado == seal_hash del sello anterior. Un sello
 *      borrado en medio, reordenado o insertado rompe este enlace.
 *   2. Integridad: recalcula el seal_hash esperado desde los campos guardados
 *      (misma fórmula que DocumentSealService::seal) y lo compara con el guardado.
 *      Editar content_hash, signed_by, sealed_at, etc. lo rompe.
 *   3. Contenido: el sello MÁS RECIENTE de cada documento contra lo que el documento dice hoy
 *      (`Sealable::sealPayload()`). Sin esto, un UPDATE directo a una nota finalizada dejaba la
 *      cadena intacta y nadie lo veía: 1 y 2 protegen los sellos, no los documentos.
 *      Un documento sellado que ya no existe también se reporta. Los tipos que no implementan
 *      Sealable (p. ej. sellos de prueba) se cuentan aparte y no se comparan.
 *      Excepción: un documento que la purga de datos de prueba nombró en su asiento de
 *      audit_log (`documentos_sellados`) se cuenta como retirado, no como ruptura. Una ausencia
 *      que nadie registró sigue rompiendo; si hubo una purga anterior a que enumerara sus
 *      documentos, se dice como posible causa, sin darla por buena. Sólo cuentan los asientos
 *      que escribió la orden (`PurgeTestData::LLAVES_DEL_ASIENTO`); los demás se listan aparte.
 *
 * Pensado para correr programado (scheduler, ver routes/console.php) y en CI:
 * el exit code != 0 detiene el pipeline y deja el fallo en la salida.
 */
class VerifySeals extends Command
{
    protected $signature = 'seals:verify {--json : Salida legible por máquina}';

    protected $description = 'Recorre la cadena de document_seals y falla si algún eslabón está roto (integridad NOM-024)';

    public function handle(DocumentSealService $sealer): int
    {
        $breaks = [];
        $checked = 0;
        $prevSealHash = null;
        $latestByDocument = [];

        // orderBy id: la cadena se construye anexando (seal() toma el último por id).
        DocumentSeal::orderBy('id')->each(function (DocumentSeal $seal) use (&$breaks, &$checked, &$prevSealHash, &$latestByDocument, $sealer): void {
            $checked++;
            // Recorrido ascendente: al final queda el último sello de cada documento.
            $latestByDocument[$seal->sealable_type.'#'.$seal->sealable_id] = $seal;

            // 1. Enlace con el sello anterior.
            if ($seal->prev_hash !== $prevSealHash) {
                $breaks[] = [
                    'seal_id' => $seal->id,
                    'tipo' => 'eslabon_roto',
                    'detalle' => sprintf(
                        'prev_hash guardado (%s) != seal_hash del sello anterior (%s): falta un sello, fue reordenado o insertado.',
                        $this->short($seal->prev_hash),
                        $this->short($prevSealHash),
                    ),
                ];
            }

            // 2. Integridad del propio sello (recálculo).
            $expected = $sealer->expectedSealHash($seal, $prevSealHash);
            if (! hash_equals($expected, (string) $seal->seal_hash)) {
                $breaks[] = [
                    'seal_id' => $seal->id,
                    'tipo' => 'sello_alterado',
                    'detalle' => sprintf(
                        'seal_hash recalculado (%s) != guardado (%s): un campo sellado fue modificado.',
                        $this->short($expected),
                        $this->short($seal->seal_hash),
                    ),
                ];
            }

            $prevSealHash = $seal->seal_hash;
        });

        // 3. Contenido de cada documento contra su último sello.
        $documents = 0;
        $skipped = 0;
        $retired = [];
        [$purged, $legacyPurges, $ignoredPurges] = $this->purgedDocuments();
        foreach ($latestByDocument as $seal) {
            $class = $seal->sealable_type;
            if (! class_exists($class) || ! is_subclass_of($class, Model::class) || ! is_subclass_of($class, Sealable::class)) {
                $skipped++;

                continue;
            }

            $document = $class::query()->withoutGlobalScopes()->find($seal->sealable_id);
            $key = $class.'#'.$seal->sealable_id;
            if (! $document && isset($purged[$key])) {
                $retired[] = sprintf('%s #%s (purga de datos de prueba, audit_log #%s)', class_basename($class), $seal->sealable_id, $purged[$key]);

                continue;
            }

            $documents++;
            if (! $document) {

                $hint = $legacyPurges
                    ->filter(fn (AuditLog $log) => $seal->sealed_at === null || $log->created_at >= $seal->sealed_at)
                    ->map(fn (AuditLog $log) => sprintf('audit_log #%s del %s', $log->id, $log->created_at?->toDateString()))
                    ->join(', ');

                $breaks[] = [
                    'seal_id' => $seal->id,
                    'tipo' => 'documento_ausente',
                    'detalle' => sprintf('%s #%s estaba sellado y ya no existe.', class_basename($class), $seal->sealable_id)
                        .($hint !== '' ? " Posible causa, sin confirmar: purga de datos de prueba anterior a que nombrara sus documentos sellados ({$hint})."
                            ." Si se confirma, se deja constancia con `php artisan seals:atestiguar-retiro {$seal->id} --purga=<id>`." : ''),
                ];

                continue;
            }

            if (! $sealer->matches((string) $seal->content_hash, $document->sealPayload())) {
                $breaks[] = [
                    'seal_id' => $seal->id,
                    'tipo' => 'contenido_alterado',
                    'detalle' => sprintf(
                        '%s #%s ya no coincide con lo que se selló el %s: el documento finalizado fue modificado.',
                        class_basename($class),
                        $seal->sealable_id,
                        $seal->sealed_at?->toIso8601String() ?? '¿?',
                    ),
                ];
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'ok' => $breaks === [],
                'checked' => $checked,
                'documents' => $documents,
                'skipped' => $skipped,
                'retired' => $retired,
                'ignored_purges' => $ignoredPurges,
                'breaks' => $breaks,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        if (! $this->option('json')) {
            foreach ($retired as $line) {
                $this->line("  retirado: {$line}");
            }
            foreach ($ignoredPurges as $id) {
                $this->line("  sin considerar: asiento #{$id} (TEST_DATA_PURGED que no escribió la orden de purga)");
            }
        }

        if ($breaks !== []) {
            if (! $this->option('json')) {
                $this->error("CADENA DE SELLOS ROTA: {$checked} sellos revisados, ".count($breaks).' ruptura(s).');
                foreach ($breaks as $b) {
                    $this->line("  [sello #{$b['seal_id']}] {$b['tipo']}: {$b['detalle']}");
                }
            }

            return self::FAILURE;
        }

        if (! $this->option('json')) {
            $this->info("Cadena de sellos íntegra: {$checked} sello(s) verificado(s); {$documents} documento(s) coinciden con su sello".($retired ? '; '.count($retired).' retirado(s) por la purga de datos de prueba' : '').($skipped ? " ({$skipped} sin contrato Sealable, no comparados)" : '').'.');
        }

        return self::SUCCESS;
    }

    /**
     * Lo que las purgas de datos de prueba dejaron dicho en audit_log.
     *
     * @return array{0: array<string, int>, 1: \Illuminate\Support\Collection<int, AuditLog>, 2: array<int, int>}
     *               [`Clase#id` => id del asiento, purgas que no enumeraban sus documentos,
     *                asientos con la misma acción que no escribió la orden]
     */
    private function purgedDocuments(): array
    {
        $purged = [];
        $legacy = collect();
        $ignored = [];

        foreach (AuditLog::where('action', 'TEST_DATA_PURGED')->orderBy('id')->get() as $log) {
            $values = $log->new_values ?? [];

            // Sólo cuenta lo que escribió la orden de purga. Un asiento con la misma acción escrito
            // por otro camino (el 21-oct-2026, por una cotización borrada aparte de la orden) no
            // retira documentos ni explica una ausencia, y aun así se citaba como causa.
            if (array_diff(PurgeTestData::LLAVES_DEL_ASIENTO, array_keys($values)) !== []) {
                $ignored[] = $log->id;

                continue;
            }

            if (! array_key_exists('documentos_sellados', $values)) {
                // Purga vieja: los documentos se van en cascada con la paciente, así que una que
                // no borró pacientes no se llevó ninguno.
                if (! empty($values['pacientes'])) {
                    $legacy->push($log);
                }

                continue;
            }
            foreach ((array) $values['documentos_sellados'] as $key) {
                $purged[(string) $key] = $log->id;
            }
        }

        // Purgas viejas cuya causa una persona ya confirmó (`seals:atestiguar-retiro`). Se vuelve a
        // exigir que la purga citada sea una de las viejas de la orden: un asiento de constancia
        // que cite cualquier otra cosa no retira nada.
        $legacyIds = $legacy->pluck('id')->all();
        foreach (AuditLog::where('action', AttestSealedDocumentRetirement::ACCION)->orderBy('id')->get() as $log) {
            $values = $log->new_values ?? [];
            if (isset($values['documento'], $values['purga']) && in_array((int) $values['purga'], $legacyIds, true)) {
                $purged[(string) $values['documento']] = "{$values['purga']}, constancia en audit_log #{$log->id}";
            }
        }

        return [$purged, $legacy, $ignored];
    }

    private function short(?string $hash): string
    {
        return $hash === null ? 'GENESIS/null' : substr($hash, 0, 12).'…';
    }
}
