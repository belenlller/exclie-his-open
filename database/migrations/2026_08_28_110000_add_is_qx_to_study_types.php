<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M1 · Cada servicio sabe a qué agenda va (paquete 22-ago-2026).
 *
 * `study_types.is_qx` parte el catálogo en dos:
 *   - QUIRÓFANO  → AgendaQX (`/agenda-qx`): programa `surgeries` en `operating_rooms`.
 *   - CONSULTORIO→ Lista de Trabajo (`/main`): registra el estudio del día en recepción.
 *     En la clínica NO existe un `Agenda.vue` radiológico ni citas por consultorio
 *     (`appointments`): la agenda estándar/no quirúrgica ES la Lista de Trabajo, que
 *     es donde recepción da de alta el procedimiento con `POST /studies`.
 *
 * La separación se sostiene en el SERVIDOR: no basta con filtrar el <select>, porque un
 * POST directo (o un formulario viejo en caché) colaría una rinoplastia en recepción.
 *
 * BACKFILL POR EVIDENCIA, no por lista de nombres escrita a mano:
 *   (a) el servicio YA tiene cirugías programadas (`surgeries` → `studies` →
 *       `study_study_type`). Es la evidencia más dura que existe: alguien ya lo llevó
 *       a un quirófano.
 *   (b) el servicio pertenece a una modalidad QUIRÚRGICA. En his-app las modalidades
 *       son departamentos: las radiológicas (CT/US/DX/XA, herencia del RIS) y las que
 *       vengan del legacy son de gabinete/consultorio; la quirúrgica es la que crea
 *       SurgicalCatalogSeeder con código `QX` / nombre «Cirugía». Se compara por código
 *       Y por nombre (`Cirug…`, `Quir…`) para sobrevivir al white-label, que renombra
 *       los catálogos por cliente.
 *
 * VÁLVULA DE SEGURIDAD (instalación con datos reales). La clínica es una clínica quirúrgica:
 * en la base de trabajo los 5 servicios del catálogo cuelgan de la modalidad «Cirugía».
 * Si el criterio (b) se traga el catálogo ACTIVO entero, esa modalidad no está separando
 * nada —es el departamento único de la instalación— y dejar la Lista de Trabajo sin un
 * solo servicio seleccionable tumbaría la recepción. En ese caso se aplica SOLO la
 * evidencia dura (a). Si la instalación sí tiene varias modalidades, (b) manda.
 *
 * Lo que quede mal clasificado se corrige a mano en Catálogos → Servicios (columna
 * «Agenda» + casilla «Es QX»): la clasificación es DATO, no código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('study_types', 'is_qx')) {
            return; // idempotente: si ya está, no se vuelve a agregar ni se re-clasifica
        }

        Schema::table('study_types', function (Blueprint $table) {
            $table->boolean('is_qx')->default(false)->after('is_interpretable');
            // El filtro de las dos agendas es siempre (is_qx, active).
            $table->index(['is_qx', 'active'], 'study_types_is_qx_active_index');
        });

        // (a) Evidencia dura: servicios que ya tienen cirugías programadas.
        $porCirugias = collect();
        if (Schema::hasTable('surgeries') && Schema::hasTable('study_study_type')) {
            $porCirugias = DB::table('surgeries')
                ->join('study_study_type', 'study_study_type.study_id', '=', 'surgeries.study_id')
                ->whereNotNull('surgeries.study_id')
                ->distinct()
                ->pluck('study_study_type.study_type_id');
        }

        // (b) Pertenencia a una modalidad quirúrgica.
        $porModalidad = collect();
        if (Schema::hasTable('modalities')) {
            $porModalidad = DB::table('study_types')
                ->join('modalities', 'modalities.id', '=', 'study_types.modality_id')
                ->where(function ($q) {
                    $q->where('modalities.code', 'QX')
                        ->orWhere('modalities.name', 'like', 'Cirug%')
                        ->orWhere('modalities.name', 'like', 'Quir%');
                })
                ->pluck('study_types.id');
        }

        $ids = $porCirugias->merge($porModalidad)->filter()->unique()->values();

        // Válvula: si (a)+(b) marca TODO el catálogo activo, (b) no separa nada en esta
        // instalación. Se cae a la evidencia dura para no dejar la Lista de Trabajo sin
        // un solo servicio que registrar.
        $activos = DB::table('study_types')->where('active', true)->pluck('id');
        if ($activos->isNotEmpty() && $activos->diff($ids)->isEmpty()) {
            $ids = $porCirugias->filter()->unique()->values();
        }

        // En trozos: el catálogo de un hospital no cabe en un solo IN().
        foreach ($ids->chunk(500) as $chunk) {
            DB::table('study_types')->whereIn('id', $chunk->all())->update(['is_qx' => true]);
        }
    }

    public function down(): void
    {
        // El índice se suelta ANTES que la columna: si no, MySQL se queja del índice
        // que referencia una columna inexistente y SQLite reconstruye la tabla con un
        // índice huérfano. Ambos pasos con guarda, para poder repetir el down.
        if (Schema::hasIndex('study_types', 'study_types_is_qx_active_index')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->dropIndex('study_types_is_qx_active_index');
            });
        }

        if (Schema::hasColumn('study_types', 'is_qx')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->dropColumn('is_qx');
            });
        }
    }
};
