<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * NINGUNA PANTALLA PIDE DATOS CON `window.prompt()` (26-oct-2026).
 *
 * BT-025 lo quitó de la cancelación de cirugías; quedaban doce (testigos del consentimiento,
 * motivos de anulación, fechas de retiro, reenvío de CFDI…). El prompt nativo sale en el idioma
 * del navegador, bloquea la pestaña y en tableta se ve distinto en cada equipo. Ahora todos usan
 * `pedir()` (composables/usePedir.js), el diálogo de la casa.
 */
class SinPromptNativoTest extends TestCase
{
    public function test_ninguna_pantalla_usa_window_prompt(): void
    {
        $culpables = [];
        foreach ((new Finder())->files()->in(resource_path('js'))->name(['*.vue', '*.js']) as $archivo) {
            foreach (preg_split('/\R/', $archivo->getContents()) as $n => $linea) {
                // Fuera comentarios: `// …`, `<!-- … -->` y renglones de bloque `/** … */`.
                $codigo = preg_replace(['~//.*$~', '~<!--.*?-->~'], '', $linea);
                if (preg_match('~^\s*(\*|/\*)~', $codigo)) {
                    continue;
                }
                if (preg_match('~window\.prompt\s*\(~', $codigo)) {
                    $culpables[] = $archivo->getRelativePathname().':'.($n + 1);
                }
            }
        }

        $this->assertSame([], $culpables, 'Use pedir() en lugar de window.prompt().');
    }
}
