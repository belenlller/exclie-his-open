<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nota de enfermería con PAE (Proceso de Atención de Enfermería) en el Registro Clínico de
 * Enfermería (impreso n.º 28). Observación de Hospitalización del 27-oct-2026: «agregar la nota
 * de enfermería con PAE». Valoración → diagnóstico de enfermería → objetivo → intervenciones →
 * evaluación. De solo-anexar como el resto de la hoja: se anula con motivo, no se edita.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nursing_pae_notes')) {
            return;
        }
        Schema::create('nursing_pae_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->dateTime('recorded_at');
            $table->string('shift', 4)->nullable();
            $table->text('valoracion');
            $table->text('diagnostico');
            $table->text('objetivo')->nullable();
            $table->text('intervenciones');
            $table->text('evaluacion')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nursing_pae_notes');
    }
};
