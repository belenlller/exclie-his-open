<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Concerns\Sealable;
use App\Models\DocumentSeal;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DEJA CONSTANCIA de que un documento sellado que ya no existe se fue con una purga de datos de
 * prueba VIEJA, de las que todavía no nombraban sus documentos sellados (05-nov-2026).
 *
 * ── POR QUÉ ──────────────────────────────────────────────────────────────────────────────
 * Desde que la clínica corre en el servidor, `seals:verify` se ejecuta cada noche y desde el
 * 02-nov reporta CRITICAL: «documento_ausente: Interpretation #2». La cadena está íntegra (los 3
 * sellos cuadran, sin desfase de fechas); lo único que falla es ese documento, sellado el
 * 03-sep (beta test) y borrado al día siguiente por la purga de datos de prueba audit_log #404,
 * que todavía no anotaba qué documentos sellados se llevaba. El verificador lo sugiere como
 * «posible causa, sin confirmar» y, a propósito, no lo da por bueno solo.
 *
 * Esta orden es el paso que faltaba: una PERSONA confirma la causa y queda escrito. No toca
 * sellos ni documentos: agrega un asiento a `audit_log` (append-only) que `seals:verify`
 * reconoce, y solo si se cumple TODO esto:
 *  · el sello existe y su documento (de un tipo sellable) ya no existe;
 *  · la purga citada es de la orden (`TEST_DATA_PURGED` con sus llaves), es vieja (sin
 *    `documentos_sellados`), sí borró pacientes y ocurrió DESPUÉS del sello;
 *  · el sello es de antes de que la clínica declarara datos reales (`clinic_live`): después de
 *    esa fecha ninguna purga de prueba puede explicar una ausencia;
 *  · nadie lo había atestiguado ya.
 * Sin `--confirmar` solo muestra lo que escribiría.
 */
class AttestSealedDocumentRetirement extends Command
{
    public const ACCION = 'SEALED_DOCUMENT_RETIREMENT_ATTESTED';

    protected $signature = 'seals:atestiguar-retiro
        {sello : id del sello (document_seals) cuyo documento ya no existe}
        {--purga= : id del asiento TEST_DATA_PURGED que se lo llevó}
        {--autorizo= : nombre de quien autoriza la constancia}
        {--motivo= : por qué se sabe que fue esa purga}
        {--confirmar : escribe el asiento; sin esto solo muestra lo que haría}';

    protected $description = 'Deja constancia en audit_log de que un documento sellado ausente se fue con una purga vieja de datos de prueba';

    public function handle(): int
    {
        $seal = DocumentSeal::find((int) $this->argument('sello'));
        if (! $seal) {
            return $this->negar('No existe ese sello.');
        }

        $class = $seal->sealable_type;
        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || ! is_subclass_of($class, Sealable::class)) {
            return $this->negar("El sello #{$seal->id} no es de un documento sellable ({$class}).");
        }
        if ($class::query()->withoutGlobalScopes()->find($seal->sealable_id)) {
            return $this->negar(class_basename($class)." #{$seal->sealable_id} sí existe: no hay nada que atestiguar.");
        }

        $clave = $class.'#'.$seal->sealable_id;
        if (AuditLog::where('action', self::ACCION)->get()->contains(fn ($l) => ($l->new_values['documento'] ?? null) === $clave)) {
            return $this->negar("El retiro de {$clave} ya está atestiguado.");
        }

        $purga = AuditLog::find((int) $this->option('purga'));
        $valores = $purga?->new_values ?? [];
        if (! $purga || $purga->action !== 'TEST_DATA_PURGED' || array_diff(PurgeTestData::LLAVES_DEL_ASIENTO, array_keys($valores)) !== []) {
            return $this->negar('La purga citada no es un asiento TEST_DATA_PURGED escrito por la orden de purga.');
        }
        if (array_key_exists('documentos_sellados', $valores)) {
            return $this->negar("La purga #{$purga->id} ya nombra sus documentos sellados y {$clave} no está entre ellos.");
        }
        if (empty($valores['pacientes'])) {
            return $this->negar("La purga #{$purga->id} no borró pacientes: no pudo llevarse un documento en cascada.");
        }
        if ($seal->sealed_at && $purga->created_at && $purga->created_at->lt($seal->sealed_at)) {
            return $this->negar("La purga #{$purga->id} es anterior al sello: no pudo llevarse ese documento.");
        }

        // Desde cuándo hay datos reales: la fecha en que se creó el ajuste, si está encendido
        // (mismo criterio que la migración compensatoria del 04-nov).
        $enVivo = \App\Support\ClinicMode::esReal()
            ? DB::table('settings')->where('key', \App\Support\ClinicMode::AJUSTE)->value('created_at')
            : null;
        if ($enVivo && $seal->sealed_at && $seal->sealed_at->gte(Carbon::parse($enVivo))) {
            return $this->negar("El sello es del {$seal->sealed_at->toDateTimeString()}, después de que la clínica declaró datos reales: una purga de prueba no lo explica.");
        }

        $autorizo = trim((string) $this->option('autorizo'));
        $motivo = trim((string) $this->option('motivo'));
        if (mb_strlen($autorizo) < 3 || mb_strlen($motivo) < 10) {
            return $this->negar('Hacen falta --autorizo (quién) y --motivo (por qué, al menos 10 caracteres).');
        }

        $descripcion = sprintf(
            'Se atestigua que %s #%s (sello #%d del %s) fue retirado por la purga de datos de prueba audit_log #%d del %s. Autorizó: %s. Motivo: %s',
            class_basename($class), $seal->sealable_id, $seal->id, $seal->sealed_at?->toDateTimeString() ?? '¿?',
            $purga->id, $purga->created_at?->toDateTimeString() ?? '¿?', $autorizo, $motivo,
        );

        $this->line($descripcion);
        if (! $this->option('confirmar')) {
            $this->warn('Ensayo: no se escribió nada. Repite con --confirmar para dejar la constancia.');

            return self::SUCCESS;
        }

        $log = AuditLog::create([
            'action' => self::ACCION,
            'description' => $descripcion,
            'model_type' => $class,
            'model_id' => $seal->sealable_id,
            'new_values' => [
                'sello' => $seal->id,
                'documento' => $clave,
                'purga' => $purga->id,
                'autorizo' => $autorizo,
                'motivo' => $motivo,
            ],
        ]);
        $this->info("Constancia escrita: audit_log #{$log->id}. `seals:verify` lo contará como retirado.");

        return self::SUCCESS;
    }

    private function negar(string $motivo): int
    {
        $this->error($motivo.' No se escribió nada.');

        return self::FAILURE;
    }
}
