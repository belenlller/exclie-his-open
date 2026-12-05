<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Bitácora de movimientos de una charola (CEYE, simulacro 2 del 18-nov-2026: «agregar registro
 * para el movimiento de charolas: hora de uso, cuándo se mandó a esterilizar, etc.»).
 *
 * APPEND-ONLY: un renglón no se edita ni se borra; es el registro que CEYE imprime y conserva.
 * Se escribe SOLO desde `SurgicalTray::changeStatus()` / `SurgicalTray::recordMovement()`.
 * Guarda `tray_code` porque la FK a la charola se anula si una charola sin historial se elimina.
 */
class SurgicalTrayMovement extends Model
{
    public const EVENTS = [
        'alta' => 'Alta de la charola',
        'asignada' => 'Asignada a cirugía (uso)',
        'liberada' => 'Quitada del procedimiento (regresa a disponible)',
        'uso_terminado' => 'Procedimiento terminado (regresa a CEYE)',
        'enviada_esterilizar' => 'Enviada a esterilizar',
        'esterilizada' => 'Esterilizada (carga conforme)',
        'carga_no_conforme' => 'Carga NO conforme (reprocesar)',
        'caducada' => 'Caducada (esterilizar de nuevo)',
        'cambio_manual' => 'Cambio manual de estado',
        'fuera_de_servicio' => 'Fuera de servicio',
        'baja' => 'Dada de baja',
        'eliminada' => 'Eliminada',
    ];

    protected $fillable = [
        'surgical_tray_id', 'tray_code', 'event', 'from_status', 'to_status', 'occurred_at',
        'user_id', 'study_id', 'sterilization_load_id', 'method', 'sterile_until', 'notes',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'sterile_until' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La bitácora de charolas es append-only: no se edita.'));
        static::deleting(fn () => throw new LogicException('La bitácora de charolas es append-only: no se borra.'));
    }

    public function tray(): BelongsTo
    {
        return $this->belongsTo(SurgicalTray::class, 'surgical_tray_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sterilizationLoad(): BelongsTo
    {
        return $this->belongsTo(SterilizationLoad::class, 'sterilization_load_id');
    }

    public function eventLabel(): string
    {
        return self::EVENTS[$this->event] ?? $this->event;
    }
}
