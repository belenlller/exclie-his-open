<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Cada prueba arranca sin el caché en memoria de Configuración de la anterior.
        \App\Models\Setting::flushCache();

        // Los tests HTTP no dependen de assets compilados de Vite.
        $this->withoutVite();
    }
}
