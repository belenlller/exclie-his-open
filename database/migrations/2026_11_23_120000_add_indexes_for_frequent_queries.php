<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para consultas frecuentes que hoy recorren la tabla completa (inventario con EXPLAIN en
 * producción, 23-nov-2026). Cada índice lleva al lado la consulta del código que lo aprovecha.
 *
 * Solo AGREGA índices normales:
 *  - No son únicos: en producción puede haber CURP, correos o fechas repetidos o nulos, y un índice
 *    único fallaría al crearse o cambiaría lo que el sistema acepta guardar.
 *  - No toca columnas ni datos. En MySQL 8.4 agregar un índice secundario es DDL en línea (la tabla
 *    sigue leyéndose y escribiéndose mientras se construye).
 *  - Ninguno empieza por una columna con llave foránea: MySQL puede retirar en silencio el índice que
 *    creó para una FK si aparece otro que la sirva, y entonces el down() ya no podría quitar el
 *    nuestro (error 1553, «needed in a foreign key constraint»).
 *  - Nombres explícitos, todos de menos de 64 caracteres (límite de MySQL).
 *
 * Segura de repetir: antes de crear cada índice revisa si ya hay uno con ese nombre o uno que EMPIECE
 * por las mismas columnas (sirve igual a estas consultas). Como el DDL de MySQL no es transaccional,
 * si la migración se corta a medias deja creados los primeros y la siguiente corrida sigue donde se
 * quedó. down() quita solo los índices con el nombre y las columnas de esta lista: si up() se saltó
 * uno porque ya existía con otro nombre, ese otro no se toca.
 *
 * Lo que NO aprovecha estos índices sin cambiar la consulta (se dejó como está, a propósito): los
 * filtros con whereDate('study_date', ...) de la Lista de Trabajo y la bandeja médica, porque MySQL
 * compara date(study_date) y no puede recorrer el índice por rango.
 *
 * Comprobado con EXPLAIN en un MySQL 8.4 desechable con datos ficticios (23-nov-2026): MySQL solo
 * recorre un índice para «ORDER BY ... LIMIT n» cuando la tabla ocupa más páginas que n. Con tablas
 * chicas prefiere leerlas completas (y eso es barato); el índice entra solo conforme crecen.
 */
return new class extends Migration
{
    /** tabla => [nombre del índice => columnas, en orden] */
    private const INDICES = [
        'studies' => [
            // WorklistController.php:150 KPI «estudios de hoy»: whereBetween('study_date', [hoy 00:00, hoy 23:59]).
            // DashboardWidgetService.php:136, :149, :228, :246, :276, :291: whereBetween('study_date', periodo).
            // DashboardWidgetService.php:214 y :231: orderByDesc('study_date')->limit(6).
            'studies_study_date_index' => ['study_date'],
            // DashboardWidgetService.php:72-74 «cancelados del periodo»: where('status', CANCELADO)
            // ->whereBetween('study_date', periodo). Por su primera columna también sirve a los
            // conteos y listas por estado del tablero (:52, :56, :57, :75, :84, :86) y al filtro de estado de
            // WorklistController.php:119 e InterpretationController.php:128: where('status', $status).
            'studies_status_study_date_index' => ['status', 'study_date'],
        ],
        'payments' => [
            // WorklistController.php:159 KPI «cobrado hoy»: whereBetween('created_at', [hoy 00:00, hoy 23:59]).
            // DashboardWidgetService.php:259 y :293: whereBetween('created_at', periodo).
            'payments_created_at_index' => ['created_at'],
        ],
        'patients' => [
            // WorklistController.php:208, AgendaQxController.php:37 (50 pacientes recientes) y
            // DashboardWidgetService.php:87 (6): orderBy('created_at', 'desc')->limit(n).
            // PatientsController.php:484-491 (doble envío del alta): where('created_at', '>=', hace 2 min)
            // junto con el nombre; el rango de los últimos 2 minutos deja muy pocos renglones.
            'patients_created_at_index' => ['created_at'],
            // PatientsController.php:450: Rule::unique('patients', 'curp') en cada alta o edición con CURP.
            // PatientRegistrationController.php:137 y :165: Patient::where('curp', ...)->exists().
            'patients_curp_index' => ['curp'],
            // ResultPortalController.php:81 (portal público, «mándame mi enlace»): Patient::where('email', ...).
            'patients_email_index' => ['email'],
        ],
        'material_entries' => [
            // InventoryController.php:102-106: MaterialEntry::...->latest()->limit(80) (ORDER BY created_at DESC).
            'material_entries_created_at_index' => ['created_at'],
        ],
        'study_material_consumptions' => [
            // InventoryController.php:174-179 (costeo, solo con inventario avanzado encendido):
            // StudyMaterialConsumption::...->latest()->limit(400) (ORDER BY created_at DESC).
            'study_material_consumptions_created_at_index' => ['created_at'],
        ],
        'sterilization_loads' => [
            // InventoryController.php:196-201 (cargas de CEYE): orderByDesc('load_date')->limit(50). El índice
            // (warehouse_id, load_date) que ya existe no sirve aquí porque la consulta no filtra por almacén.
            'sterilization_loads_load_date_index' => ['load_date'],
        ],
        'alerts' => [
            // Alert.php:49-58 scopeForUser + AlertController.php:29-30, sondeada cada 90 s desde
            // AppLayout.vue:247: WHERE target_user_id = ? OR target_role = ? OR (ambos nulos)
            // ORDER BY created_at DESC LIMIT 50. Ya existe (target_user_id, created_at); con este
            // MySQL puede unir los dos índices (index_merge union) en vez de leer toda la tabla. Lo
            // elige solo cuando la tabla crece y la mayoría de las alertas van a una persona.
            'alerts_target_role_created_at_index' => ['target_role', 'created_at'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDICES as $tabla => $indices) {
            foreach ($indices as $nombre => $columnas) {
                if ($this->yaEstaCubierto($tabla, $nombre, $columnas)) {
                    continue;
                }

                Schema::table($tabla, function (Blueprint $table) use ($columnas, $nombre) {
                    $table->index($columnas, $nombre);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDICES as $tabla => $indices) {
            foreach ($indices as $nombre => $columnas) {
                if (! $this->existeEste($tabla, $nombre, $columnas)) {
                    continue;
                }

                Schema::table($tabla, function (Blueprint $table) use ($nombre) {
                    $table->dropIndex($nombre);
                });
            }
        }
    }

    /**
     * ¿Ya hay un índice con este nombre, o uno que empiece por estas columnas en el mismo orden? En
     * ambos casos crear otro sería duplicar (o fallar por nombre repetido).
     *
     * @param  list<string>  $columnas
     */
    private function yaEstaCubierto(string $tabla, string $nombre, array $columnas): bool
    {
        foreach (Schema::getIndexes($tabla) as $indice) {
            if (strcasecmp($indice['name'], $nombre) === 0) {
                return true;
            }
            if (array_slice($indice['columns'], 0, count($columnas)) === $columnas) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿Existe el índice con este nombre Y exactamente estas columnas? Es lo único que down() quita.
     *
     * @param  list<string>  $columnas
     */
    private function existeEste(string $tabla, string $nombre, array $columnas): bool
    {
        foreach (Schema::getIndexes($tabla) as $indice) {
            if (strcasecmp($indice['name'], $nombre) === 0 && $indice['columns'] === $columnas) {
                return true;
            }
        }

        return false;
    }
};
