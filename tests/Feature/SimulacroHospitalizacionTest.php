<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Simulacro del 13-nov-2026, Hospitalización.
 *
 * 1) En el Registro clínico de enfermería los botones eran `variant="secondary"` (blanco sobre
 *    blanco): nadie los vio y en producción nunca se guardó un renglón. Ahora son el botón
 *    primario de cada sección y dicen «Guardar».
 * 2) De la hoja de enfermería registrada solo se veía un resumen; el resto salía únicamente en
 *    el impreso. Ahora se abre completa, de solo lectura, dentro de un <fieldset disabled>.
 */
class SimulacroHospitalizacionTest extends TestCase
{
    public function test_los_botones_del_registro_clinico_son_visibles_y_dicen_guardar(): void
    {
        $panel = file_get_contents(resource_path('js/Components/nursing/NursingChartPanel.vue'));

        foreach (['Guardar toma de signos', 'Guardar nota de enfermería', 'Guardar solución'] as $texto) {
            $this->assertStringContainsString($texto, $panel);
        }
        foreach (['addVitals', 'addPae', 'addDevice', 'addSolution'] as $accion) {
            $this->assertDoesNotMatchRegularExpression('~<Button[^>]*variant="secondary"[^>]*@click="'.$accion.'"~', $panel, "El botón de {$accion} volvió a ser secundario.");
        }
    }

    public function test_la_hoja_registrada_se_ve_completa_y_sin_poder_editarse(): void
    {
        $pagina = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringContainsString('Ver hoja completa', $pagina);
        $this->assertStringContainsString('<fieldset disabled class="min-w-0"><NursingIntraopFields', $pagina);
        $this->assertStringContainsString('<fieldset disabled class="min-w-0"><NursingShortStayFields', $pagina);
        // Se pinta sobre una copia: lo que se muestre nunca regresa al formulario ni al servidor.
        $this->assertStringContainsString('JSON.parse(JSON.stringify(rec))', $pagina);
    }
}
