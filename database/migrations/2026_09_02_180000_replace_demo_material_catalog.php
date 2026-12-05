<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * RETIRA EL CATÁLOGO DE INSUMOS DE DEMOSTRACIÓN.
 *
 * La clínica entregó su catálogo real el 2026-09-02 (403 insumos, el catálogo de insumos de la clínica)
 * con la instrucción de sustituir el que traía el sistema. Los seis que había eran de
 * demostración, sembrados para que las pantallas de Inventarios no nacieran vacías.
 *
 * ── POR QUÉ POR NOMBRE EXACTO Y NO «TODO LO QUE NO ESTÉ EN EL NUEVO» ────────────────────
 * Una regla del tipo «borra lo que no venga en la lista» borraría también lo que la clínica
 * capture a mano mañana, y lo haría en cada arranque. Se nombran los seis, se borran esos, y
 * la migración no vuelve a correr.
 *
 * ── LAS DEPENDENCIAS ────────────────────────────────────────────────────────────────────
 * Cuatro tablas apuntan a `materials` con RESTRICT y bloquean el borrado: la receta de
 * insumos por servicio (BOM), los consumos registrados en procedimientos, los renglones de
 * órdenes de compra y el libro de controlados. Se limpian sólo las filas de ESTOS seis
 * materiales, en orden.
 *
 * ⚠️ SI HUBIERA UN CONSUMO REAL, NO SE BORRA. Un consumo es parte del expediente de una
 * paciente y de lo que se le cobró. Por eso la migración se detiene si el sistema ya está
 * declarado en uso real (`clinic_live`): en ese caso los seis se DESACTIVAN en vez de
 * borrarse — dejan de ofrecerse y el histórico sigue cuadrando.
 */
return new class extends Migration
{
    /** Los seis insumos de demostración, por nombre exacto. */
    private const DEMO = [
        'Guantes estériles par',
        'Gasas estériles 10x10',
        'Jeringa 10 ml',
        'Sutura nylon 4-0',
        'Lidocaína 2% 50 ml',
        'Implante mamario anatomico 350cc *@',
    ];

    public function up(): void
    {
        $ids = DB::table('materials')->whereIn('name', self::DEMO)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        // En una base ya declarada con datos reales no se borra nada: se desactiva.
        $enUsoReal = (bool) DB::table('settings')->where('key', 'clinic_live')->value('value');

        if ($enUsoReal) {
            DB::table('materials')->whereIn('id', $ids)->update(['active' => false]);

            return;
        }

        // Dependencias que bloquean (RESTRICT), en orden.
        DB::table('study_type_materials')->whereIn('material_id', $ids)->delete();
        DB::table('study_material_consumptions')->whereIn('material_id', $ids)->delete();
        DB::table('purchase_order_items')->whereIn('material_id', $ids)->delete();
        DB::table('controlled_substance_entries')->whereIn('material_id', $ids)->delete();

        // El resto (existencias, lotes, entradas, ligas con proveedor) cae por CASCADE.
        DB::table('materials')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        // No se reviven insumos de demostración: el catálogo bueno es el de la clínica.
    }
};
