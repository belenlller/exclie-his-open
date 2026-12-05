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
 * `GET /patients/history?id=` (JSON del historial de UNA paciente, modal de la tabla de
 * Pacientes) pasa por `PatientPolicy::view` desde la revisión del 28-nov-2026.
 *
 * Ojo, a propósito: hoy ese candado no cambia ninguna respuesta. La ruta vive en el grupo
 * `can:ver-pacientes` y `view` dice que sí a todo el que tiene esa pantalla, así que quitar el
 * candado no pone esta prueba en rojo. Aquí se fija lo que sí importa hoy: quién entra y quién no.
 * Perfiles reales sembrados. Datos ficticios.
 */
class HistorialPorIdTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessProfileSeeder::class);
        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad H '.(++self::$seq), 'created_at' => now(), 'updated_at' => now()]);
        $this->patient = Patient::forceCreate([
            'first_name' => 'Aurora', 'paternal_last_name' => 'Ficticia', 'gender' => 'F', 'birth_date' => '1975-02-02',
            'municipality' => 'Chihuahua', 'phone_primary' => '6140000066',
        ]);
    }

    private function user(string $perfil, UserRole $rol, bool $sinPacientes = false): User
    {
        $user = User::forceCreate([
            'name' => 'Usuario H '.(++self::$seq), 'email' => 'h-'.self::$seq.'@test.local',
            'password' => bcrypt('x'), 'role' => $rol, 'branch_id' => $this->branchId, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', $perfil)->value('id'),
        ]);
        if ($sinPacientes) {
            UserViewOverride::create(['user_id' => $user->id, 'view_key' => 'menu.pacientes', 'capability' => 'ver', 'enabled' => false]);
        }

        return $user->fresh();
    }

    public function test_quien_ve_pacientes_abre_el_historial_y_quien_no_queda_fuera(): void
    {
        foreach ([['admision', UserRole::RECEPCION], ['medico', UserRole::MEDICO], ['admin', UserRole::ADMIN]] as [$perfil, $rol]) {
            $this->actingAs($this->user($perfil, $rol))->getJson("/patients/history?id={$this->patient->id}")
                ->assertOk()->assertJsonPath('patient.id', $this->patient->id);
        }

        $this->actingAs($this->user('medico', UserRole::MEDICO, sinPacientes: true))
            ->getJson("/patients/history?id={$this->patient->id}")->assertForbidden();
        $this->actingAs($this->user('admin', UserRole::ADMIN))->getJson('/patients/history?id=999999')->assertNotFound();
    }
}
