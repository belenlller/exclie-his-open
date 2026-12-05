<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cita de consultorio: solo APARTA el horario de un médico en un consultorio (la consulta la
 * llevan en otro sistema). No crea estudio ni cargo.
 */
class Appointment extends Model
{
    public const STATUSES = [
        'programada' => 'Programada',
        'confirmada' => 'Confirmada',
        'llego' => 'Llegó',
        'no_asistio' => 'No asistió',
        'cancelada' => 'Cancelada',
    ];

    /** Estados que ya no ocupan el horario. */
    public const FREE_STATUSES = ['cancelada', 'no_asistio'];

    protected $fillable = [
        'branch_id', 'consulting_room_id', 'doctor_id', 'patient_id', 'contact_name', 'contact_phone',
        'reason', 'starts_at', 'ends_at', 'status', 'cancellation_reason', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function consultingRoom(): BelongsTo
    {
        return $this->belongsTo(ConsultingRoom::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Nombre a mostrar: el del expediente o el de contacto. */
    public function displayName(): string
    {
        return $this->patient?->fullName ?: ($this->contact_name ?: 'Sin nombre');
    }

    public function scopeOccupying($query)
    {
        return $query->whereNotIn('status', self::FREE_STATUSES);
    }
}
