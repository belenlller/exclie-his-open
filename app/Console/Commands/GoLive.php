<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SurgicalTray;
use App\Models\User;
use App\Support\CatalogoPersonal;
use App\Support\ClinicMode;
use Database\Seeders\ClinicaDemoDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * PASO A PRODUCCIÓN de la clínica (26-oct-2026): «esto deja de ser un demo».
 *
 * Retira lo que sembró la demostración y que en uso real estorba o es una puerta abierta, y
 * enciende `clinic_live`, que cierra las cuentas de demostración y los accesos rápidos.
 *
 *  · Cuentas `is_demo`: inactivas (además del cierre que ya hace `clinic_live`).
 *  · Expedientes laborales ficticios: baja con fecha y motivo (no salen en checador ni nómina).
 *  · Equipo quirúrgico ficticio (por CÉDULA): inactivo en Médicos y en su catálogo.
 *  · Proveedor ficticio inactivo; datos bancarios «de demostración» de proveedores, vaciados.
 *  · Charolas de ejemplo del sistema (`provisional`): inactivas.
 *  · Filas « *@» (duplicados de demostración): inactivas; el único quirófano sólo pierde la marca.
 *
 * NO BORRA NADA: todo es una baja reversible y queda en la bitácora. Los catálogos de la clínica
 * (servicios, insumos, precios, médicos reales) no se tocan. Ensayo por defecto; `--ejecutar`
 * escribe. Una vez encendida la compuerta, la orden no vuelve a correr.
 */
class GoLive extends Command
{
    protected $signature = 'his:pasar-a-produccion {--ejecutar : Escribe los cambios (sin esta bandera sólo enumera)}';

    protected $description = 'Retira los datos de demostración y declara que la base ya es de uso real (clinic_live)';

    /** Catálogos donde la demostración dejó filas con el sufijo « *@» (todas con `name` y `active`). */
    private const TABLAS_MARCADAS = [
        'branches', 'modalities', 'payers', 'study_types', 'beds', 'operating_rooms', 'equipment',
        'suppliers', 'surgeons', 'anesthesiologists', 'nurses', 'doctors',
    ];

    public function handle(): int
    {
        if (ClinicMode::esReal()) {
            $this->info('La clínica ya está en uso real (`clinic_live`). Nada que hacer.');

            return self::SUCCESS;
        }

        $ejecutar = (bool) $this->option('ejecutar');
        $hoy = now()->toDateString();

        $correosDemo = User::where('is_demo', true)->pluck('email');
        $nombresDemo = collect(ClinicaDemoDataSeeder::USUARIOS)->pluck(1)
            ->concat(collect(ClinicaDemoDataSeeder::PERSONAL_EXTRA)->pluck(0))->unique()->values();
        $cedulasDemo = collect(ClinicaDemoDataSeeder::EQUIPO_QUIRURGICO)->pluck(3);

        $resumen = [];
        DB::beginTransaction();
        try {
            $resumen['Cuentas de demostración'] = User::where('is_demo', true)->where('active', true)->update(['active' => false]);

            $resumen['Expedientes laborales ficticios'] = Employee::whereIn('nombre', $nombresDemo)->where('activo', true)
                ->update(['activo' => false, 'fecha_baja' => $hoy, 'motivo_baja' => 'Expediente de demostración (paso a producción)']);

            $medicos = Doctor::whereIn('professional_id', $cedulasDemo)->where('active', true)->get();
            foreach ($medicos as $doctor) {
                $doctor->forceFill(['active' => false])->save();
                CatalogoPersonal::sincronizarMedico($doctor);
            }
            $resumen['Médicos ficticios'] = $medicos->count();
            $resumen['Personal quirúrgico ficticio'] = collect(ClinicaDemoDataSeeder::EQUIPO_QUIRURGICO)
                ->sum(fn ($e) => $e[0]::where('professional_id', $e[3])->where('active', true)->update(['active' => false]));

            $resumen['Proveedor ficticio'] = Supplier::where('name', ClinicaDemoDataSeeder::PROVEEDOR_DEMO)->where('active', true)->update(['active' => false]);
            $resumen['Datos bancarios de demostración'] = Supplier::where('bank_is_demo', true)->update([
                'bank_name' => null, 'bank_account_holder' => null, 'bank_account' => null,
                'bank_clabe' => null, 'bank_reference' => null, 'bank_is_demo' => false,
            ]);

            $resumen['Charolas de ejemplo'] = SurgicalTray::where('provisional', true)->where('active', true)->update(['active' => false]);

            // Filas « *@»: los duplicados de demostración capturados a mano en la base de la
            // clínica (no los siembra ningún seeder). Se apagan, no se borran. El único
            // quirófano activo es la excepción: lleva las cirugías reales, así que sólo pierde la
            // marca.
            $marcadas = 0;
            foreach (self::TABLAS_MARCADAS as $tabla) {
                $filas = DB::table($tabla)->where('name', 'like', '% *@')->get(['id', 'name']);
                foreach ($filas as $fila) {
                    if ($tabla === 'operating_rooms' && DB::table($tabla)->where('active', true)->count() <= 1) {
                        DB::table($tabla)->where('id', $fila->id)->update(['name' => trim(substr($fila->name, 0, -2))]);
                    } elseif ($tabla === 'doctors') {
                        $doctor = Doctor::find($fila->id);
                        $doctor->forceFill(['active' => false])->save();
                        CatalogoPersonal::sincronizarMedico($doctor);
                    } else {
                        DB::table($tabla)->where('id', $fila->id)->update(['active' => false]);
                    }
                    $marcadas++;
                }
            }
            $resumen['Filas de demostración « *@»'] = $marcadas;

            if ($ejecutar) {
                // Fuera del ensayo: `Setting` guarda un caché en memoria que el rollback no deshace.
                Setting::set(ClinicMode::AJUSTE, true);
            }

            AuditLog::create([
                'action' => 'CLINIC_WENT_LIVE',
                'description' => 'Paso a producción: '.collect($resumen)->map(fn ($n, $k) => "$k: $n")->join('; ')
                    .'. Compuerta `clinic_live` encendida. Cuentas demo cerradas: '.$correosDemo->join(', ').'.',
            ]);

            $ejecutar ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['Qué', 'Registros'], collect($resumen)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line($ejecutar
            ? 'Hecho: la clínica quedó en USO REAL. Las cuentas de demostración ya no entran.'
            : 'ENSAYO: no se escribió nada. Repite con --ejecutar.');

        return self::SUCCESS;
    }
}
