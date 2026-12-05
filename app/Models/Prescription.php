<?php

namespace App\Models;

use App\Models\Concerns\Sealable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Receta médica (Expediente Quirúrgico). Versionada NOM-004: finalizada = inmutable;
 * las correcciones crean una nueva versión en el mismo note_group.
 */
class Prescription extends Model implements Sealable
{
    /**
     * Columnas que entran al sello (DocumentSealService) al finalizar. Fuente ÚNICA: la usan el
     * controlador al sellar y `seals:verify` al comparar el documento guardado con su sello.
     */
    public const SEALED_FIELDS = [
        'patient_id', 'study_id', 'user_id', 'diagnosis', 'indications', 'discharge_instructions', 'items', 'version', 'approved_by',
    ];

    /** Payload del sello (contrato Sealable): lo usan el sellado y `seals:verify`. */
    public function sealPayload(): array
    {
        return $this->only(self::SEALED_FIELDS);
    }

    protected $fillable = [
        'patient_id', 'study_id', 'user_id', 'diagnosis', 'items', 'indications',
        'discharge_instructions', 'note_group', 'is_current', 'version', 'finalized_at', 'approved_by',
        // RECETA CONTROLADA (COFEPRIS, 29-ago-2026). No es un módulo aparte: es esta misma
        // receta cuando alguno de sus renglones es fracción I–III del art. 226 LGS.
        //  · `folio` — el número de receta que el libro de control exige citar.
        //  · `doctor_id` — el médico credencializado que firma; de ahí sale la CÉDULA.
        //  · `special_recipe_folio` — folio del recetario especial COFEPRIS, si la clínica
        //    lo captura. El sistema NO lo genera: no emite ese talonario.
        'folio', 'doctor_id', 'special_recipe_folio',
    ];

    /** Llaves de la Hoja de Indicaciones al alta (fusionada dentro de la receta). */
    public const DISCHARGE_KEYS = ['diet', 'activity', 'wound_care', 'warning_signs', 'follow_up', 'emergency_contact'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'discharge_instructions' => 'array',
            'finalized_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function prescriber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * El médico credencializado que prescribe. NO es lo mismo que `prescriber()`: ese es la
     * CUENTA que capturó (a menudo enfermería o el residente). Para una receta controlada la
     * autoridad pide el médico y su cédula, y los dos salen de aquí.
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** Asientos que esta receta dejó en el libro de control (fracciones I–III). */
    public function controlledEntries(): HasMany
    {
        return $this->hasMany(ControlledSubstanceEntry::class);
    }

    /**
     * Renglones que exigen libro de control: los que apuntan a un producto del catálogo con
     * fracción I, II o III. Se resuelve contra el CATÁLOGO y no contra el texto del renglón:
     * el nombre que escribe el médico no dice de qué fracción es nada.
     *
     * @return array<int, array<string, mixed>>
     */
    public function controlledItems(): array
    {
        $ids = array_values(array_filter(array_map(
            fn ($i) => isset($i['material_id']) ? (int) $i['material_id'] : null,
            (array) ($this->items ?? []),
        )));

        if ($ids === []) {
            return [];
        }

        $controlados = Material::with('category')->whereIn('id', $ids)->get()
            ->filter(fn (Material $m) => $m->requiresControlBook())
            ->keyBy('id');

        return array_values(array_filter(
            (array) $this->items,
            fn ($i) => isset($i['material_id']) && $controlados->has((int) $i['material_id']),
        ));
    }

    /** ¿Esta receta es una receta de medicamento controlado? */
    public function isControlled(): bool
    {
        return $this->controlledItems() !== [];
    }
}
