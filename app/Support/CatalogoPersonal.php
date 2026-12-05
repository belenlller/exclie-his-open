<?php

namespace App\Support;

use App\Models\AccessProfile;
use App\Models\Anesthesiologist;
use App\Models\Doctor;
use App\Models\Nurse;
use App\Models\Pathologist;
use App\Models\Surgeon;
use App\Models\User;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * UNA SOLA FUENTE DE PERSONAL CLÍNICO (26-oct-2026).
 *
 * El expediente credencializado de Médicos es la verdad sobre un médico; los catálogos que usan
 * las pantallas (cirujanos en AgendaQX y en la nota quirúrgica, anestesiólogos, patólogos) son
 * reflejos suyos. Antes cada alta vivía en su tabla: un médico dado de alta a mano en Médicos no
 * aparecía en la agenda quirúrgica, y uno aprobado desde el registro público entraba a un catálogo
 * pero no a los demás. el responsable del producto: «los médicos que se inscriben son los mismos que van a aparecer
 * en los catálogos de todo el sistema».
 *
 * Aquí se decide a qué catálogo va cada quien y se mantiene el reflejo al día (nombre, cédula,
 * especialidad, activo). Lo llaman el alta/edición de Médicos, la aprobación de solicitudes y la
 * orden `catalogos:sincronizar-medicos` (para poner al día lo que ya existía).
 */
final class CatalogoPersonal
{
    /** El catálogo quirúrgico que le toca a un médico según su clasificación y especialidad. */
    public static function catalogoDe(Doctor $doctor): string
    {
        // Por clasificación o por especialidad: en el catálogo hay anestesiólogos capturados
        // como «especialista» con especialidad «Anestesiología», ya ligados a su catálogo.
        if ($doctor->doctor_type === 'anestesiologo' || preg_match('/anestesi/iu', (string) $doctor->specialty)) {
            return Anesthesiologist::class;
        }
        if (preg_match('/patol[oó]g/iu', (string) $doctor->specialty)) {
            return Pathologist::class;
        }

        return Surgeon::class;
    }

    /**
     * Pone al día el reflejo del médico en su catálogo. Busca por expediente, luego por cédula,
     * luego por nombre (el catálogo quirúrgico se armó a mano antes de credencializar a nadie);
     * si no está, lo crea. Un médico inactivo deja su reflejo inactivo; nunca se borra nada.
     */
    public static function sincronizarMedico(Doctor $doctor, ?int $branchId = null): ?Model
    {
        $clase = self::catalogoDe($doctor);

        // Si cambió de clasificación (p. ej. de especialista a anestesiólogo), el reflejo viejo
        // se apaga: la misma persona no debe ofrecerse en dos listas que no le corresponden.
        foreach ([Surgeon::class, Anesthesiologist::class] as $otra) {
            if ($otra !== $clase) {
                $otra::where('doctor_id', $doctor->id)->where('active', true)->update(['active' => false]);
            }
        }

        if ($clase === Pathologist::class) {
            // Patología no lleva cédula ni expediente ligado en su catálogo: se busca por nombre.
            $patologo = NombrePersona::buscar(Pathologist::all(), $doctor->name) ?? new Pathologist();
            if (! $patologo->exists && ! $doctor->active) {
                return null;
            }
            $patologo->forceFill([
                'name' => $patologo->name ?: $doctor->name,
                'phone' => $patologo->phone ?: $doctor->phone,
                'active' => (bool) $doctor->active,
                'retired_at' => $doctor->active ? null : $patologo->retired_at,
            ])->save();

            return $patologo;
        }

        $miembro = $clase::where('doctor_id', $doctor->id)->first()
            ?? ($doctor->professional_id ? $clase::where('professional_id', $doctor->professional_id)->first() : null)
            ?? NombrePersona::buscar($clase::whereNull('doctor_id')->get(), $doctor->name)
            ?? new $clase();

        // Un médico dado de baja que nunca estuvo en el catálogo no se agrega sólo para apagarlo.
        if (! $miembro->exists && ! $doctor->active) {
            return null;
        }

        $miembro->forceFill([
            // El expediente manda: si en Médicos se corrige el nombre, la agenda lo dice igual.
            'name' => $doctor->name,
            'specialty' => $doctor->specialty ?: ($miembro->specialty ?: ($clase === Anesthesiologist::class ? 'Anestesiología' : null)),
            'professional_id' => $doctor->professional_id ?: $miembro->professional_id,
            'doctor_id' => $doctor->id,
            'branch_id' => $miembro->exists ? $miembro->branch_id : $branchId,
            'active' => (bool) $doctor->active,
        ])->save();

        return $miembro;
    }

    /**
     * La cuenta de acceso de una persona aprobada desde el registro público.
     *
     * Si ya hay un usuario con ese correo, se liga ese (no se duplica ni se le cambia nada). Si
     * no, se crea con el puesto que le corresponde y una contraseña TEMPORAL, que se devuelve para
     * que el administrador la entregue una sola vez; la persona la cambia en Configuración ›
     * Contraseña. La contraseña no se guarda en ningún lado más que como hash.
     *
     * @return array{0: User, 1: ?string} [usuario, contraseña temporal o null si ya existía]
     */
    public static function cuentaPara(string $kind, string $nombre, string $correo, ?string $cedula, ?int $branchId): array
    {
        $existente = User::where('email', $correo)->first();
        if ($existente) {
            return [$existente, null];
        }

        [$rol, $perfil] = match ($kind) {
            'enfermeria' => [UserRole::ENFERMERIA, 'Enfermería (recuperación y hospitalaria)'],
            default => [UserRole::MEDICO, 'Médico especialista'],
        };

        $temporal = self::contrasenaTemporal();

        $usuario = new User();
        $usuario->forceFill([
            'name' => $nombre,
            'email' => $correo,
            'password' => Hash::make($temporal),
            'role' => $rol,
            'access_profile_id' => AccessProfile::where('name', $perfil)->value('id'),
            'branch_id' => $branchId,
            'professional_id' => $cedula,
            'active' => true,
            'is_demo' => false,
            'show_kpis' => false,
        ])->save();

        return [$usuario, $temporal];
    }

    /** Legible al dictarla por teléfono: sin 0/O ni 1/l/I. */
    private static function contrasenaTemporal(): string
    {
        $alfabeto = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $s = '';
        for ($i = 0; $i < 10; $i++) {
            $s .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
        }

        return substr($s, 0, 5).'-'.substr($s, 5);
    }
}
