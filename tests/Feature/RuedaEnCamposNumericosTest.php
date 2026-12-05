<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * LA RUEDA DEL MOUSE NO CAMBIA PRECIOS NI CANTIDADES (27-oct-2026).
 *
 * En Chrome, girar la rueda sobre un `<input type="number">` con foco le suma o resta su `step`.
 * Grabando el video de entrenamiento, un precio de $45,000 se guardó como $44,999.52 sólo por bajar
 * en el formulario con el cursor encima del campo. Hay más de cien campos numéricos (precios,
 * cantidades de insumos, signos vitales), así que la guarda es una sola y global, en `app.js`:
 * si el campo numérico tiene el foco, se le quita antes de que la rueda lo toque.
 */
class RuedaEnCamposNumericosTest extends TestCase
{
    public function test_app_js_quita_el_foco_al_campo_numerico_antes_de_la_rueda(): void
    {
        $app = file_get_contents(resource_path('js/app.js'));

        $this->assertMatchesRegularExpression("~addEventListener\\(\\s*'wheel'~", $app, 'Falta la guarda global de la rueda.');
        $this->assertStringContainsString("type === 'number'", $app);
        $this->assertStringContainsString('.blur()', $app);
        // En fase de captura: llega antes que cualquier componente y antes de la acción por defecto.
        $this->assertMatchesRegularExpression('~capture:\s*true~', $app);
    }
}
