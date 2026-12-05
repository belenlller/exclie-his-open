<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CREDENCIALIZACIÓN COMPLETA (26-oct-2026).
 *
 * Al aprobar una solicitud del registro público, parte de lo que el médico capturó no tenía
 * dónde vivir en su expediente: cédula estatal, cédula estatal de especialidad, fechas de
 * certificación y recertificación del consejo y la póliza de responsabilidad civil. Se quedaba
 * sólo en la solicitud y nadie lo veía en Médicos. Lo mismo con enfermería: de su registro sólo
 * pasaban nombre, cédula y especialidad.
 *
 * CURP y RFC de enfermería NO se copian al catálogo: se quedan en la solicitud, detrás de la
 * vista de datos sensibles. El catálogo de enfermería viaja a varias pantallas.
 *
 * Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            if (! Schema::hasColumn('doctors', 'cedula_estatal')) {
                $table->string('cedula_estatal', 30)->nullable();
                $table->string('specialty_license_state', 50)->nullable();
                $table->date('council_certified_on')->nullable();
                $table->date('recertified_on')->nullable();
                $table->string('insurance_company', 255)->nullable();
                $table->string('insurance_policy', 60)->nullable();
                $table->decimal('insurance_coverage', 14, 2)->nullable();
                $table->date('insurance_expires_on')->nullable();
            }
        });

        Schema::table('nurses', function (Blueprint $table) {
            if (! Schema::hasColumn('nurses', 'email')) {
                $table->string('email', 255)->nullable();
                $table->string('phone', 40)->nullable();
                $table->date('birth_date')->nullable();
                $table->string('address', 500)->nullable();
                $table->string('university', 255)->nullable();
                $table->string('cedula_estatal', 30)->nullable();
                $table->unsignedBigInteger('credential_request_id')->nullable()->index();
            }
        });

        Schema::table('credential_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('credential_requests', 'user_id')) {
                // La cuenta de acceso que se le creó (o ligó) al aprobar.
                $table->unsignedBigInteger('user_id')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        // Aditiva: no se revierte en producción.
    }
};
