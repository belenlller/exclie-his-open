<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\LabOrderItem;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Alertas clínicas automáticas (revisión de seguridad): las señales que no deben depender de que
 * alguien abra la pestaña correcta. Cada señal usa un umbral que ya es DATO, no código:
 *
 *  - Laboratorio anormal: `LabOrderItem::has_abnormal`, que el servidor calcula contra el rango
 *    de referencia capturado (LabOrderController::result).
 *  - Egreso de recuperación con Aldrete por debajo del mínimo: `RecoveryRecord::minScore()`
 *    (ajuste `aldrete_alta_minimo`, 8 por omisión según el formato de la clínica).
 *  - ASA alto: igual o mayor que el ajuste `asa_alerta_minima` (III por omisión: en cirugía
 *    ambulatoria, ASA III o más es el paciente que hay que mirar dos veces).
 *  - Alergias ya alertan en pantalla desde 97907a2; no se duplican aquí.
 *
 * Privacidad: la alerta va POR USUARIO, solo a quien pasa `StudyPolicy::view` (la misma regla de
 * unidad y de «solo mis asignados» que protege el expediente). Una alerta a un rol completo se
 * saltaría ese candado. El texto no lleva el nombre de la paciente: la tabla `alerts` sobrevive a
 * la purga de un expediente (FK nullOnDelete) y el nombre se pinta al leer, si todavía existe y si
 * quien lee todavía alcanza el procedimiento.
 */
class ClinicalAlertService
{
    public const ASA_SETTING = 'asa_alerta_minima';

    public const DEFAULT_ASA = 'III';

    public const KIND_LAB = 'auto_lab';

    public const KIND_ALDRETE = 'auto_aldrete';

    public const KIND_ASA = 'auto_asa';

    public const KINDS = [self::KIND_LAB, self::KIND_ALDRETE, self::KIND_ASA];

    /** Puestos clínicos que reciben alertas de un procedimiento (si además lo alcanzan a ver). */
    public const RECIPIENT_ROLES = [
        UserRole::MEDICO, UserRole::DOCTOR, UserRole::DOCTOR_EXTERNO,
        UserRole::CIRUJANO, UserRole::ANESTESIOLOGO, UserRole::ENFERMERIA,
    ];

    private const ASA_LEVELS = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6];

    /** Resultado de laboratorio con valores fuera del rango de referencia. */
    public function labAbnormal(Study $study, LabOrderItem $item, ?int $actorId = null): int
    {
        if (! $item->has_abnormal) {
            return 0;
        }
        $fuera = collect($item->values ?? [])->where('abnormal', true)
            ->map(fn ($v) => trim(($v['label'] ?? '') . ' ' . ($v['value'] ?? '') . ' ' . ($v['unit'] ?? '')))
            ->filter()->implode(', ');

        return $this->emit($study, self::KIND_LAB, 'critical',
            "Laboratorio fuera de rango: {$item->test_name}",
            "Procedimiento #{$study->id}." . ($fuera !== '' ? " Fuera de rango: {$fuera}." : ''),
            $actorId);
    }

    /** Egreso de recuperación autorizado con Aldrete por debajo del mínimo configurado. */
    public function aldreteBelowMin(Study $study, int $score, int $min, ?int $actorId = null): int
    {
        if ($score >= $min) {
            return 0;
        }

        return $this->emit($study, self::KIND_ALDRETE, 'critical',
            "Egreso con Aldrete {$score} (mínimo {$min})",
            "Procedimiento #{$study->id}. El egreso de recuperación se autorizó por debajo del mínimo; el motivo quedó en bitácora.",
            $actorId);
    }

    /** Clasificación ASA igual o mayor que el umbral configurado. */
    public function asaHigh(Study $study, ?string $asa, ?int $actorId = null): int
    {
        $level = self::asaLevel($asa);
        $threshold = self::asaLevel((string) Setting::get(self::ASA_SETTING, self::DEFAULT_ASA))
            ?? self::ASA_LEVELS[self::DEFAULT_ASA];
        if ($level === null || $level < $threshold) {
            return 0;
        }
        $label = self::asaLabel($asa);

        return $this->emit($study, self::KIND_ASA, $level >= 4 ? 'critical' : 'warning',
            "Riesgo anestésico ASA {$label}",
            "Procedimiento #{$study->id}. Clasificación ASA {$label} (umbral de alerta: ASA "
                . array_search($threshold, self::ASA_LEVELS, true) . ' o mayor).',
            $actorId);
    }

    /** Nivel numérico de una clasificación ASA escrita a mano: «III», «iii e», «3», «IV-E». */
    public static function asaLevel(?string $asa): ?int
    {
        $raw = strtoupper(trim((string) $asa));
        $raw = preg_replace('/^ASA\s*/', '', $raw);
        if (! preg_match('/^(VI|IV|V|III|II|I|[1-6])\s*-?\s*(E|U)?$/', $raw, $m)) {
            return null;
        }

        return ctype_digit($m[1]) ? (int) $m[1] : self::ASA_LEVELS[$m[1]];
    }

    private static function asaLabel(?string $asa): string
    {
        $raw = preg_replace('/^ASA\s*/', '', strtoupper(trim((string) $asa)));
        preg_match('/^(VI|IV|V|III|II|I|[1-6])\s*-?\s*(E|U)?$/', $raw, $m);
        $level = ctype_digit($m[1]) ? array_search((int) $m[1], self::ASA_LEVELS, true) : $m[1];

        return $level . (! empty($m[2]) ? ' E' : '');
    }

    /**
     * Crea una alerta por destinatario autorizado. Idempotente: la misma señal (tipo + procedimiento
     * + título) no se repite si se vuelve a guardar el mismo dato. Devuelve cuántas se crearon.
     */
    private function emit(Study $study, string $kind, string $severity, string $title, string $message, ?int $actorId): int
    {
        if (Alert::where('kind', $kind)->where('study_id', $study->id)->where('title', $title)->exists()) {
            return 0;
        }

        $recipients = User::where('active', true)
            ->whereIn('role', array_map(fn (UserRole $r) => $r->value, self::RECIPIENT_ROLES))
            ->when($actorId, fn ($q) => $q->where('id', '!=', $actorId))
            ->get()
            ->filter(fn (User $u) => Gate::forUser($u)->allows('view', $study));

        foreach ($recipients as $user) {
            Alert::create([
                'created_by' => null, // la emite el sistema
                'target_user_id' => $user->id,
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'severity' => $severity,
                'kind' => $kind,
                'title' => $title,
                'message' => $message,
            ]);
        }

        AuditLog::create([
            'user_id' => $actorId,
            'action' => 'ALERT_AUTO',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Alerta automática {$kind} ({$severity}): «{$title}» → {$recipients->count()} destinatario(s)",
        ]);

        return $recipients->count();
    }
}
