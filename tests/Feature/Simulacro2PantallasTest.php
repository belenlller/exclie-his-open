<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Simulacro 2 (18-nov-2026): candados de pantalla que no tienen otra forma de probarse aquí (no
 * hay pruebas de JavaScript en el repo). Si alguien quita una de estas piezas, vuelve el defecto
 * que reportó la clínica:
 *  · Recepción: la alta de paciente «carga pero no se guarda y se queda la modal abierta» (el
 *    rechazo del servidor no se mostraba) y un doble clic registraba dos veces.
 *  · Quirúrgico: «agregar alertas antes de guardar en transoperatorio».
 */
class Simulacro2PantallasTest extends TestCase
{
    private function fuente(string $ruta): string
    {
        return file_get_contents(resource_path($ruta));
    }

    public function test_la_alta_de_paciente_muestra_el_rechazo_y_bloquea_el_doble_clic(): void
    {
        $vue = $this->fuente('js/Pages/Patients.vue');

        $this->assertMatchesRegularExpression('/savePatient\(close\)\s*\{\s*if \(this\.saving\) return;/', $vue, 'El botón debe ignorar el segundo clic mientras guarda.');
        $this->assertStringContainsString('onError: (errors) =>', $vue, 'Sin onError el rechazo del servidor no se ve.');
        $this->assertStringContainsString('saveErrors.length', $vue, 'Falta el aviso de por qué no se guardó.');
        $this->assertStringContainsString(':disabled="saving"', $vue);
    }

    public function test_el_transoperatorio_confirma_antes_de_guardar(): void
    {
        $js = $this->fuente('js/lib/nursingForms.js');
        $this->assertStringContainsString('export function intraopAvisos', $js);
        foreach (['no cuadra con lo esperado', 'falta la cuenta final', 'validación de esterilización', 'falta especificarlo'] as $aviso) {
            $this->assertStringContainsString($aviso, $js, "Falta el aviso «{$aviso}».");
        }

        $vue = $this->fuente('js/Pages/Interpretations.vue');
        $this->assertMatchesRegularExpression('/if \(!\(await confirmarTransoperatorio\(\)\)\) return;/', $vue, 'La hoja con trans-operatorio se guarda sin confirmar.');

        $panel = $this->fuente('js/Components/nursing/TransopTimesPanel.vue');
        $this->assertStringContainsString('await confirmar(', $panel, 'Las horas del trans-operatorio se asientan sin confirmar.');
        $this->assertStringContainsString('onError:', $panel, 'Si el servidor rechaza la hora, la pantalla debe decir por qué.');

        $layout = $this->fuente('js/Layouts/AppLayout.vue');
        $this->assertStringContainsString('<ConfirmarDialog />', $layout, 'confirmar() necesita su diálogo montado en AppLayout.');
        $this->assertStringNotContainsString('window.confirm(', $this->fuente('js/composables/useConfirmar.js'));
    }
}
