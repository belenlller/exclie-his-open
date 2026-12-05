<?php

namespace Tests\Feature;

use App\Models\AccessProfile;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\Setting;
use App\Models\Surgeon;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\ProductionBaseSeeder;
use Database\Seeders\ClinicaDemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LOS DATOS DE DEMOSTRACIÓN DE LA CLÍNICA.
 *
 * Origen (02-sep-2026): media clínica estaba inerte. Cero empleados, así que nadie
 * tenía PIN y **el checador no se podía probar**; cuatro de los siete perfiles sin un solo
 * usuario, así que cuatro cuadernillos del manual no los podía abrir nadie y cuatro matrices
 * de permisos nunca se habían visto funcionar; la única sala vivía en una unidad ajena; y los
 * seis materiales seguían «Sin clasificar» con el catálogo COFEPRIS ya sembrado al lado.
 */
class ClinicaDemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        // Las checadas sólo se siembran en días hábiles YA transcurridos de la semana: un
        // lunes antes de las 08:00 (o un fin de semana temprano) la semana real no tiene
        // ninguna y tres pruebas fallaban según la hora del reloj. Se fija un miércoles por
        // la tarde para que la prueba mida el seeder y no el calendario.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-30 15:00:00'));
    }

    private function sembrar(): void
    {
        $this->seed(ProductionBaseSeeder::class);
        $this->seed(ClinicaDemoDataSeeder::class);
    }

    public function test_los_siete_puestos_tienen_a_alguien_que_los_estrene(): void
    {
        $this->sembrar();

        foreach (array_keys(AccessProfileSeeder::MATRIX) as $slug) {
            $perfil = AccessProfile::where('slug', $slug)->firstOrFail();

            $this->assertTrue(
                User::where('access_profile_id', $perfil->id)->exists(),
                "El puesto «{$slug}» no tiene ni un usuario: su cuadernillo del manual no lo puede "
                .'abrir nadie y su matriz de permisos nunca se ha visto funcionar.'
            );
        }
    }

    public function test_hay_empleados_con_pin_y_el_pin_es_unico(): void
    {
        $this->sembrar();

        $empleados = Employee::where('activo', true)->get();
        $this->assertGreaterThanOrEqual(7, $empleados->count());

        foreach ($empleados as $e) {
            $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $e->pin, "PIN inválido de {$e->nombre}");
        }

        // Dos personas con el mismo PIN es una marca atribuida a quien no fue.
        $pines = $empleados->pluck('pin');
        $this->assertSame($pines->count(), $pines->unique()->count(), 'Hay PINes repetidos');
    }

    public function test_la_semana_queda_con_checadas_y_ninguna_del_futuro(): void
    {
        $this->sembrar();

        $dias = \DB::table('attendance_days')->get();
        $this->assertGreaterThan(0, $dias->count(), 'Sin checadas, la pantalla de asistencia no enseña nada');

        foreach ($dias as $d) {
            $this->assertTrue(
                \Illuminate\Support\Carbon::parse($d->fecha)->lte(now()->endOfDay()),
                "Se inventó una checada del futuro: {$d->fecha}"
            );
        }
    }

    public function test_las_checadas_respetan_el_horario_asignado_y_no_todos_llegan_tarde(): void
    {
        // Encontrado al mirar la clínica ya desplegada: la pantalla de asistencia mostraba
        // «9 retardos de 9». Las marcas eran a las 09:00 contra una plantilla que empieza a
        // las 08:00. Unos datos de demostración que hacen ver el módulo roto enseñan lo
        // contrario de lo que deben, y quien los ve por primera vez no sabe si es el dato o
        // el sistema.
        $this->sembrar();

        $dias = \DB::table('attendance_days')->whereNotNull('entrada')->get();
        $this->assertGreaterThan(0, $dias->count());

        $conRetardo = $dias->where('status', 'retardo')->count();

        $this->assertGreaterThan(0, $dias->count() - $conRetardo, 'TODOS llegan tarde: el horario no cuadra con las marcas');
        $this->assertLessThan(
            $dias->count() / 2,
            $conRetardo,
            'Más de la mitad con retardo: la demostración enseña un sistema que parece roto'
        );
    }

    public function test_la_jornada_sembrada_es_de_ocho_horas_no_de_diez(): void
    {
        // Encontrado en producción: la vista semanal daba ~4 h de tiempo extra por persona.
        // La causa no era la hora nueva sino la VIEJA: la ingesta deduplica eventos, no los
        // corrige, así que al arreglar las marcas las anteriores se quedaron y cada día tenía
        // entrada de las 08:00 y salida de las 18:10.
        $this->sembrar();

        $dias = \DB::table('attendance_days')->whereNotNull('salida')->get();
        $this->assertGreaterThan(0, $dias->count());

        foreach ($dias as $d) {
            $this->assertLessThanOrEqual(
                9 * 60,
                (int) $d->minutos_trabajados,
                "Jornada de {$d->minutos_trabajados} min el {$d->fecha}: hay marcas encimadas"
            );
        }
    }

    public function test_re_sembrar_con_otra_hora_no_encima_las_marcas_anteriores(): void
    {
        $this->sembrar();
        $primera = \DB::table('attendance_events')->count();

        // Segunda corrida: no debe acumular eventos ni alargar las jornadas.
        $this->seed(ClinicaDemoDataSeeder::class);

        $this->assertSame($primera, \DB::table('attendance_events')->count());
    }

    public function test_el_equipo_quirurgico_queda_ligado_a_su_expediente_credencializado(): void
    {
        $this->sembrar();

        $cirujano = Surgeon::where('name', 'Dr. Emiliano Vargas Sotelo')->firstOrFail();

        $this->assertNotNull($cirujano->doctor_id, 'El cirujano no apunta a su expediente credencializado');
        $this->assertSame($cirujano->name, Doctor::find($cirujano->doctor_id)?->name);

        // Y su cuenta demo: desde el 1-dic-2026 la liga sale de la cédula, que la cuenta recibe aquí.
        $cuenta = User::where('email', 'medico@his.test')->firstOrFail();
        $this->assertSame($cirujano->professional_id, $cuenta->professional_id);
        $this->assertSame($cuenta->id, $cirujano->user_id, 'El médico demo quedó sin su ficha de cirujano: su bandeja sale vacía.');
        $this->assertSame(1, Surgeon::where('user_id', $cuenta->id)->count(), 'La misma persona quedó en dos fichas.');
    }

    public function test_los_espacios_de_la_clinica_existen_en_su_propia_unidad(): void
    {
        $this->sembrar();

        $unidad = \App\Models\Branch::where('name', 'Unidad Principal')->firstOrFail();

        $this->assertGreaterThanOrEqual(
            4,
            Equipment::where('branch_id', $unidad->id)->count(),
            'La agenda no puede ofrecer salas que no existen en la unidad de la clínica'
        );
    }


    public function test_no_enciende_la_bandera_de_personal(): void
    {
        // Un clon hermano la encendió desde su seeder y el auditor midió `/checador`
        // respondiendo 200 PÚBLICO en producción. Aquí la prende una migración, una sola vez.
        Setting::set('personal_enabled', false);

        $this->sembrar();

        $this->assertFalse(
            (bool) Setting::get('personal_enabled', false),
            'El seeder encendió el kiosco público: eso lo decide una migración, no los datos demo'
        );
    }

    public function test_es_idempotente(): void
    {
        $this->sembrar();

        $usuarios = User::count();
        $empleados = Employee::count();
        $espacios = Equipment::count();
        $checadas = \DB::table('attendance_days')->count();

        // El entrypoint lo re-ejecuta en cada arranque del contenedor mientras la bandera esté.
        $this->seed(ClinicaDemoDataSeeder::class);

        $this->assertSame($usuarios, User::count());
        $this->assertSame($empleados, Employee::count());
        $this->assertSame($espacios, Equipment::count());
        $this->assertSame($checadas, \DB::table('attendance_days')->count(), 'Las checadas se duplicaron');
    }
}
