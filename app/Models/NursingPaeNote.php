<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyClinicalRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota de enfermería con PAE (Proceso de Atención de Enfermería), dentro del Registro Clínico de
 * Enfermería (n.º 28). Pedido de Hospitalización del 27-oct-2026. Solo-anexar (NOM-004).
 */
class NursingPaeNote extends Model
{
    use AppendOnlyClinicalRow;

    public const MUTABLE_AFTER_CREATE = ['voided_at', 'voided_by', 'void_reason'];

    /** Etapas del PAE, en orden, con la etiqueta que va en pantalla y en el impreso. */
    public const ETAPAS = [
        'valoracion' => 'Valoración',
        'diagnostico' => 'Diagnóstico de enfermería',
        'objetivo' => 'Objetivo / resultado esperado',
        'intervenciones' => 'Intervenciones',
        'evaluacion' => 'Evaluación',
    ];

    protected $fillable = [
        'study_id', 'recorded_at', 'shift', 'valoracion', 'diagnostico', 'objetivo', 'intervenciones',
        'evaluacion', 'recorded_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    public function scopeValid(Builder $q): Builder
    {
        return $q->whereNull('voided_at');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
