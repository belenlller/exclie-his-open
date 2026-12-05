<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Carga de esterilización (CEYE): autoclave, ciclo, indicadores y estado.
 * Trazabilidad carga→estudio: si un indicador biológico falla, se sabe
 * exactamente qué procedimientos usaron instrumental de esa carga.
 */
class SterilizationLoad extends Model
{
    public const STATUSES = [
        'pendiente' => 'Pendiente',
        'conforme' => 'Conforme',
        'no_conforme' => 'No conforme',
    ];

    /** Métodos de esterilización que usa CEYE (18-nov-2026). */
    public const METHODS = [
        'vapor' => 'Vapor (autoclave)',
        'plasma' => 'Plasma (peróxido de hidrógeno)',
    ];

    /**
     * Vigencia de la esterilidad por método, en días. ÚNICO lugar donde vive la regla.
     *
     * Petición de CEYE en el simulacro 2 (18-nov-2026): «que funcione con base en el tipo de
     * esterilización (vapor 30 días, si es plasma dura un año); una vez caduco, que aparezca que
     * no está disponible y se tiene que esterilizar de nuevo». Se cuenta desde `load_date`.
     */
    public const SHELF_LIFE_DAYS = [
        'vapor' => 30,
        'plasma' => 365,
    ];

    protected $fillable = [
        'warehouse_id', 'autoclave', 'cycle_number', 'method', 'load_date',
        'chemical_indicator', 'biological_indicator', 'status', 'notes', 'created_by',
        // Instrumental suelto [{name, pieces}] y material extra en texto libre (29-oct-2026).
        'extra_instruments', 'extra_material',
    ];

    protected function casts(): array
    {
        return [
            'load_date' => 'datetime',
            'extra_instruments' => 'array',
            'chemical_indicator' => 'boolean',
            'biological_indicator' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Días de vigencia del método (vapor si la carga no lo trae: así quedaron las anteriores). */
    public static function shelfLifeDays(?string $method): int
    {
        return self::SHELF_LIFE_DAYS[$method ?? 'vapor'] ?? self::SHELF_LIFE_DAYS['vapor'];
    }

    /** Hasta cuándo es estéril lo que sale conforme de esta carga. */
    public function sterileUntil(): ?CarbonInterface
    {
        return $this->load_date?->copy()->addDays(self::shelfLifeDays($this->method));
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->method ?? 'vapor'] ?? (string) $this->method;
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'sterilization_load_study')->withTimestamps();
    }

    /**
     * Las piezas de instrumental que iban en esta carga. Sin esto, una carga NO
     * CONFORME dice a qué pacientes contactar pero no qué instrumental reprocesar.
     */
    public function pieces(): BelongsToMany
    {
        return $this->belongsToMany(MaterialPiece::class, 'sterilization_load_piece')->withTimestamps();
    }

    /** Charolas que iban en esta carga (19-oct). */
    public function trays(): BelongsToMany
    {
        return $this->belongsToMany(SurgicalTray::class, 'sterilization_load_tray')->withTimestamps();
    }
}
