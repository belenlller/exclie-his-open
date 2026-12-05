<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Consultorio en renta dentro de la clínica. Lo comparten uno o más médicos (pivote
 * `consulting_room_doctor`); cada consultorio es una agenda en «Agendas».
 */
class ConsultingRoom extends Model
{
    /** La clínica tiene 10 consultorios en renta: el catálogo no admite más (decisión del 19-oct). */
    public const MAX = 10;

    protected $fillable = ['branch_id', 'name', 'code', 'color', 'sort_order', 'active', 'notes'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class)->withTimestamps();
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
