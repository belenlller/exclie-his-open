<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * El Registro Clínico de Enfermería en pantalla muestra la HORA de cada toma y de cada nota PAE
 * (27-oct-2026). Usaba el formateador de la página, que sólo da la fecha: la columna «Hora» de
 * los signos vitales decía «30 oct 2026».
 */
class HoraEnRegistroEnfermeriaTest extends TestCase
{
    public function test_el_panel_de_enfermeria_formatea_fecha_y_hora(): void
    {
        $panel = file_get_contents(resource_path('js/Components/nursing/NursingChartPanel.vue'));

        $this->assertMatchesRegularExpression("~const fmtTime = .*hour: '2-digit', minute: '2-digit'~", $panel);
        $this->assertStringNotContainsString('const fmtTime = (s) => (s ? props.formatDate(s)', $panel);
    }
}
