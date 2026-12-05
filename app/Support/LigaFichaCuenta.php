<?php

namespace App\Support;

use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Surgeon;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * A QUÉ CUENTA SE LIGA UNA FICHA DE CIRUJANO O DE ANESTESIÓLOGO (1-dic-2026).
 *
 * La liga `surgeons.user_id` / `anesthesiologists.user_id` decide quién ve el procedimiento:
 * AgendaQX la copia a `studies.radiologist_id` (médico responsable) y `Study::scopeAssignedTo`
 * la lee para el equipo quirúrgico. Hasta hoy la ponía quien capturaba: el selector «Vincular
 * a usuario» de Catálogos aceptaba cualquier cuenta, y al aprobar una solicitud de registro se
 * ligaba la cuenta que tuviera EL CORREO de la solicitud. El 29-nov una solicitud llegó con el
 * correo de un administrador: la ficha del médico quedó ligada a esa cuenta, sus cirugías
 * nacieron a nombre del administrador y el médico no las veía.
 *
 * La regla, desde hoy, es una sola y no depende de quién guarda:
 *  · la ficha se liga a la cuenta ACTIVA cuya cédula (`users.professional_id`) es la de la
 *    ficha, comparando sin espacios ni mayúsculas;
 *  · si ninguna cuenta activa tiene esa cédula, o la ficha no tiene cédula, queda sin ligar;
 *  · si hay más de una, no adivina: se queda con la que ya tenía si es una de ellas y, si no,
 *    sin ligar.
 * La aplica el modelo al guardar la ficha (`LigaCuentaPorCedula`) y la vuelve a aplicar
 * `User` cuando una cuenta nace, cambia de cédula o se reactiva. Todo cambio de liga queda en
 * `audit_log` (`STAFF_ACCOUNT_LINK`) con la cuenta anterior y la nueva, por id.
 *
 * Enfermería no entra: su ficha no decide quién ve un procedimiento.
 */
final class LigaFichaCuenta
{
    public const UNICA = 'unica';

    public const NINGUNA = 'ninguna';

    public const AMBIGUA = 'ambigua';

    public const SIN_CEDULA = 'sin_cedula';

    /** Catálogos a los que aplica la regla. */
    public const CATALOGOS = [Surgeon::class, Anesthesiologist::class];

    /** Motivo que acompaña a la bitácora mientras corre un proceso (p. ej. el comando de corrección). */
    private static ?string $motivo = null;

    /** Cédula comparable: sin espacios (incluidos los no separables) y en mayúsculas. */
    public static function normalizar(?string $cedula): string
    {
        return mb_strtoupper((string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', '', (string) $cedula));
    }

    /** Cuentas activas con cédula capturada (id y cédula; la tabla es chica). */
    public static function cuentasActivas(): Collection
    {
        return User::query()
            ->where('active', true)
            ->whereNotNull('professional_id')
            ->where('professional_id', '!=', '')
            ->get(['id', 'professional_id']);
    }

    /**
     * Qué cuentas activas tienen esta cédula.
     *
     * @return array{estado: string, user_id: ?int, candidatas: list<int>}
     */
    public static function resolver(?string $cedula, ?Collection $cuentas = null): array
    {
        $clave = self::normalizar($cedula);
        if ($clave === '') {
            return ['estado' => self::SIN_CEDULA, 'user_id' => null, 'candidatas' => []];
        }

        $candidatas = ($cuentas ?? self::cuentasActivas())
            ->filter(fn ($u) => self::normalizar($u->professional_id) === $clave)
            ->map(fn ($u) => (int) $u->id)
            ->sort()
            ->values()
            ->all();

        return match (count($candidatas)) {
            0 => ['estado' => self::NINGUNA, 'user_id' => null, 'candidatas' => []],
            1 => ['estado' => self::UNICA, 'user_id' => $candidatas[0], 'candidatas' => $candidatas],
            default => ['estado' => self::AMBIGUA, 'user_id' => null, 'candidatas' => $candidatas],
        };
    }

    /**
     * La cuenta que le corresponde a una ficha con esta cédula, sabiendo cuál tiene (o cuál se
     * le quiere poner). Con varias candidatas solo se respeta la actual si es una de ellas.
     *
     * @return array{estado: string, user_id: ?int, candidatas: list<int>, destino: ?int}
     */
    public static function destino(?string $cedula, ?int $actual, ?Collection $cuentas = null): array
    {
        $r = self::resolver($cedula, $cuentas);
        $r['destino'] = match ($r['estado']) {
            self::UNICA => $r['user_id'],
            self::AMBIGUA => in_array($actual, $r['candidatas'], true) ? $actual : null,
            default => null,
        };

        return $r;
    }

    /**
     * Una cuenta nació, cambió de cédula o se reactivó: se revisan las fichas con su cédula
     * (la nueva y la anterior) y las que ya estaban ligadas a ella. Cada ficha se guarda con
     * la cuenta que le toca y el modelo deja la bitácora.
     */
    public static function alCambiarCuenta(User $cuenta): void
    {
        $claves = array_values(array_filter([
            self::normalizar($cuenta->professional_id),
            self::normalizar($cuenta->getOriginal('professional_id')),
        ]));
        $cuentas = self::cuentasActivas();

        foreach (self::CATALOGOS as $clase) {
            $fichas = $clase::query()
                ->where(fn ($q) => $q->where('user_id', $cuenta->id)->orWhereNotNull('professional_id'))
                ->get();
            foreach ($fichas as $ficha) {
                $actual = $ficha->user_id !== null ? (int) $ficha->user_id : null;
                if ($actual !== (int) $cuenta->id && ! in_array(self::normalizar($ficha->professional_id), $claves, true)) {
                    continue;
                }
                $destino = self::destino($ficha->professional_id, $actual, $cuentas)['destino'];
                if ($destino !== $actual) {
                    $ficha->user_id = $destino;
                    $ficha->save();
                }
            }
        }
    }

    /** Corre $fn con un motivo que se anota en cada bitácora de liga (p. ej. el comando). */
    public static function conMotivo(string $motivo, callable $fn): mixed
    {
        $antes = self::$motivo;
        self::$motivo = $motivo;
        try {
            return $fn();
        } finally {
            self::$motivo = $antes;
        }
    }

    /** «cirujano» o «anestesiólogo», para los mensajes. */
    public static function puesto(Model $ficha): string
    {
        return $ficha instanceof Anesthesiologist ? 'anestesiólogo' : 'cirujano';
    }

    /** Texto corto del estado de la regla, para bitácora y reportes. */
    public static function explica(string $estado, int $candidatas = 0): string
    {
        return match ($estado) {
            self::UNICA => 'una sola cuenta activa con su cédula',
            self::AMBIGUA => "{$candidatas} cuentas activas con su cédula",
            self::NINGUNA => 'ninguna cuenta activa con su cédula',
            default => 'la ficha no tiene cédula',
        };
    }

    /**
     * Asiento en `audit_log` de un cambio de liga (o de una liga pedida que la regla no dio).
     * Solo ids: los nombres viven en las fichas y en las cuentas.
     *
     * @param  array{anterior: ?int, pedida: ?int, estado: string, candidatas: list<int>, destino: ?int}  $liga
     */
    public static function bitacora(Model $ficha, array $liga): void
    {
        $cuenta = fn (?int $id) => $id ? "cuenta #{$id}" : 'sin cuenta';
        $texto = 'Ficha de '.self::puesto($ficha)." #{$ficha->getKey()}: {$cuenta($liga['anterior'])} → {$cuenta($liga['destino'])}"
            .' (regla por cédula: '.self::explica($liga['estado'], count($liga['candidatas'])).')';
        if ($liga['pedida'] !== null && $liga['pedida'] !== $liga['destino'] && $liga['pedida'] !== $liga['anterior']) {
            $texto .= "; se pidió la cuenta #{$liga['pedida']} y no se ligó porque su cédula no es la de la ficha";
        }
        if (self::$motivo) {
            $texto .= ' · '.self::$motivo;
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STAFF_ACCOUNT_LINK',
            'model_type' => get_class($ficha),
            'model_id' => $ficha->getKey(),
            'description' => $texto,
            'old_values' => ['user_id' => $liga['anterior']],
            'new_values' => [
                'user_id' => $liga['destino'],
                'regla' => $liga['estado'],
                'candidatas' => $liga['candidatas'],
                'pedida' => $liga['pedida'],
            ],
            'ip_address' => app()->runningInConsole() ? null : request()->ip(),
            'user_agent' => app()->runningInConsole() ? null : substr((string) request()->userAgent(), 0, 500),
        ]);
    }
}
