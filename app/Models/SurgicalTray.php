<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Charola quirúrgica: un código para todo el set. Instrumental (vuelve a esterilizar) +
 * consumibles sugeridos (se cargan como renglones editables del consumo de la cirugía).
 */
class SurgicalTray extends Model
{
    public const STATUSES = [
        'disponible' => 'Disponible (estéril)',
        'en_uso' => 'En uso',
        'por_esterilizar' => 'Por esterilizar',
        'en_esterilizacion' => 'En esterilización',
        'fuera_de_servicio' => 'Fuera de servicio',
    ];

    /** Estados en los que la charola ya no está estéril: su vigencia anterior deja de valer. */
    private const NOT_STERILE = ['por_esterilizar', 'en_esterilizacion'];

    protected $fillable = [
        'branch_id', 'code', 'name', 'description', 'status', 'last_sterilization_load_id',
        'sterilized_at', 'sterile_until', 'sterilization_method', 'provisional', 'active', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'provisional' => 'boolean', 'active' => 'boolean', 'retired_at' => 'datetime',
            'sterilized_at' => 'datetime', 'sterile_until' => 'datetime',
        ];
    }

    /**
     * ÚNICO punto donde cambia el estado de una charola: actualiza la charola y escribe su
     * movimiento en la bitácora en la misma transacción (18-nov-2026).
     *
     * $context: study_id, sterilization_load_id, method, sterile_until, notes, user_id
     * (por omisión el usuario en sesión; null en el comando programado), occurred_at y
     * `attributes` (columnas extra de la charola, p. ej. la vigencia al salir conforme).
     *
     * Al pasar a «por esterilizar» o «en esterilización» se borra la vigencia anterior: la
     * charola ya no está estéril, y si alguien la regresa a mano a «disponible» se ve «sin fecha
     * de esterilización registrada» en vez de una vigencia que ya no le corresponde.
     */
    public function changeStatus(string $to, string $event, array $context = []): SurgicalTrayMovement
    {
        return DB::transaction(function () use ($to, $event, $context) {
            $from = $this->status;
            $attrs = ['status' => $to, ...($context['attributes'] ?? [])];
            if (in_array($to, self::NOT_STERILE, true)) {
                $attrs += ['sterilized_at' => null, 'sterile_until' => null, 'sterilization_method' => null];
            }
            $this->update($attrs);

            return $this->writeMovement($event, $from, $to, $context);
        });
    }

    /** Movimiento sin cambio de estado (alta, baja, eliminación). En el alta no hay estado anterior. */
    public function recordMovement(string $event, array $context = []): SurgicalTrayMovement
    {
        return $this->writeMovement($event, $event === 'alta' ? null : $this->status, $this->status, $context);
    }

    private function writeMovement(string $event, ?string $from, ?string $to, array $context): SurgicalTrayMovement
    {
        return SurgicalTrayMovement::create([
            'surgical_tray_id' => $this->id,
            'tray_code' => $this->code,
            'event' => $event,
            'from_status' => $from,
            'to_status' => $to,
            'occurred_at' => $context['occurred_at'] ?? now(),
            'user_id' => array_key_exists('user_id', $context) ? $context['user_id'] : Auth::id(),
            'study_id' => $context['study_id'] ?? null,
            'sterilization_load_id' => $context['sterilization_load_id'] ?? null,
            'method' => $context['method'] ?? null,
            'sterile_until' => $context['sterile_until'] ?? null,
            'notes' => isset($context['notes']) ? mb_substr((string) $context['notes'], 0, 500) : null,
        ]);
    }

    /**
     * Caducada: disponible pero con la vigencia vencida. Sin `sterile_until` NO caduca: son
     * las charolas que ya estaban disponibles antes del 18-nov-2026 (se avisa en ámbar hasta
     * su siguiente carga, pero no se bloquean).
     */
    public function isExpired(?CarbonInterface $now = null): bool
    {
        return $this->status === 'disponible'
            && $this->sterile_until !== null
            && $this->sterile_until->lessThanOrEqualTo($now ?? now());
    }

    /** Disponible sin fecha de esterilización registrada (aviso ámbar, no bloquea). */
    public function lacksSterilizationDate(): bool
    {
        return $this->status === 'disponible' && $this->sterile_until === null;
    }

    /** Charolas disponibles con la vigencia vencida (las que el comando pasa a «por esterilizar»). */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('status', 'disponible')
            ->whereNotNull('sterile_until')
            ->where('sterile_until', '<=', now());
    }

    /**
     * Datos de vigencia para la UI; la cuenta regresiva la hace el navegador con `sterile_until`.
     * Lleva `status` porque `sterilityInfo()` (resources/js/lib/sterility.js) solo cuenta la
     * vigencia de una charola disponible: sin él, el selector del procedimiento mostraba «—» y no
     * deshabilitaba la caducada (el servidor sí la rechazaba).
     */
    public function sterilityPayload(): array
    {
        return [
            'status' => $this->status,
            'sterilized_at' => $this->sterilized_at?->toIso8601String(),
            'sterile_until' => $this->sterile_until?->toIso8601String(),
            'sterilization_method' => $this->sterilization_method,
            'caducada' => $this->isExpired(),
            'sin_fecha' => $this->lacksSterilizationDate(),
        ];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(SurgicalTrayMovement::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SurgicalTrayItem::class);
    }

    public function lastLoad(): BelongsTo
    {
        return $this->belongsTo(SterilizationLoad::class, 'last_sterilization_load_id');
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'study_tray')->withPivot('sterilization_load_id', 'added_by')->withTimestamps();
    }

    public function loads(): BelongsToMany
    {
        return $this->belongsToMany(SterilizationLoad::class, 'sterilization_load_tray')->withTimestamps();
    }
}
