<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kárdex de enfermería (MAR): un renglón equivocado se ANULA con motivo, ya no se borra.
 *
 * Hasta el 31-oct-2026 `DELETE /kardex-meds/{id}` hacía un borrado físico y sin asiento en
 * `audit_log`: lo que se ordenó ministrar a la paciente podía desaparecer del expediente sin
 * rastro (NOM-004: la corrección no borra el registro original). Mismo patrón que la hoja de
 * enfermería (`nursing_vital_signs`, `nursing_devices`…): `voided_at` + `voided_by` + `void_reason`.
 *
 * Solo agrega columnas NULL: los renglones existentes quedan vigentes y el código anterior
 * ignora las columnas (rollback de la revisión sin tocar la base).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nursing_kardex_meds', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nursing_kardex_meds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
