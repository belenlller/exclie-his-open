<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Renglón de medicamento del Kárdex de Enfermería (MAR).
 *
 * Solo-anexar (NOM-004): un renglón equivocado se ANULA (`voided_at` + motivo) y sigue visible
 * tachado; no se borra. Suspender/reactivar es otra cosa: la orden fue real y se detuvo.
 */
class NursingKardexMed extends Model
{
    protected $fillable = [
        'nursing_kardex_id', 'administered_on', 'medication', 'dose', 'frequency', 'route',
        'schedule', 'shift_morning', 'shift_evening', 'shift_night', 'observations', 'suspended', 'created_by',
        'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'administered_on' => 'date',
            'voided_at' => 'datetime',
            'suspended' => 'boolean',
            'shift_morning' => 'boolean',
            'shift_evening' => 'boolean',
            'shift_night' => 'boolean',
        ];
    }

    public function kardex(): BelongsTo
    {
        return $this->belongsTo(NursingKardex::class, 'nursing_kardex_id');
    }
}
