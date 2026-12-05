<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Autocompletado de pacientes (revisión 2026-11-25; parte de minimización de M2 de Ángeles,
 * comprobada aquí).
 *
 * `/patients/autocomplete` (y la bandeja de Procedimientos, que usa el mismo método) devolvía
 * por cada uno de hasta diez pacientes correo, segundo teléfono, estado, municipio, estado
 * civil y ocupación, que ninguna pantalla pinta: `PatientPicker` muestra nombre, edad, teléfono
 * y procedimientos; la Lista de Trabajo, al elegir, nombre, teléfono y domicilio; la bandeja, el
 * nombre. Ahora salen solo esos.
 *
 * Quién puede llamar a la ruta NO cambia aquí (hoy basta la sesión): eso queda para el responsable del producto.
 */
class PatientAutocompleteMinimizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function usuario(UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => Branch::firstOrCreate(['name' => 'Unidad ficticia'])->id,
        ]);
    }

    private function paciente(): Patient
    {
        return Patient::create([
            'first_name' => 'Zoraida', 'paternal_last_name' => 'Ficticia', 'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'MUNICIPIO-FICTICIO', 'state' => 'ESTADO-FICTICIO', 'phone_primary' => '6140000001',
            'phone_secondary' => '6140000002', 'email' => 'paciente@ejemplo.test', 'address' => 'Calle ficticia 1',
            'civil_status' => 'Soltera', 'occupation' => 'OCUPACION-FICTICIA',
        ]);
    }

    public function test_el_autocompletado_entrega_solo_lo_que_las_pantallas_pintan(): void
    {
        $this->paciente();

        $fila = $this->actingAs($this->usuario(UserRole::RECEPCION))->getJson('/patients/autocomplete?q=Zoraida')
            ->assertOk()->json(0);

        $this->assertSame([
            'id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'full_name', 'gender', 'birth_date', 'age',
            'studies_count', 'phone_primary', 'address', 'label',
        ], array_keys($fila));
        $this->assertSame('6140000001', $fila['phone_primary']);
        $this->assertSame('Calle ficticia 1', $fila['address']);
    }

    public function test_la_bandeja_de_procedimientos_tampoco_recibe_correo_ni_datos_sociales(): void
    {
        $this->paciente();

        $json = $this->actingAs($this->usuario(UserRole::ADMIN))->getJson('/interpretations/patients/search?q=Zoraida')
            ->assertOk()->getContent();

        $this->assertStringContainsString('Zoraida', $json);
        foreach (['paciente@ejemplo.test', '6140000002', 'MUNICIPIO-FICTICIO', 'ESTADO-FICTICIO', 'Soltera', 'OCUPACION-FICTICIA'] as $dato) {
            $this->assertStringNotContainsString($dato, $json);
        }
    }
}
