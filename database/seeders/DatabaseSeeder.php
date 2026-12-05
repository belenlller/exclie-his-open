<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Payer;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Siembra el demo como CENTRO DE CIRUGÍA de corta estancia, no como RIS.
     *
     * Purga RIS→HIS (decisiones de producto 2026-07-23):
     *  - Sucursal ÚNICA "Unidad Principal".
     *  - SIN modalidades de radiología (TAC/RX/RM/USG); la única modalidad es Cirugía (QX),
     *    que crea SurgicalCatalogSeeder. Sin servicios de imagen ni sus precios.
     *  - SIN equipos de imagen.
     *  - Los usuarios demo son @his.test (DemoUsersSeeder).
     *  - Los folios demo (DemoDataSeeder) se generan sobre los servicios QUIRÚRGICOS, así que
     *    el dashboard/reportes se ven vivos como un centro de cirugía. Por eso el orden importa:
     *    primero usuarios + catálogo quirúrgico, DESPUÉS los datos demo.
     */
    public function run(): void
    {
        // 1. Sucursal única.
        Branch::create([
            'name' => 'Unidad Principal',
            'address' => 'Plaza Ejemplo, Av. Ficticia #100, local 1, Col. Centro, C.P. 00000, Ciudad Ejemplo, Estado Ejemplo',
        ]);

        // 1.5 Identidad de la empresa (white label: dato, no código). Antes se escribía
        //     aquí, a mano y con el domicilio DEMO — que es exactamente lo que salía
        //     impreso en los membretes. Ahora la siembra `ClinicIdentitySeeder`, que trae
        //     la identidad comercial Y la fiscal y es idempotente línea a línea.
        $this->call(ClinicIdentitySeeder::class);

        // 2. Convenios / dependencias (genéricos, no radiológicos).
        Payer::create(['name' => 'Público en General']);
        Payer::create(['name' => 'IMSS']);
        Payer::create(['name' => 'ISSSTE']);
        Payer::create(['name' => 'Pensiones']);

        // 3. Catálogo de modelos de IA con tarifas + paquetes de recarga (idempotentes).
        $this->call(AiModelsSeeder::class);
        $this->call(AiRechargePackagesSeeder::class);

        // 4. Usuarios de prueba por rol (@his.test): admin, médico, recepción, caja, técnico,
        //    capturista. DemoDataSeeder los usa como cobradores/médico → van ANTES.
        $this->call(DemoUsersSeeder::class);

        // 5. Catálogo quirúrgico: modalidad Cirugía (QX) + servicios demo con tarifario y BOM.
        //    Es la ÚNICA modalidad del demo.
        $this->call(SurgicalCatalogSeeder::class);

        // 5.5 Árbol canónico de categorías/subcategorías de producto (ESTRUCTURA, no
        //     datos: aquí no se siembra ni un producto). Va ANTES de cualquier
        //     seeder de insumos para que haya dónde clasificarlos. Idempotente
        //     por slug: nunca pisa un renombre hecho por la unidad.
        $this->call(ProductCategorySeeder::class);

        // 6. Almacenes por sucursal (General + CEYE) y camas/carro rojo/CIE inicial.
        $this->call(WarehouseSeeder::class);
        $this->call(WardSeeder::class);

        // 7. Datos demo ricos (pacientes/estudios/cobros) sobre los servicios quirúrgicos.
        $this->call(DemoDataSeeder::class);

        // 8. Catálogo CIE-10 + CIE-11 (medical_catalogs, bulk insert). No vienen en el repositorio:
        //    el seeder avisa de dónde obtenerlos y sigue (ver README, «Catálogos de diagnósticos»).
        $this->call(MedicalCatalogsSeeder::class);

        // 9. Procedimiento quirúrgico DEMO con todos los documentos clínicos llenos
        //    (para ver los impresos con membrete). Sin PHI, idempotente.
        $this->call(DemoSurgicalDocsSeeder::class);

        // Demo de las mejoras de corta estancia (implantes trazados, PADSS/Caprini, seguimiento, CRM, COFEPRIS).
        $this->call(DemoShortStaySeeder::class);

        // 10. Personal (art. 132 LFT): catálogo de incidencias y plantillas de horario.
        //     NO enciende `personal_enabled` ni siembra empleados/PINes — ver el
        //     docblock del seeder: el kiosco `/checador` es público y aquí hay
        //     personal real, así que la bandera se prende A MANO desde Configuración.
        $this->call(PersonalCatalogSeeder::class);

        // 11. Tipos de terapia de rehabilitación (SPEC §3). ESTRUCTURA, no datos: siembra el
        //     catálogo para que el consultorio pueda capturar sesiones desde el día uno.
        //     Idempotente por nombre: no pisa renombres ni bajas hechos por la unidad.
        $this->call(TherapyTypeSeeder::class);

        // 12. Áreas de BITÁCORA (SPEC §3). ⚠️ PROVISIONALES y marcadas como tales: la spec
        //     pide expresamente la clasificación a enfermería y biomédica, y todavía no la
        //     dan. Se siembran cinco áreas evidentes para que la pantalla no nazca vacía;
        //     cuando llegue la definitiva se captura desde la pantalla, sin tocar código.
        $this->call(LogAreaSeeder::class);

        // 13. Médicos credencializados DEMO (SPEC §3): uno por clasificación, con cédulas
        //     marcadas `FICTICIA-` y SIN un solo dato bancario o fiscal. Ver el docblock del
        //     seeder: una cédula real de un tercero no se copia, y un CLABE falso en la base
        //     acaba usándose para pagar.
        $this->call(DoctorCredentialingDemoSeeder::class);

        // 14. PERFILES DE ACCESO (spec §2 + «borrón y cuenta nueva», decisión de producto, 2026-08-28).
        //     Va AL FINAL a propósito: siembra los siete puestos de la clínica y después
        //     migra a TODOS los usuarios que ya existan —los cree quien los cree— a su
        //     perfil equivalente. Si corriera antes, los usuarios sembrados después se
        //     quedarían sin perfil y por lo tanto sin permisos.
        $this->call(AccessProfileSeeder::class);
    }
}
