<?php

namespace Database\Seeders;

use App\Domain\Personal\RawPunch;
use App\Domain\Personal\Services\AttendanceIngestService;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Anesthesiologist;
use App\Models\AttendanceDevice;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Equipment;
use App\Models\Nurse;
use App\Models\ProductCategory;
use App\Models\ScheduleTemplate;
use App\Models\ScheduleTemplateDay;
use App\Models\Supplier;
use App\Models\Surgeon;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * DATOS DE DEMOSTRACIÓN de la clínica — personas y catálogos ficticios para que el sistema
 * se pueda usar, probar y enseñar.
 *
 * ── POR QUÉ EXISTE ──────────────────────────────────────────────────────────────────────
 * El recorrido del 02-sep-2026 midió que media clínica estaba inerte:
 *  · 0 empleados → nadie tenía PIN → **el checador no se podía probar**;
 *  · 4 de los 7 perfiles sin un solo usuario → cuatro cuadernillos del manual que nadie
 *    podía abrir, y cuatro matrices de permisos que nadie había visto funcionar;
 *  · la única sala vivía en una unidad de demostración ajena;
 *  · los 6 materiales, todos «Sin clasificar», con el catálogo COFEPRIS ya sembrado al lado.
 *
 * ── DATOS FICTICIOS, Y QUE SE NOTE ─────────────────────────────────────────────────────
 * el responsable del producto confirmó el 28-ago-2026 que esta base no tiene datos reales. Aquí no se siembra
 * NSS, CURP ni RFC: son datos personales y no tienen por qué existir inventados, ni siquiera
 * con formato válido, porque el día que entren datos reales nadie sabría cuáles son cuáles.
 *
 * ── LA BANDERA ─────────────────────────────────────────────────────────────────────────
 * Cuelga de `SEED_CLINICA_DEMO`, no del arranque normal. El día que la clínica capture
 * pacientes de verdad se apaga la variable y nada de esto vuelve a correr — sin tocar código
 * ni acordarse de borrar un `call()`. Es la misma compuerta que pide M-014 para los accesos
 * rápidos del login.
 *
 * ── LO QUE NO HACE ─────────────────────────────────────────────────────────────────────
 * NO enciende `personal_enabled`. Un clon hermano lo hizo desde su seeder y el auditor
 * midió `/checador` respondiendo 200 público en producción. Aquí la bandera la prende una
 * migración, una sola vez, y este archivo no la toca. Ver `PersonalCatalogSeeder`.
 *
 * Idempotente por nombre en todo: seguro de re-correr.
 */
class ClinicaDemoDataSeeder extends Seeder
{
    /** Los siete puestos, con el usuario que los estrena. Pública: el paso a producción la usa para retirarlos. */
    public const USUARIOS = [
        // [perfil, nombre, correo, rol legado de compatibilidad]
        ['admision', 'Laura Recepción', 'recepcion@his.test', UserRole::RECEPCION],
        ['almacen', 'Rakel Almacén', 'almacen@his.test', UserRole::ADMINISTRATIVO],
        ['enfermeria', 'Enf. Daniela Ruvalcaba', 'enfermeria@his.test', UserRole::ENFERMERIA],
        ['enfermera-quirurgica', 'Enf. Marisol Cárdenas Ortiz', 'enf.quirurgica@his.test', UserRole::ENFERMERIA],
        ['jefa-enfermeria', 'Enf. Guadalupe Terrazas', 'jefa.enfermeria@his.test', UserRole::ENFERMERIA],
        ['medico', 'Dr. Emiliano Vargas Sotelo', 'medico@his.test', UserRole::MEDICO],
        ['admin', 'Admin del Sistema', 'admin@his.test', UserRole::ADMIN],
    ];

    /** Equipo quirúrgico ficticio: [catálogo, nombre, especialidad, cédula, ¿expediente?, cuenta]. */
    public const EQUIPO_QUIRURGICO = [
        [Surgeon::class, 'Dr. Emiliano Vargas Sotelo', 'Cirugía plástica estética', '0000001', true, 'medico@his.test'],
        [Anesthesiologist::class, 'Dra. Renata Ibarra Quintana', 'Anestesiología', '0000002', true, null],
        [Nurse::class, 'Enf. Marisol Cárdenas Ortiz', 'Enfermería quirúrgica / instrumentista', '0000003', false, 'enf.quirurgica@his.test'],
    ];

    /** Expedientes laborales ficticios además de los siete usuarios. */
    public const PERSONAL_EXTRA = [
        ['Dra. Renata Ibarra Quintana', 'Anestesióloga'],
        ['C. Brenda Salcido Ortega', 'Intendencia'],
    ];

    /** Proveedor ficticio. */
    public const PROVEEDOR_DEMO = 'Proveedor de Demostración S.A. de C.V.';

    /** Salas y consultorios de la clínica (la agenda no puede ofrecer lo que no existe). */
    private const ESPACIOS = [
        ['Consultorio 1', 'CON-1', 1],
        ['Sala de recuperación 1', 'REC-1', 3],
        ['Sala de recuperación 2', 'REC-2', 3],
        ['CEYE', 'CEYE', 1],
    ];

    public function run(): void
    {
        // Segunda cerradura, además de la variable de entorno. Si la clínica ya
        // declaró que su base tiene datos reales, este seeder no corre aunque alguien deje
        // `SEED_CLINICA_DEMO=true` puesto por olvido. Sembrar personas y PINes ficticios
        // sobre una base con pacientes de verdad no se arregla después.
        if (\App\Support\ClinicMode::esReal()) {
            $this->command?->warn('ClinicaDemoDataSeeder: la clínica está en uso REAL. No se siembra nada.');

            return;
        }

        $unidad = Branch::where('name', 'Unidad Principal')->first();
        if (! $unidad) {
            $this->command?->warn('ClinicaDemoDataSeeder: no existe la unidad «Unidad Principal». Se omite.');

            return;
        }

        $this->usuariosPorPerfil($unidad);
        $this->espacios($unidad);
        $this->equipoQuirurgicoCredencializado($unidad);
        // La clasificación de insumos la hace el catálogo de insumos de la clínica, que es el dueño del
        // catálogo real de la clínica y corre en el arranque de producción. Aquí había un
        // SEGUNDO clasificador, escrito para los seis insumos de demostración que ya no
        // existen. Con el catálogo de verdad cargado habría hecho daño: sus reglas mandaban
        // todo «guante» a exploración (incluido el quirúrgico) e «implante» a campos
        // estériles. Dos clasificadores para el mismo trabajo, y el peor corriendo al final.
        $this->proveedores();

        $empleados = $this->expedientesLaborales($unidad);
        $checadas = $this->checadasDeLaSemana($empleados);

        $this->command?->info(sprintf(
            'ClinicaDemoDataSeeder: %d usuarios · %d empleados · %d checadas.',
            User::count(), $empleados->count(), $checadas,
        ));
    }

    /**
     * Un usuario por cada puesto sembrado.
     *
     * El perfil se asigna DIRECTO, no por el rol antiguo: el rol legado se conserva sólo como
     * camino de compatibilidad para lo que todavía lo consulta (el tablero, hasta que se migre).
     */
    private function usuariosPorPerfil(Branch $unidad): void
    {
        foreach (self::USUARIOS as [$slug, $nombre, $correo, $rol]) {
            $perfil = AccessProfile::where('slug', $slug)->first();

            $usuario = User::firstOrCreate(
                ['email' => $correo],
                [
                    'name' => $nombre,
                    // Contraseña de demostración, igual que el resto de los accesos de prueba.
                    'password' => Hash::make('password'),
                    'role' => $rol,
                    'active' => true,
                    // LA UNIDAD NO ES OPCIONAL. `User::scopedBranch()` devuelve -1 para quien
                    // no tiene unidad y no ve todas: ninguna fila tiene `branch_id = -1`, así
                    // que la cuenta entra y no ve NADA — ni su bandeja, ni la lista del día,
                    // ni sus pacientes. Los usuarios de demostración nacían así, y por eso el
                    // médico no encontraba ni sus propias cirugías aunque ya tuviera el
                    // procedimiento a su nombre.
                    'branch_id' => $unidad->id,
                    // Marca que permite cerrarlas de golpe al pasar a uso real.
                    'is_demo' => true,
                ],
            );

            // Se asigna el perfil aunque el usuario ya existiera: es el arreglo de H-022.
            if ($perfil && $usuario->access_profile_id !== $perfil->id) {
                $usuario->forceFill(['access_profile_id' => $perfil->id])->save();
            }

            // Y la unidad, también a los que ya existían: la cuenta creada antes de esta
            // corrección sigue ciega hasta que alguien se la ponga.
            if (! $usuario->branch_id) {
                $usuario->forceFill(['branch_id' => $unidad->id])->save();
            }
        }
    }

    /** Consultorio, recuperación y CEYE en la unidad de la clínica. */
    private function espacios(Branch $unidad): void
    {
        // `equipment.modality_id` es NOT NULL, así que este seeder daba por hecho que alguien
        // había sembrado las modalidades antes que él. En producción es cierto —el seeder base
        // corre primero— pero esa dependencia no estaba escrita en ninguna parte, y cualquier
        // orden distinto lo reventaba con un error de restricción, no con un mensaje. Se crea si
        // falta: es el mismo `firstOrCreate` que ya hace `SurgicalCatalogSeeder`.
        $modalidad = \App\Models\Modality::where('code', 'QX')->first()
            ?? \App\Models\Modality::first()
            ?? \App\Models\Modality::create(['code' => 'QX', 'name' => 'Cirugía']);

        foreach (self::ESPACIOS as [$nombre, $codigo, $capacidad]) {
            Equipment::firstOrCreate(
                ['branch_id' => $unidad->id, 'name' => $nombre],
                [
                    'code' => $codigo,
                    'modality_id' => $modalidad?->id,
                    'capacity' => $capacidad,
                    'active' => true,
                ],
            );
        }
    }

    /**
     * El equipo quirúrgico, apuntando a su expediente credencializado.
     *
     * En la clínica el cirujano de la agenda y el único médico credencializado eran personas
     * distintas, así que ninguna cirugía podía enseñar la cédula de quien la realizó.
     */
    private function equipoQuirurgicoCredencializado(Branch $unidad): void
    {
        // El último dato es la CUENTA de esta persona, cuando la tiene. No es cosmético: la
        // bandeja de Procedimientos y `StudyPolicy` deciden qué ve un médico comparando su
        // usuario con `studies.radiologist_id`, y ese campo se llena desde `surgeons.user_id`
        // al programar la cirugía. Sin el vínculo, el cirujano entra con su cuenta y no ve
        // NINGUNA de sus cirugías. Se liga por CORREO y no por nombre: el nombre que
        // muestra la cuenta puede diferir del que lleva el catálogo quirúrgico.
        $equipo = self::EQUIPO_QUIRURGICO;

        // SE BUSCA POR CÉDULA, NO POR NOMBRE.
        //
        // Antes este bloque hacía `firstOrCreate(['name' => …])`. En la clínica ya existían las
        // mismas tres personas escritas SIN acentos, con la MISMA cédula; el seeder no las
        // reconoció y creó las suyas. Resultado: «Dr. Emiliano Vargas Sotelo» dos veces, «Dra.
        // Renata Ibarra Quintana» dos veces, «Enf. Marisol Cárdenas Ortiz» dos veces — y sólo
        // una de cada par con cuenta para firmar. Al agendar, el sistema ofrecía dos veces a la
        // misma persona.
        //
        // Y lo peor no era el duplicado sino que **se repetía**: esto corre en cada arranque, así
        // que mientras la búsqueda fuera por nombre, cualquier corrección ortográfica hecha a mano
        // desde Catálogos volvía a duplicar en el siguiente reinicio.
        //
        // La cédula profesional es el identificador real de una persona en este catálogo: no
        // cambia con la ortografía ni con el título de cortesía.
        foreach ($equipo as [$clase, $nombre, $especialidad, $cedula, $credencializa, $correo]) {
            // El expediente de médico sólo para quien lo debe tener: una instrumentista no
            // lleva expediente de médico credencializado.
            // La clasificación se deduce del papel, no se deja en el valor por defecto.
            // La anestesióloga quedaba como «Médico especialista» —el default de la columna— y el
            // contador de /medicos decía «Anestesiólogo · 0» teniendo una en el catálogo.
            $clasificacion = $clase === Anesthesiologist::class ? 'anestesiologo' : 'especialista';

            $doctor = $credencializa
                ? Doctor::firstOrCreate(['professional_id' => $cedula], [
                    'name' => $nombre,
                    'specialty' => $especialidad,
                    'doctor_type' => $clasificacion,
                    'active' => true,
                ])
                : null;

            // Si el expediente ya existía con la clasificación por defecto, se corrige: es la
            // fila que hoy hace que el contador diga 0.
            if ($doctor && $doctor->doctor_type !== $clasificacion && $clasificacion === 'anestesiologo') {
                $doctor->forceFill(['doctor_type' => $clasificacion])->save();
            }

            $miembro = $clase::firstOrCreate(['professional_id' => $cedula], [
                'name' => $nombre,
                'branch_id' => $unidad->id,
                'specialty' => $especialidad,
                'active' => true,
            ]);

            if ($doctor && $miembro->doctor_id !== $doctor->id) {
                $miembro->forceFill(['doctor_id' => $doctor->id])->save();
            }

            // Vínculo con la cuenta: sólo se pone si falta. Cirujanos y anestesiólogos se ligan
            // POR CÉDULA desde el 1-dic-2026 (`LigaFichaCuenta`): la cuenta demo de esa persona
            // recibe la cédula ficticia de su ficha si no tiene ninguna (o tiene la provisional de
            // `DemoUsersSeeder`), y el modelo hace la liga. Con otra cédula no se liga: sería otra
            // persona. Enfermería sigue por correo.
            if ($correo && ! $miembro->user_id) {
                $cuenta = User::where('email', $correo)->first();
                if ($cuenta && in_array($clase, \App\Support\LigaFichaCuenta::CATALOGOS, true)) {
                    if (blank($cuenta->professional_id) || $cuenta->professional_id === DemoUsersSeeder::CEDULA_MEDICO_DEMO) {
                        $cuenta->forceFill(['professional_id' => $cedula])->save();
                    }
                } elseif ($cuenta) {
                    $miembro->forceFill(['user_id' => $cuenta->id])->save();
                }
            }
        }
    }


    /**
     * Un segundo proveedor, con datos de contacto y bancarios FICTICIOS.
     *
     * La cuenta va marcada con `bank_is_demo`, que la propia tabla ya contempla: es lo que
     * evita que alguien programe un pago contra una CLABE inventada creyéndola buena.
     */
    private function proveedores(): void
    {
        Supplier::firstOrCreate(
            ['name' => self::PROVEEDOR_DEMO],
            [
                'contact_name' => 'Lic. Adriana Sepúlveda',
                'phone' => '6141112233',
                'email' => 'ventas@farmanorte.example',
                'address' => 'Av. Tecnológico 1500, Chihuahua, Chih.',
                'payment_terms_days' => 30,
                'bank_name' => 'Banco de Demostración',
                'bank_account_holder' => 'Proveedor de Demostración S.A. de C.V.',
                'bank_is_demo' => true,
                'notes' => 'Proveedor de DEMOSTRACIÓN. Entrega 72 h.',
                'active' => true,
            ],
        );

        // El proveedor que ya existía tampoco tenía banco: sin él, la pantalla de pagos
        // no puede enseñar el flujo completo.
        $existente = Supplier::where('name', 'like', 'Insumos Medicos%')->first();
        if ($existente && ! $existente->bank_name) {
            $existente->forceFill([
                'bank_name' => 'Banco de Demostración',
                'bank_account_holder' => $existente->name,
                'bank_is_demo' => true,
                'payment_terms_days' => 30,
            ])->save();
        }
    }

    /**
     * Expediente laboral con PIN para todo el equipo (art. 132 LFT).
     *
     * El PIN es lo que hace utilizable el kiosco del checador: sin él, la pantalla existe pero
     * nadie puede marcar. Se toma del catálogo quirúrgico y de los usuarios ya creados, para
     * que las personas del sistema y las del reloj sean las mismas.
     */
    private function expedientesLaborales(Branch $unidad)
    {
        $plantilla = ScheduleTemplate::where('branch_id', $unidad->id)->first()
            ?? ScheduleTemplate::first();

        $personas = collect(self::USUARIOS)
            ->map(fn ($u) => [$u[1], $this->puestoDe($u[0])])
            ->concat(self::PERSONAL_EXTRA);

        $pin = 1000;
        $creados = collect();

        foreach ($personas as [$nombre, $puesto]) {
            $empleado = Employee::firstOrCreate(
                ['nombre' => $nombre],
                [
                    'branch_id' => $unidad->id,
                    'puesto' => $puesto,
                    'pin' => $this->pinLibre($pin),
                    // Determinista: la antigüedad sale del nombre, no del azar, para que dos
                    // corridas produzcan lo mismo y la idempotencia sea comprobable.
                    'fecha_ingreso' => now()->subMonths(6 + (strlen($nombre) % 30))->startOfMonth()->toDateString(),
                    'activo' => true,
                ],
            );

            if ($plantilla) {
                EmployeeSchedule::firstOrCreate(
                    ['employee_id' => $empleado->id, 'template_id' => $plantilla->id],
                    ['vigente_desde' => $empleado->fecha_ingreso?->toDateString() ?? now()->toDateString()],
                );
            }

            $creados->push($empleado);
            $pin++;
        }

        return $creados;
    }

    /** El turno del empleado para ese día de la semana, si le toca trabajar. */
    private function turnoDe(Employee $empleado, int $diaIso): ?ScheduleTemplateDay
    {
        $asignacion = EmployeeSchedule::where('employee_id', $empleado->id)
            ->orderByDesc('vigente_desde')
            ->first();

        if (! $asignacion) {
            return null;
        }

        return ScheduleTemplateDay::where('template_id', $asignacion->template_id)
            ->where('weekday', $diaIso)
            ->first();
    }

    /** Primer PIN de 4 dígitos libre a partir del propuesto. */
    private function pinLibre(int $desde): string
    {
        $pin = $desde;
        while (Employee::where('pin', str_pad((string) $pin, 4, '0', STR_PAD_LEFT))->exists()) {
            $pin++;
        }

        return str_pad((string) $pin, 4, '0', STR_PAD_LEFT);
    }

    private function puestoDe(string $slug): string
    {
        return match ($slug) {
            'admision' => 'Recepción / Admisión',
            'almacen' => 'Almacén',
            'enfermeria' => 'Enfermería de recuperación',
            'enfermera-quirurgica' => 'Enfermera quirúrgica',
            'jefa-enfermeria' => 'Jefa de enfermería',
            'medico' => 'Médico especialista',
            default => 'Administración',
        };
    }

    /**
     * Checadas de los días hábiles ya transcurridos de esta semana.
     *
     * Pasan por `AttendanceIngestService`, el MISMO camino que usa el kiosco: un seeder que
     * escribiera los eventos a mano se saltaría la deduplicación y el recálculo del día, y las
     * pantallas de asistencia enseñarían números que el sistema no sabe reproducir.
     *
     * Determinista: la hora sale de la posición del empleado, no del azar. Correrlo dos veces
     * produce las mismas marcas y la deduplicación las descarta — así la idempotencia se puede
     * comprobar en una prueba en vez de confiar en ella.
     */
    private function checadasDeLaSemana($empleados): int
    {
        $ingest = app(AttendanceIngestService::class);
        $lunes = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $ahora = Carbon::now();
        $n = 0;

        // ── LIMPIEZA DE LO QUE SEMBRÓ ESTE MISMO SEEDER ────────────────────────────────
        // La ingesta deduplica por evento, no corrige: cuando se arregló la hora de las
        // marcas —salían todas con una hora de retardo contra un turno que empieza a las
        // 08:00—, las viejas siguieron en la base junto a las nuevas y la jornada salía de
        // diez horas con cuatro de tiempo extra.
        //
        // Se borran SOLO: eventos de kiosco, de esta semana, de los empleados que este
        // seeder crea. Es dato de DEMOSTRACIÓN detrás de `SEED_CLINICA_DEMO`, cuyo sentido
        // es justamente «esta base no tiene datos reales»; el día que se apague la bandera
        // esto no vuelve a correr. Una marca de asistencia real NO se borra nunca: es
        // prueba de jornada (art. 132 LFT), y por eso el borrado va acotado a los tres
        // filtros y no a la tabla.
        $ids = $empleados->pluck('id');
        \App\Models\AttendanceEvent::whereIn('employee_id', $ids)
            ->where('source', 'kiosk')
            ->where('occurred_at', '>=', $lunes)
            ->delete();
        \DB::table('attendance_days')
            ->whereIn('employee_id', $ids)
            ->where('fecha', '>=', $lunes->toDateString())
            ->delete();

        foreach ($empleados as $i => $empleado) {
            $kiosco = AttendanceDevice::firstOrCreate(
                ['branch_id' => $empleado->branch_id, 'tipo' => 'kiosk'],
                ['nombre' => 'Kiosco web', 'activo' => true],
            );

            for ($d = 0; $d < 5; $d++) {
                $dia = $lunes->copy()->addDays($d);
                if ($dia->gt($ahora)) {
                    break; // no se inventan checadas del futuro
                }

                // Las horas salen del HORARIO ASIGNADO, no de un 9-a-6 inventado. La primera
                // versión marcaba a las 09:00 contra una plantilla que empieza a las 08:00, y
                // la pantalla de asistencia salía con «9 retardos de 9»: unos datos de
                // demostración que hacen ver el módulo roto enseñan lo contrario de lo que
                // deben.
                $turno = $this->turnoDe($empleado, (int) $dia->dayOfWeekIso);
                if (! $turno) {
                    continue; // ese día no le toca trabajar
                }

                // Uno de cada cinco llega con retardo, y sólo en días alternos: sin variación
                // el semáforo de la pantalla no tendría nada que enseñar; con retardo siempre,
                // tampoco.
                $tarde = ($i % 5 === 0 && $d % 2 === 0);
                $entrada = $dia->copy()->setTimeFromTimeString($turno->entrada)
                    ->addMinutes($tarde ? 22 : ($i % 3));
                $salida = $dia->copy()->setTimeFromTimeString($turno->salida)
                    ->addMinutes($i % 4);
                if ($salida->lte($entrada)) {
                    $salida->addDay(); // turno que cruza medianoche
                }

                foreach ([[$entrada, 'in'], [$salida, 'out']] as [$momento, $direccion]) {
                    if ($momento->gt($ahora)) {
                        continue; // hoy puede tener entrada y todavía no salida
                    }
                    if ($ingest->ingest(new RawPunch(
                        occurredAt: $momento,
                        branchId: (int) $empleado->branch_id,
                        source: 'kiosk',
                        employeeId: $empleado->id,
                        deviceId: $kiosco->id,
                        direction: $direccion,
                    ))) {
                        $n++;
                    }
                }
            }
        }

        return $n;
    }
}
