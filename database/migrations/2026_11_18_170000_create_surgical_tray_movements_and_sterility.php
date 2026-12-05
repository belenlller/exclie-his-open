<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CEYE, simulacro 2 (18-nov-2026): bitácora de movimientos por charola, método de
 * esterilización y vigencia (vapor 30 días, plasma 365 días).
 *
 * - `sterilization_loads.method`: vapor | plasma. Las cargas que ya existen quedan como
 *   «vapor» por el default (así trabaja hoy el autoclave de la clínica).
 * - `surgical_trays.sterilized_at|sterile_until|sterilization_method`: se llenan cuando una
 *   carga queda conforme. Nulas = «sin fecha de esterilización registrada»: las charolas que
 *   hoy están disponibles NO se bloquean ni se caducan hasta su siguiente carga.
 * - `surgical_tray_movements`: append-only. La FK a la charola es nullOnDelete y se guarda
 *   `tray_code`: si una charola sin historial se elimina, su bitácora sobrevive.
 *
 * ADITIVA: una tabla nueva y columnas nulas o con default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sterilization_loads', function (Blueprint $table) {
            if (! Schema::hasColumn('sterilization_loads', 'method')) {
                $table->string('method', 10)->default('vapor')->after('cycle_number');
            }
        });

        Schema::table('surgical_trays', function (Blueprint $table) {
            if (! Schema::hasColumn('surgical_trays', 'sterilized_at')) {
                $table->timestamp('sterilized_at')->nullable()->after('last_sterilization_load_id');
            }
            if (! Schema::hasColumn('surgical_trays', 'sterile_until')) {
                $table->timestamp('sterile_until')->nullable()->after('sterilized_at');
            }
            if (! Schema::hasColumn('surgical_trays', 'sterilization_method')) {
                $table->string('sterilization_method', 10)->nullable()->after('sterile_until');
            }
        });

        if (! Schema::hasTable('surgical_tray_movements')) {
            Schema::create('surgical_tray_movements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('surgical_tray_id')->nullable()->constrained('surgical_trays')->nullOnDelete();
                $table->string('tray_code', 40);
                $table->string('event', 30);
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20)->nullable();
                $table->timestamp('occurred_at');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
                $table->foreignId('sterilization_load_id')->nullable()->constrained('sterilization_loads')->nullOnDelete();
                $table->string('method', 10)->nullable();
                $table->timestamp('sterile_until')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->index(['surgical_tray_id', 'occurred_at'], 'tray_mov_tray_occurred_idx');
                $table->index('occurred_at', 'tray_mov_occurred_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('surgical_tray_movements');
        Schema::table('surgical_trays', function (Blueprint $table) {
            foreach (['sterilization_method', 'sterile_until', 'sterilized_at'] as $c) {
                if (Schema::hasColumn('surgical_trays', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::table('sterilization_loads', function (Blueprint $table) {
            if (Schema::hasColumn('sterilization_loads', 'method')) {
                $table->dropColumn('method');
            }
        });
    }
};
