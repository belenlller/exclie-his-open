<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requisitos del checklist preoperatorio que cumple un documento del procedimiento (1-dic-2026).
 *
 * Recorrido de pruebas del 30-nov: subir el PDF de un estudio en «Documentos del procedimiento»
 * no marcaba el requisito; solo contaba si antes se hacía la solicitud de laboratorio y se cargaba
 * ahí. Ahora quien sube el documento dice explícitamente qué requisitos cumple (p. ej. `["bh",
 * "qs"]` o `["valoracion_preanestesica"]`), y el checklist lo cuenta «por documento». No se adivina
 * por el título.
 *
 * Solo AGREGA una columna nula: los adjuntos ya subidos quedan como estaban (sin requisito).
 * down() la quita: es la columna que esta misma migración creó.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('clinical_files', 'preop_requirements')) {
            return;
        }
        Schema::table('clinical_files', function (Blueprint $table) {
            $table->json('preop_requirements')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('clinical_files', 'preop_requirements')) {
            Schema::table('clinical_files', function (Blueprint $table) {
                $table->dropColumn('preop_requirements');
            });
        }
    }
};
