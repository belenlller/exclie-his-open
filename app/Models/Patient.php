<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Scout\Searchable;

class Patient extends Model
{
    use HasFactory;
    use Searchable; // Búsqueda vía Scout (Meilisearch en prod, database como fallback)

    // Exponer accesores derivados en la serialización a Inertia/JSON.
    protected $appends = ['full_name', 'age'];

    /** Grupo sanguíneo y factor RH (Ficha de Identificación de la clínica). */
    public const BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    protected $fillable = [
        'first_name',
        'paternal_last_name',
        'maternal_last_name',
        'gender',
        'curp',
        'birth_date',
        'birth_date_estimated',
        'state',
        'municipality',
        'address',
        'phone_primary',
        'phone_secondary',
        'occupation',
        'civil_status',
        'blood_type',
        'email',
        'referred_by',
        'medical_history',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'birth_date_estimated' => 'boolean',
        'medical_history' => 'array', // Auto JSON cast
    ];

    /**
     * Fecha de nacimiento para guardar: la real si se capturó; si sólo se sabe la edad, una
     * aproximada (hoy menos esa edad) MARCADA como estimada, para no imprimirla como dato real.
     * Observación de Admisión del 27-oct-2026: el médico a veces sólo da nombre y edad.
     *
     * @return array{birth_date: ?string, birth_date_estimated: bool}
     */
    public static function nacimiento(?string $fecha, mixed $edad): array
    {
        if (filled($fecha)) {
            return ['birth_date' => $fecha, 'birth_date_estimated' => false];
        }
        if (filled($edad)) {
            return ['birth_date' => now()->subYears((int) $edad)->toDateString(), 'birth_date_estimated' => true];
        }

        return ['birth_date' => null, 'birth_date_estimated' => false];
    }

    /**
     * ¿La fecha de nacimiento es la real? La aproximada (sólo se supo la edad) sirve para la edad,
     * no para identificar a la paciente: el portal de resultados no la acepta como segundo factor.
     */
    public function tieneFechaNacimientoReal(): bool
    {
        return filled($this->birth_date) && ! $this->birth_date_estimated;
    }

    /** Lo que le falta al expediente para estar completo (vacío = completo). */
    public function datosPendientes(): array
    {
        return array_values(array_filter([
            blank($this->phone_primary) && blank($this->phone_secondary) ? 'teléfono' : null,
            blank($this->birth_date) ? 'edad o fecha de nacimiento' : ($this->birth_date_estimated ? 'fecha de nacimiento (sólo se sabe la edad)' : null),
        ]));
    }

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function allergies(): HasMany
    {
        return $this->hasMany(PatientAllergy::class);
    }

    public function antecedents(): HasMany
    {
        return $this->hasMany(PatientAntecedent::class);
    }

    public function clinicalNotes(): HasMany
    {
        return $this->hasMany(ClinicalNote::class);
    }

    public function clinicalFiles(): HasMany
    {
        return $this->hasMany(ClinicalFile::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /**
     * M6 · Tarjeta Cliente Frecuente: UNA por paciente, ligada por expediente.
     * El saldo NO vive aquí: sale de la suma de sus movimientos.
     */
    public function loyaltyCard(): HasOne
    {
        return $this->hasOne(LoyaltyCard::class);
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->first_name} {$this->paternal_last_name} {$this->maternal_last_name}")
        );
    }

    /** Edad en años cumplidos, derivada de birth_date (null si no hay fecha). */
    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->birth_date ? $this->birth_date->age : null
        );
    }

    /**
     * Documento que se indexa en el motor de búsqueda. Sólo campos buscables
     * (texto): el resto (edad, conteo de estudios) se calcula al hidratar el modelo.
     */
    public function toSearchableArray(): array
    {
        // Sólo columnas REALES y de texto: el engine `database` (fallback de prod)
        // hace LIKE sobre cada clave, así que no puede incluir accesores como
        // full_name. Meilisearch matchea igual a través de los campos de nombre.
        return [
            'first_name' => $this->first_name,
            'paternal_last_name' => $this->paternal_last_name,
            'maternal_last_name' => $this->maternal_last_name,
            'email' => $this->email,
            'phone_primary' => $this->phone_primary,
            'phone_secondary' => $this->phone_secondary,
        ];
    }
}
