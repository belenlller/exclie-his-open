<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Insumo o medicamento ADICIONAL de un procedimiento: lo que se usa fuera del quirófano
 * (recuperación, hospitalización/piso) o lo que se indica después de cerrar el consumo de la
 * cirugía. Pedido de la clínica (31-oct/03-nov-2026): se cobra en la MISMA cuenta, por área, y se
 * imprime la constancia.
 *
 * Un renglón por registro (con quién lo indicó, quién lo registró y cuándo). Descuenta inventario
 * y crea su cargo al registrarse; NO se borra ni se edita: se anula con motivo
 * (`App\Services\StudySupplyService`), que devuelve la existencia y anula el cargo.
 */
class StudySupplyAddition extends Model
{
    /** Áreas de la cuenta. El quirófano es el consumo de la pestaña; aquí se registra lo demás. */
    public const AREAS = [
        'quirofano' => 'Quirófano',
        'recuperacion' => 'Recuperación',
        'hospitalizacion' => 'Hospitalización (piso)',
    ];

    protected $fillable = [
        'study_id', 'material_id', 'area', 'quantity', 'ordered_by', 'notes', 'recorded_by', 'recorded_at',
        'study_charge_id', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'recorded_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public static function areaLabel(?string $area): ?string
    {
        return $area === null ? null : (self::AREAS[$area] ?? $area);
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(StudyCharge::class, 'study_charge_id');
    }
}
