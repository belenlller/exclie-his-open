<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Sin efecto en una instalación nueva.
 *
 * Corregía el teléfono del membrete de una instalación anterior. El teléfono de cada
 * instalación se captura en Configuración → Datos de la empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        // no-op (ver cabecera)
    }

    public function down(): void
    {
        // no-op
    }
};
