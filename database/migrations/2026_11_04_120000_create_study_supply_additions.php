<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COBRO POR ÁREA Y ADICIONALES (respuesta de la clínica del 31-oct-2026 y de almacén del 03-nov):
 * «Todo se cobra y se carga en la misma cuenta, material usado en quirófano y piso, hasta el final
 * que la paciente se va de alta… nos deben aparecer los cargos que realizó cada departamento» y «sí
 * se deben cobrar los insumos fuera de paquete» (el medicamento que indica el anestesiólogo en piso).
 *
 * ADITIVA:
 *  · `study_supply_additions`: cada insumo o medicamento que se agrega DESPUÉS del quirófano
 *    (recuperación, hospitalización) es un renglón propio con área, quién lo indicó, quién lo
 *    registró y cuándo. Descuenta inventario y entra a la cuenta al registrarse. No se borra: se
 *    anula con motivo (devuelve la existencia y anula su cargo).
 *  · `study_charges.area`: de qué área viene cada renglón de la cuenta (NULL en los anteriores).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('study_supply_additions')) {
            Schema::create('study_supply_additions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
                $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
                $table->string('area', 20);
                $table->decimal('quantity', 10, 2);
                $table->string('ordered_by', 150)->nullable();
                $table->string('notes', 255)->nullable();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('recorded_at');
                $table->foreignId('study_charge_id')->nullable()->constrained('study_charges')->nullOnDelete();
                $table->dateTime('voided_at')->nullable();
                $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('void_reason', 255)->nullable();
                $table->timestamps();
                $table->index(['study_id', 'voided_at']);
            });
        }

        if (! Schema::hasColumn('study_charges', 'area')) {
            Schema::table('study_charges', function (Blueprint $table) {
                $table->string('area', 20)->nullable()->after('source');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('study_charges', 'area')) {
            Schema::table('study_charges', function (Blueprint $table) {
                $table->dropColumn('area');
            });
        }
        Schema::dropIfExists('study_supply_additions');
    }
};
