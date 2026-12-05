<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ÍNDICES DE CONSULTAS FRECUENTES (migración 2026_11_23_120000).
 *
 * Producción es MySQL 8.4 con expedientes reales y la suite corre en SQLite. Aquí se comprueba lo
 * que se puede sin un servidor MySQL: que cada índice existe con sus columnas y no es único, que la
 * migración se puede repetir, que down() quita solo lo suyo y respeta índices ajenos, que el
 * `migrate --pretend` solo crea índices, y que el SQL que Laravel arma para MySQL es solo
 * `alter table ... add index` (sin abrir conexión: la conexión de esa prueba apunta a un puerto
 * cerrado y se comprueba que nunca se usó).
 */
class IndicesConsultasFrecuentesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRACION = '2026_11_23_120000_add_indexes_for_frequent_queries';

    /** [tabla, nombre, columnas]. La especificación va aparte de la migración, a propósito. */
    private const ESPERADOS = [
        ['studies', 'studies_study_date_index', ['study_date']],
        ['studies', 'studies_status_study_date_index', ['status', 'study_date']],
        ['payments', 'payments_created_at_index', ['created_at']],
        ['patients', 'patients_created_at_index', ['created_at']],
        ['patients', 'patients_curp_index', ['curp']],
        ['patients', 'patients_email_index', ['email']],
        ['material_entries', 'material_entries_created_at_index', ['created_at']],
        ['study_material_consumptions', 'study_material_consumptions_created_at_index', ['created_at']],
        ['sterilization_loads', 'sterilization_loads_load_date_index', ['load_date']],
        ['alerts', 'alerts_target_role_created_at_index', ['target_role', 'created_at']],
    ];

    private ?object $migracion = null;

    public function test_las_migraciones_dejan_cada_indice_normal_con_sus_columnas(): void
    {
        foreach (self::ESPERADOS as [$tabla, $nombre, $columnas]) {
            $indice = $this->indice($tabla, $nombre);

            $this->assertNotNull($indice, "Falta el índice {$nombre} en {$tabla}.");
            $this->assertSame($columnas, $indice['columns'], "Columnas equivocadas en {$nombre}.");
            $this->assertFalse((bool) $indice['unique'], "{$nombre} no debe ser único: en producción puede haber repetidos o nulos.");
            $this->assertFalse((bool) $indice['primary']);
            $this->assertLessThanOrEqual(64, strlen($nombre), "{$nombre} pasa del límite de 64 caracteres de MySQL.");
        }
    }

    public function test_correrla_otra_vez_no_falla_ni_duplica(): void
    {
        $antes = $this->indicesDeLasTablas();

        $this->migracion()->up();
        $this->migracion()->up();

        $this->assertSame($antes, $this->indicesDeLasTablas());
    }

    public function test_down_quita_solo_sus_indices_y_up_los_repone(): void
    {
        $antes = $this->indicesDeLasTablas();

        $this->migracion()->down();
        $sinLosNuestros = $this->indicesDeLasTablas();
        // Bajarla dos veces tampoco truena (cada drop revisa antes que el índice exista).
        $this->migracion()->down();

        $quitados = array_keys(array_diff_key($antes, $sinLosNuestros));
        $nuestros = array_map(fn ($e) => "{$e[0]}.{$e[1]}", self::ESPERADOS);
        $this->assertEqualsCanonicalizing($nuestros, $quitados, 'down() quitó algo que no es suyo o dejó algo suyo.');
        $this->assertSame([], array_diff_key($sinLosNuestros, $antes));
        // Los dos índices compuestos que ya existían en esas tablas siguen ahí.
        $this->assertArrayHasKey('alerts.alerts_target_user_id_created_at_index', $sinLosNuestros);
        $this->assertArrayHasKey('sterilization_loads.sterilization_loads_warehouse_id_load_date_index', $sinLosNuestros);

        $this->migracion()->up();

        $this->assertSame($antes, $this->indicesDeLasTablas());
    }

    public function test_respeta_los_indices_equivalentes_que_ya_existan_con_otro_nombre(): void
    {
        $this->migracion()->down();

        // Uno que EMPIEZA por study_date (sirve igual a esas consultas) y uno idéntico en curp, ajenos.
        Schema::table('studies', fn (Blueprint $t) => $t->index(['study_date', 'branch_id'], 'legado_studies_fecha_unidad'));
        Schema::table('patients', fn (Blueprint $t) => $t->index(['curp'], 'legado_patients_curp'));
        // Uno con NUESTRO nombre pero otras columnas: no se recrea (chocaría) y down() no lo toca.
        Schema::table('patients', fn (Blueprint $t) => $t->index(['first_name'], 'patients_email_index'));
        // Uno que empieza por status pero NO sigue con study_date: no cubre el compuesto.
        Schema::table('studies', fn (Blueprint $t) => $t->index(['status', 'branch_id'], 'legado_studies_estado_unidad'));

        $this->migracion()->up();

        $this->assertNull($this->indice('studies', 'studies_study_date_index'), 'Duplicó un índice que ya empezaba por study_date.');
        $this->assertNull($this->indice('patients', 'patients_curp_index'), 'Duplicó el índice de CURP que ya existía.');
        $this->assertSame(['first_name'], $this->indice('patients', 'patients_email_index')['columns']);
        $this->assertSame(['status', 'study_date'], $this->indice('studies', 'studies_status_study_date_index')['columns']);
        $this->assertNotNull($this->indice('alerts', 'alerts_target_role_created_at_index'));

        $this->migracion()->down();

        $this->assertNotNull($this->indice('studies', 'legado_studies_fecha_unidad'), 'down() borró un índice ajeno.');
        $this->assertNotNull($this->indice('patients', 'legado_patients_curp'), 'down() borró un índice ajeno.');
        $this->assertNotNull($this->indice('studies', 'legado_studies_estado_unidad'), 'down() borró un índice ajeno.');
        $this->assertSame(['first_name'], $this->indice('patients', 'patients_email_index')['columns'], 'down() borró un índice ajeno que usaba nuestro nombre.');
        $this->assertNull($this->indice('studies', 'studies_status_study_date_index'));
        $this->assertNull($this->indice('alerts', 'alerts_target_role_created_at_index'));
    }

    public function test_migrate_pretend_solo_crea_indices_y_no_toca_columnas(): void
    {
        // Pendiente solo dentro de la transacción de esta prueba (RefreshDatabase la deshace).
        DB::table('migrations')->where('migration', self::MIGRACION)->delete();

        $codigo = Artisan::call('migrate', ['--pretend' => true, '--path' => $this->ruta(), '--realpath' => true]);
        $salida = Artisan::output();

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString(self::MIGRACION, $salida);

        $ddl = [];
        foreach (preg_split('/\R/', $salida) as $renglon) {
            $sql = trim(preg_replace('/^\s*⇂\s*/u', '', $renglon, 1, $esConsulta));
            if ($esConsulta && stripos($sql, 'select') !== 0) {
                $ddl[] = $sql;
            }
        }

        $esperado = array_map(
            fn ($e) => sprintf('create index "%s" on "%s" (%s)', $e[1], $e[0], implode(', ', array_map(fn ($c) => "\"{$c}\"", $e[2]))),
            self::ESPERADOS
        );
        $this->assertSame($esperado, $ddl, "El --pretend trae algo más que crear estos índices:\n{$salida}");
        foreach ($ddl as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(drop|alter|rename|unique|column)\b/i', $sql);
        }
    }

    public function test_el_sql_para_mysql_solo_agrega_indices_y_no_abre_conexion(): void
    {
        config(['database.connections.mysql_sin_servidor' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'his_prueba',
            'username' => 'nadie', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true, 'engine' => null,
        ]]);

        try {
            $mysql = DB::connection('mysql_sin_servidor');
            $consultas = $mysql->pretend(function () {
                $antes = DB::getDefaultConnection();
                DB::setDefaultConnection('mysql_sin_servidor');
                try {
                    $this->migracion()->up();
                } finally {
                    DB::setDefaultConnection($antes);
                }
            });

            $this->assertNotInstanceOf(\PDO::class, $mysql->getRawPdo(), 'La prueba abrió una conexión a MySQL.');
        } finally {
            DB::purge('mysql_sin_servidor');
        }

        $ddl = array_values(array_filter(array_column($consultas, 'query'), fn ($q) => stripos($q, 'select') !== 0));
        $esperado = array_map(
            fn ($e) => sprintf('alter table `%s` add index `%s`(%s)', $e[0], $e[1], implode(', ', array_map(fn ($c) => "`{$c}`", $e[2]))),
            self::ESPERADOS
        );

        $this->assertSame($esperado, $ddl);
        foreach ($ddl as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(drop|modify|change|rename|column|unique)\b/i', $sql);
        }
    }

    private function migracion(): object
    {
        return $this->migracion ??= require $this->ruta();
    }

    private function ruta(): string
    {
        $ruta = database_path('migrations/'.self::MIGRACION.'.php');
        $this->assertFileExists($ruta);

        return $ruta;
    }

    /** @return array{name: string, columns: list<string>, unique: bool, primary: bool}|null */
    private function indice(string $tabla, string $nombre): ?array
    {
        foreach (Schema::getIndexes($tabla) as $indice) {
            if ($indice['name'] === $nombre) {
                return $indice;
            }
        }

        return null;
    }

    /** «tabla.nombre» => columnas, de todas las tablas que toca la migración. */
    private function indicesDeLasTablas(): array
    {
        $todos = [];
        foreach (array_unique(array_column(self::ESPERADOS, 0)) as $tabla) {
            foreach (Schema::getIndexes($tabla) as $indice) {
                $todos["{$tabla}.{$indice['name']}"] = $indice['columns'];
            }
        }
        ksort($todos);

        return $todos;
    }
}
