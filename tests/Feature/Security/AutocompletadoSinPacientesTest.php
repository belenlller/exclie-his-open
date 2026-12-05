<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Patient;
use App\Models\User;
use App\Models\UserViewOverride;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `GET /patients/autocomplete` responde a cualquier sesión: lo usan AgendaQX, la Lista de
 * Trabajo y Cotizaciones (PatientPicker), y la bandeja de Procedimientos por su propia ruta.
 * Revisión 28-nov-2026: quien NO tiene la pantalla Pacientes sigue buscando para agendar, pero
 * sin teléfono ni domicilio.
 *
 * Los siete perfiles sembrados traen Pacientes; el caso real sin ella es un perfil al que la
 * clínica se la quita (aquí, «Médico especialista» con el ajuste por usuario), que es además la
 * otra salida posible para el médico. Datos ficticios.
 */
class AutocompletadoSinPacientesTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $this->seed(AccessProfileSeeder::class);
        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad AC '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);

        Patient::forceCreate([
            'first_name' => 'Clementina', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => 'Buscador',
            'gender' => 'F', 'birth_date' => '1984-04-04', 'municipality' => 'Chihuahua',
            'phone_primary' => '6140000044', 'address' => 'Calle Ficticia 44',
        ]);
    }

    private function user(string $perfil, UserRole $rol, bool $sinPacientes = false): User
    {
        $user = User::forceCreate([
            'name' => 'Usuario AC '.(++self::$seq), 'email' => 'ac-'.self::$seq.'@test.local',
            'password' => bcrypt('x'), 'role' => $rol, 'branch_id' => $this->branchId, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', $perfil)->value('id'),
        ]);
        if ($sinPacientes) {
            UserViewOverride::create(['user_id' => $user->id, 'view_key' => 'menu.pacientes', 'capability' => 'ver', 'enabled' => false]);
        }

        return $user->fresh();
    }

    public function test_sin_pantalla_pacientes_busca_para_agendar_sin_telefono_ni_domicilio(): void
    {
        $medico = $this->user('medico', UserRole::MEDICO, sinPacientes: true);
        $this->assertFalse($medico->can('ver-pacientes'));
        $this->assertTrue($medico->can('ver-agenda-qx'), 'Sigue abriendo AgendaQX, que usa este buscador.');

        $respuesta = $this->actingAs($medico)->getJson('/patients/autocomplete?q=Clementina')->assertOk();
        $fila = $respuesta->json(0);

        $this->assertSame([
            'id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'full_name', 'gender', 'birth_date', 'age',
            'studies_count', 'label',
        ], array_keys($fila), 'Lo que PatientPicker pinta en la lista y en la ficha elegida, sin contacto.');
        $this->assertSame('1984-04-04', $fila['birth_date'], 'La fecha de nacimiento distingue homónimos.');
        $this->assertStringNotContainsString('6140000044', $respuesta->getContent());
        $this->assertStringNotContainsString('Calle Ficticia 44', $respuesta->getContent());
    }

    public function test_con_pantalla_pacientes_sigue_recibiendo_telefono_y_domicilio(): void
    {
        foreach ([['admision', UserRole::RECEPCION], ['medico', UserRole::MEDICO]] as [$perfil, $rol]) {
            $fila = $this->actingAs($this->user($perfil, $rol))->getJson('/patients/autocomplete?q=Clementina')->assertOk()->json(0);

            $this->assertSame('6140000044', $fila['phone_primary'], "Perfil {$perfil}: la Lista de Trabajo pinta el teléfono.");
            $this->assertSame('Calle Ficticia 44', $fila['address'], "Perfil {$perfil}: y el domicilio.");
        }
    }

    public function test_la_bandeja_de_procedimientos_sigue_buscando_sin_pacientes(): void
    {
        $fila = $this->actingAs($this->user('medico', UserRole::MEDICO, sinPacientes: true))
            ->getJson('/interpretations/patients/search?q=Clementina')->assertOk()->json(0);

        foreach (['id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'full_name', 'age', 'gender', 'studies_count'] as $campo) {
            $this->assertArrayHasKey($campo, $fila, "La bandeja pinta {$campo}.");
        }
        $this->assertArrayNotHasKey('phone_primary', $fila);
    }
}
