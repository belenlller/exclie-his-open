<?php

namespace App\Models\Concerns;

use App\Support\LigaFichaCuenta;
use Illuminate\Database\Eloquent\Model;

/**
 * El candado de la liga ficha ↔ cuenta vive en el modelo, no en cada pantalla.
 *
 * Al crear la ficha, o cuando cambia su cédula o alguien le escribe `user_id`, la cuenta se
 * recalcula con la regla de `LigaFichaCuenta`: lo que se haya pedido solo se respeta si cuadra
 * con la cédula. Así ningún camino (Catálogos, aprobación de solicitudes, seeders, consola)
 * puede volver a ligar la ficha a quien la captura. Guardar la ficha sin tocar cédula ni cuenta
 * (cambiar la firma, la especialidad) no la religa: eso lo corrige `his:religar-fichas`.
 */
trait LigaCuentaPorCedula
{
    /** Lo que decidió la regla en el guardado en curso; lo lee el evento `saved` para la bitácora. */
    public ?array $ligaPorCedula = null;

    public static function bootLigaCuentaPorCedula(): void
    {
        static::saving(function (Model $ficha) {
            $ficha->ligaPorCedula = null;
            if ($ficha->exists && ! $ficha->isDirty(['professional_id', 'user_id'])) {
                return;
            }

            $original = $ficha->exists ? $ficha->getOriginal('user_id') : null;
            $pedida = $ficha->user_id !== null ? (int) $ficha->user_id : null;
            $r = LigaFichaCuenta::destino($ficha->professional_id, $pedida);

            $ficha->user_id = $r['destino'];
            $ficha->ligaPorCedula = [
                'anterior' => $original !== null ? (int) $original : null,
                'pedida' => $pedida,
                'estado' => $r['estado'],
                'candidatas' => $r['candidatas'],
                'destino' => $r['destino'],
            ];
        });

        static::saved(function (Model $ficha) {
            $liga = $ficha->ligaPorCedula;
            $ficha->ligaPorCedula = null;
            if (! $liga) {
                return;
            }
            $cambio = $liga['anterior'] !== $liga['destino'];
            $negada = $liga['pedida'] !== null && $liga['pedida'] !== $liga['destino'] && $liga['pedida'] !== $liga['anterior'];
            if ($cambio || $negada) {
                LigaFichaCuenta::bitacora($ficha, $liga);
            }
        });
    }
}
