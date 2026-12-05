<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ResultToken extends Model
{
    public const UPDATED_AT = null; // Result tokens are single-use or expire, never updated in place.

    protected $fillable = [
        'study_id',
        'token',
        'expires_at',
        'used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function isValid(): bool
    {
        return is_null($this->used_at) && $this->expires_at->isFuture();
    }

    /** Vigencia por defecto (horas) de los enlaces emitidos por el staff: QR del PDF, correo y WhatsApp. */
    public const DEFAULT_TTL_HOURS = 72;

    /** Vigencia (horas) del magic-link que el paciente solicita por correo desde el portal (7 días). */
    public const SELF_SERVICE_TTL_HOURS = 168;

    /**
     * Reutiliza el token vigente del estudio o emite uno nuevo (Str::random(40)).
     * Mecanismo único de acceso tokenizado a resultados: lo usan el QR del PDF,
     * el correo al paciente, el botón de WhatsApp y el magic-link de autoservicio (C-1).
     *
     * $ttlHours aplica solo al token NUEVO: el flujo del staff conserva 72 h y el
     * magic-link solicitado por el paciente usa 7 días, sin tocar la vigencia de los
     * QR ya impresos. Si existe un token vigente se reutiliza con su expiración
     * original (los tokens nunca se editan en sitio: UPDATED_AT = null); por eso los
     * correos citan siempre `expires_at` real y no un plazo fijo.
     */
    public static function issueFor(Study $study, int $ttlHours = self::DEFAULT_TTL_HOURS): self
    {
        $token = $study->resultTokens()
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $token) {
            $token = self::create([
                'study_id' => $study->id,
                'token' => Str::random(40),
                'expires_at' => now()->addHours($ttlHours),
            ]);
        }

        return $token;
    }
}
