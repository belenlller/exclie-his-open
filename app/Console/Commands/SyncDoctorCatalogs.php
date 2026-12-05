<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Support\CatalogoPersonal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * PONE AL DÍA los catálogos de cirujanos / anestesiólogos / patólogos desde Médicos (26-oct-2026).
 *
 * Desde hoy el alta y la edición en Médicos mantienen el reflejo solas (`CatalogoPersonal`). Esta
 * orden es para lo que ya existía: médicos dados de alta a mano que nunca entraron a la agenda
 * quirúrgica, o nombres corregidos en Médicos que la agenda seguía mostrando con el error.
 *
 * Ensayo por defecto; `--ejecutar` escribe. Idempotente: correrla dos veces no cambia nada la
 * segunda. Nunca borra: un médico inactivo sólo deja inactivo su reflejo.
 */
class SyncDoctorCatalogs extends Command
{
    protected $signature = 'catalogos:sincronizar-medicos {--ejecutar : Escribe los cambios (sin esta bandera sólo enumera)}';

    protected $description = 'Refleja cada médico de Médicos en el catálogo quirúrgico que le corresponde';

    public function handle(): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $filas = [];

        DB::beginTransaction();
        try {
            foreach (Doctor::orderBy('id')->get() as $doctor) {
                $clase = CatalogoPersonal::catalogoDe($doctor);
                $antes = $clase::where('doctor_id', $doctor->id)->first()?->only(['id', 'name', 'professional_id', 'active']);
                $miembro = CatalogoPersonal::sincronizarMedico($doctor);
                $despues = $miembro?->only(['id', 'name', 'professional_id', 'active']);

                if ($antes != $despues) {
                    $filas[] = [
                        $doctor->id,
                        class_basename($clase),
                        $antes ? "#{$antes['id']}" : '—',
                        $despues ? "#{$despues['id']}".($despues['active'] ? '' : ' (inactivo)') : '—',
                        $antes ? 'actualiza' : 'agrega',
                    ];
                }
            }

            if ($ejecutar && $filas) {
                AuditLog::create([
                    'action' => 'DOCTOR_CATALOGS_SYNCED',
                    'description' => sprintf('Catálogos quirúrgicos puestos al día desde Médicos: %d cambio(s).', count($filas)),
                ]);
            }

            $ejecutar ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        if (! $filas) {
            $this->info('Nada que poner al día: cada médico ya está en su catálogo.');

            return self::SUCCESS;
        }

        $this->table(['Médico', 'Catálogo', 'Antes', 'Después', 'Acción'], $filas);
        $this->line($ejecutar ? 'Hecho.' : 'ENSAYO: no se escribió nada. Repite con --ejecutar.');

        return self::SUCCESS;
    }
}
