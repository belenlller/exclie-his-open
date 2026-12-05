<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\SterilizationLoad;
use App\Models\SurgicalTray;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pasa a «por esterilizar» las charolas disponibles cuya vigencia ya venció (CEYE, simulacro 2
 * del 18-nov-2026: «una vez caduco, que aparezca que no está disponible y se tiene que
 * esterilizar de nuevo»). La vigencia por método vive en `SterilizationLoad::SHELF_LIFE_DAYS`.
 *
 * La pantalla y `attachTray` ya tratan como caducada a la charola vencida aunque este comando no
 * haya corrido; el comando solo la mueve de estado para que aparezca en «Charolas por esterilizar»
 * y deja el movimiento «caducada» en la bitácora y una fila en `audit_log`.
 *
 * Las charolas sin fecha de esterilización (`sterile_until` nula, las que ya estaban disponibles
 * antes del 18-nov) NO se tocan. Idempotente: la segunda corrida no encuentra nada.
 */
class CaducarCharolas extends Command
{
    protected $signature = 'his:caducar-charolas
        {--simulacro : Solo lista las charolas caducadas, sin cambiar nada}';

    protected $description = 'Pasa a «por esterilizar» las charolas cuya esterilización caducó (vapor 30 días, plasma 365)';

    public function handle(): int
    {
        $caducadas = SurgicalTray::expired()->orderBy('code')->get();

        if ($caducadas->isEmpty()) {
            $this->info('Nada que caducar.');

            return self::SUCCESS;
        }

        $this->table(['Código', 'Método', 'Estéril hasta'], $caducadas->map(fn (SurgicalTray $t) => [
            $t->code, SterilizationLoad::METHODS[$t->sterilization_method] ?? '—', $t->sterile_until->format('d/m/Y H:i'),
        ])->all());

        if ($this->option('simulacro')) {
            $this->warn("SIMULACRO: {$caducadas->count()} charola(s) caducada(s); no se cambió nada.");

            return self::SUCCESS;
        }

        foreach ($caducadas as $tray) {
            DB::transaction(function () use ($tray) {
                $hasta = $tray->sterile_until;
                $metodo = $tray->sterilization_method;
                $tray->changeStatus('por_esterilizar', 'caducada', [
                    'user_id' => null,
                    'sterilization_load_id' => $tray->last_sterilization_load_id,
                    'method' => $metodo,
                    'sterile_until' => $hasta,
                    'notes' => 'Vigencia vencida el '.$hasta->format('d/m/Y H:i').': esterilizar de nuevo.',
                ]);
                AuditLog::create([
                    'user_id' => null,
                    'action' => 'TRAY_EXPIRED',
                    'model_type' => SurgicalTray::class,
                    'model_id' => $tray->id,
                    'description' => "Charola {$tray->code} caducada (estéril hasta {$hasta->format('d/m/Y H:i')}) → por esterilizar",
                ]);
            });
        }

        $this->info("Charolas caducadas pasadas a «por esterilizar»: {$caducadas->count()}");

        return self::SUCCESS;
    }
}
