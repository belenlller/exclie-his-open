<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CEYE (LISTA DE INSTRUMENTAL, 29-oct-2026): «que se pueda abrir una pestaña de instrumental extra»
 * (Kelly, Forester, Allis… por piezas) y «libre, que nos deje escribir todo el material extra de
 * consumo» (puntas de cauterio, ligas, bolsas para patología, quitagrapas, Hypafix…).
 * ADITIVA: dos columnas nulas en la carga de esterilización.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sterilization_loads', function (Blueprint $table) {
            if (! Schema::hasColumn('sterilization_loads', 'extra_instruments')) {
                $table->json('extra_instruments')->nullable()->after('notes');
            }
            if (! Schema::hasColumn('sterilization_loads', 'extra_material')) {
                $table->text('extra_material')->nullable()->after('extra_instruments');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sterilization_loads', function (Blueprint $table) {
            foreach (['extra_material', 'extra_instruments'] as $c) {
                if (Schema::hasColumn('sterilization_loads', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
