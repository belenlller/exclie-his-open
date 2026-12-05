<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alta de paciente con lo que el médico sabe en ese momento (observación de Admisión, 27-oct-2026):
 * a veces sólo nombre y edad. `birth_date` y `phone_primary` eran NOT NULL — la alta rápida de la
 * agenda ya validaba la fecha como opcional y aun así truenaba en el INSERT.
 *
 * Sólo se RELAJA (NOT NULL → NULL) y se AGREGA una columna: nada se pierde. `birth_date_estimated`
 * marca la fecha calculada desde la edad, para no presentarla como dato real (NOM-004 pide la
 * edad en la ficha de identificación, no la fecha).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->date('birth_date')->nullable()->change();
            $table->string('phone_primary')->nullable()->change();
        });
        if (! Schema::hasColumn('patients', 'birth_date_estimated')) {
            Schema::table('patients', function (Blueprint $table) {
                $table->boolean('birth_date_estimated')->default(false)->after('birth_date');
            });
        }
    }

    public function down(): void
    {
        // Volver a NOT NULL fallaría con las altas ya hechas sin fecha o sin teléfono: no se revierte.
        if (Schema::hasColumn('patients', 'birth_date_estimated')) {
            Schema::table('patients', function (Blueprint $table) {
                $table->dropColumn('birth_date_estimated');
            });
        }
    }
};
