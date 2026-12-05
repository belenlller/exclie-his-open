<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * La suite corre en el idioma de producción, venga de donde venga el `.env`. El build del servidor
 * copia `.env.example` (APP_LOCALE=en) y la máquina local usa español: el 10-nov-2026 una prueba que
 * buscaba el texto del aviso pasó aquí y tumbó el build allá (579a4b8). Lo fija `phpunit.xml`.
 */
class SuiteEnEspanolTest extends TestCase
{
    public function test_la_suite_corre_en_espanol_como_produccion(): void
    {
        $this->assertSame('es', app()->getLocale());
        $this->assertSame('es', config('app.fallback_locale'));
    }
}
