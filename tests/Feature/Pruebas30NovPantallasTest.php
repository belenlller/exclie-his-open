<?php

namespace Tests\Feature;

use App\Support\ViewRegistry;
use Tests\TestCase;

/**
 * Recorrido de pruebas del 30-nov-2026 en el flujo de quirófano: candados de pantalla que no
 * tienen otra forma de probarse aquí (no hay pruebas de componentes Vue en el repo). Si alguien
 * quita una de estas piezas, vuelve lo que reportó la clínica.
 */
class Pruebas30NovPantallasTest extends TestCase
{
    private function fuente(string $ruta): string
    {
        return file_get_contents(resource_path($ruta));
    }

    public function test_el_panel_de_horas_avisa_las_que_faltan_por_guardar(): void
    {
        $panel = $this->fuente('js/Components/nursing/TransopTimesPanel.vue');
        $this->assertStringContainsString('Faltan ${n} ${n === 1 ? \'hora\' : \'horas\'} del registro', $panel);
        $this->assertStringContainsString('sin guardar', $panel);
        $this->assertStringContainsString('v-if="avisoHoras"', $panel, 'El aviso debe verse en el bloque de horas.');
    }

    public function test_la_nota_quirurgica_confirma_antes_de_guardar_y_de_finalizar(): void
    {
        $vue = $this->fuente('js/Pages/Interpretations.vue');
        $this->assertMatchesRegularExpression(
            '/const saveSurgicalNote = async \(finalize = false\) => \{\s*const ok = await confirmar\(/',
            $vue, 'La nota quirúrgica se guarda sin preguntar «¿Está seguro?».'
        );
        $inicio = strpos($vue, 'const saveSurgicalNote = async');
        $cuerpo = substr($vue, $inicio, 1400);
        $this->assertStringContainsString('if (!ok) return;', $cuerpo);
        $this->assertStringContainsString('¿Está seguro de finalizar la nota quirúrgica?', $cuerpo);
        $this->assertStringContainsString('¿Está seguro de guardar la nota quirúrgica?', $cuerpo);
        $this->assertStringContainsString('Una nota finalizada ya no se edita', $cuerpo);
        $this->assertStringNotContainsString('window.confirm', $cuerpo);
    }

    public function test_la_pestana_evoluciones_se_llama_post_qx_sin_cambiar_su_llave(): void
    {
        $vista = collect(ViewRegistry::all())->firstWhere('key', 'proc.evoluciones');
        $this->assertNotNull($vista, 'La llave interna proc.evoluciones no cambia (permisos guardados).');
        $this->assertSame('Post QX', $vista['label']);

        $vue = $this->fuente('js/Pages/Interpretations.vue');
        $this->assertMatchesRegularExpression('/value="evoluciones">\s*<Activity class="h-4 w-4" \/>\s*Post QX\s*<\/TabsTrigger>/', $vue);
    }

    public function test_la_hoja_de_indicaciones_acepta_varias_por_renglon_y_dictado(): void
    {
        $panel = $this->fuente('js/Components/clinical/MedicalOrdersPanel.vue');
        $this->assertStringContainsString('varias: varias.value', $panel, 'El panel debe mandar el modo «varias» al servidor.');
        $this->assertStringContainsString('Una sola', $panel, 'Se conserva la opción de una sola indicación.');
        $this->assertStringContainsString('<SmartDictateButton', $panel, 'El dictado también llena la hoja de indicaciones.');
    }
}
