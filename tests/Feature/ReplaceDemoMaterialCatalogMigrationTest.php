<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\Setting;
use Database\Seeders\ProductionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LA MIGRACIÓN QUE RETIRA EL CATÁLOGO DE DEMOSTRACIÓN, CONTRA UNA BASE QUE SÍ LO TIENE.
 *
 * ── POR QUÉ HACE FALTA ESTA PRUEBA ──────────────────────────────────────────────────────
 * En la suite las migraciones corren sobre una base VACÍA: no hay insumos de demostración,
 * así que la migración sale por su `return` temprano y su lógica de verdad no se ejecuta
 * nunca. Verde en pruebas, sin haber probado nada.
 *
 * Y la base de la clínica NO está vacía. `SurgicalCatalogSeeder` ató esos seis insumos a los
 * servicios quirúrgicos (`study_type_materials`), que es una llave con RESTRICT: un DELETE
 * directo revienta con violación de integridad. Como esto corre en el arranque del
 * contenedor, esa excepción no sería un renglón rojo en una consola — sería Cloud Run sin
 * levantar y la clínica sin sistema.
 *
 * Aquí se arma a mano el estado que tiene la clínica —los seis insumos con sus referencias—
 * y se corre la migración real contra él.
 */
class ReplaceDemoMaterialCatalogMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const DEMO = [
        'Guantes estériles par',
        'Gasas estériles 10x10',
        'Jeringa 10 ml',
        'Sutura nylon 4-0',
        'Lidocaína 2% 50 ml',
        'Implante mamario anatomico 350cc *@',
    ];

    public function test_retira_los_insumos_de_demostracion_aunque_esten_referenciados(): void
    {
        $this->seed(ProductionBaseSeeder::class);
        $ids = $this->reponerElEstadoDeLaClinica();

        $this->correrLaMigracion();

        $this->assertSame(
            0,
            Material::whereIn('name', self::DEMO)->count(),
            'Quedaron insumos de demostración en el catálogo de la clínica.'
        );
        $this->assertSame(
            0,
            DB::table('study_type_materials')->whereIn('material_id', $ids)->count(),
            'Quedaron recetas de servicio apuntando a insumos borrados.'
        );
        $this->assertSame(
            0,
            DB::table('controlled_substance_entries')->whereIn('material_id', $ids)->count()
        );
    }

    public function test_si_la_clinica_ya_esta_en_uso_real_los_desactiva_en_vez_de_borrarlos(): void
    {
        // Un asiento del libro de controlados o un consumo son parte del expediente de una
        // paciente y de lo que se le cobró. Borrarlos para limpiar un catálogo sería romper
        // el histórico — y es justo lo primero que buscaría una revisión.
        $this->seed(ProductionBaseSeeder::class);
        $ids = $this->reponerElEstadoDeLaClinica();
        Setting::updateOrCreate(['key' => 'clinic_live'], ['value' => '1']);

        $this->correrLaMigracion();

        $this->assertSame(
            count(self::DEMO),
            Material::whereIn('name', self::DEMO)->count(),
            'En uso real no se borra ningún insumo: se desactiva.'
        );
        $this->assertSame(
            0,
            Material::whereIn('name', self::DEMO)->where('active', true)->count(),
            'Los insumos de demostración siguen ofreciéndose para captura.'
        );
        $this->assertSame(
            count($ids),
            DB::table('controlled_substance_entries')->whereIn('material_id', $ids)->count(),
            'Se perdieron asientos del libro de controlados.'
        );
    }

    /**
     * Repone el estado que tiene la base viva: los seis insumos de demostración, atados a un
     * servicio quirúrgico y con un asiento en el libro de controlados cada uno.
     *
     * @return array<int, int>
     */
    private function reponerElEstadoDeLaClinica(): array
    {
        $servicio = DB::table('study_types')->value('id');
        $this->assertNotNull($servicio, 'Sin servicios quirúrgicos no se puede reponer el estado real.');

        $ids = [];
        foreach (self::DEMO as $nombre) {
            $id = DB::table('materials')->insertGetId([
                'name' => $nombre,
                'min_quantity' => 5,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $ids[] = $id;

            // La receta de insumos por servicio: la liga con RESTRICT que sí existe en la clínica.
            DB::table('study_type_materials')->insert([
                'study_type_id' => $servicio,
                'material_id' => $id,
                'quantity' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Y el libro de controlados, que es la referencia que NUNCA debe perderse.
            DB::table('controlled_substance_entries')->insert([
                'material_id' => $id,
                'material_name' => $nombre,
                'cofepris_fraction' => 4,
                'movement' => 'entrada',
                'quantity' => 1,
                'balance_after' => 1,
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    /** Corre la migración de verdad, no una copia de su lógica. */
    private function correrLaMigracion(): void
    {
        $ruta = database_path('migrations/2026_09_02_180000_replace_demo_material_catalog.php');
        $this->assertFileExists($ruta);

        $migracion = require $ruta;
        $migracion->up();
    }
}
