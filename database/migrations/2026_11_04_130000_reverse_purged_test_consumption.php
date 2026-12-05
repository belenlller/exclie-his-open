<?php

use App\Models\AuditLog;
use App\Services\MaterialLotService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ASIENTO COMPENSATORIO de los consumos de procedimientos DE PRUEBA que se purgaron (hallazgo del
 * 04-nov-2026, auditoría con consulta de solo lectura en PROD).
 *
 * Los procedimientos #6 (03-sep, beta test) y #12 (19-oct, demo) consumieron insumos; después la
 * purga de datos de prueba (`TEST_DATA_PURGED`, audit_log #404 y #572/#573) borró sus pacientes y
 * estudios, pero NO devolvió lo que salió del almacén: la salida vive en `material_entries` ligada
 * al estudio solo por la nota. Resultado: 7 productos con existencia de menos (8 renglones).
 *
 * Qué se compensa, y nada más: salidas con la nota EXACTA del quirófano («Consumo en procedimiento
 * #N»), de un estudio que YA NO EXISTE, registradas ANTES de pasar a producción (`clinic_live`).
 * Un estudio real nunca se borra (NOM-004), así que eso solo puede ser dato de prueba purgado.
 *
 * ADITIVO: no se borra ni se edita la salida original. Se agrega una ENTRADA por la misma cantidad
 * cuya nota dice a qué renglón compensa, se suma a la existencia y al lote (FEFO inverso), y queda
 * en audit_log. Idempotente: un renglón ya compensado no se vuelve a compensar. Sin `clinic_live`
 * (una instalación de demostración) no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('material_entries') || ! Schema::hasTable('studies') || ! Schema::hasTable('settings')) {
            return;
        }
        $enVivo = DB::table('settings')->where('key', 'clinic_live')->value('created_at');
        if (! $enVivo) {
            return;
        }

        $salidas = DB::table('material_entries')
            ->where('quantity', '<', 0)
            ->where('notes', 'like', 'Consumo en procedimiento #%')
            ->where('created_at', '<', $enVivo)
            ->orderBy('id')->get();

        $compensados = [];
        foreach ($salidas as $s) {
            if (! preg_match('/^Consumo en procedimiento #(\d+)$/', (string) $s->notes, $m)) {
                continue; // solo la nota exacta del quirófano
            }
            $estudio = (int) $m[1];
            $marca = "compensa material_entries #{$s->id}";
            if (DB::table('studies')->where('id', $estudio)->exists()
                || DB::table('material_entries')->where('notes', 'like', "%{$marca}")->exists()) {
                continue;
            }

            $cantidad = round(-(float) $s->quantity, 2);
            DB::transaction(function () use ($s, $estudio, $cantidad, $marca) {
                DB::table('material_entries')->insert([
                    'material_id' => $s->material_id,
                    'branch_id' => $s->branch_id,
                    'warehouse_id' => $s->warehouse_id ?? null,
                    'quantity' => $cantidad,
                    'notes' => "Reverso del consumo del procedimiento de prueba #{$estudio} (purgado) — {$marca}",
                    'entry_date' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $stock = DB::table('material_stock')->where('material_id', $s->material_id)->where('branch_id', $s->branch_id)->first();
                if ($stock) {
                    DB::table('material_stock')->where('id', $stock->id)
                        ->update(['quantity' => round((float) $stock->quantity + $cantidad, 2), 'updated_at' => now()]);
                } else {
                    DB::table('material_stock')->insert(['material_id' => $s->material_id, 'branch_id' => $s->branch_id,
                        'quantity' => $cantidad, 'created_at' => now(), 'updated_at' => now()]);
                }
                app(MaterialLotService::class)->returnToLots((int) $s->material_id, (int) $s->branch_id, $cantidad);
            });
            $compensados[] = ['entrada' => (int) $s->id, 'estudio' => $estudio, 'material_id' => (int) $s->material_id, 'cantidad' => $cantidad];
        }

        if ($compensados !== [] && Schema::hasTable('audit_log')) {
            AuditLog::create([
                'user_id' => null,
                'action' => 'INVENTORY_TEST_CONSUMPTION_REVERSED',
                'model_type' => 'App\\Models\\MaterialEntry',
                'description' => mb_substr('Asiento compensatorio: consumos de procedimientos de prueba purgados (#'
                    .implode(', #', array_unique(array_column($compensados, 'estudio'))).') regresan al almacén. Compensa material_entries #'
                    .implode(', #', array_column($compensados, 'entrada')).'.', 0, 2000),
                'new_values' => ['compensados' => $compensados],
            ]);
        }
    }

    public function down(): void
    {
        // Un asiento de almacén no se deshace borrándolo: si hiciera falta, se compensa con otro.
    }
};
