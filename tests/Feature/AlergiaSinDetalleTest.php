<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «ALÉRGICA» EN EL ALTA = ALERTA EN EL EXPEDIENTE Y EN QUIRÓFANO (27-oct-2026).
 *
 * La casilla «¿Es alérgico a algún medicamento, al látex o a la anestesia?» del alta de paciente
 * guarda sólo un sí/no en `medical_history.allergies`. La alerta roja del procedimiento y del
 * expediente salía únicamente de las alergias registradas con su sustancia, así que una paciente
 * marcada alérgica en recepción llegaba a quirófano SIN alerta. Ahora ambas pantallas avisan
 * «Alérgica (sin detalle)» y dicen dónde completarlo; para eso el dato tiene que llegarles.
 */
class AlergiaSinDetalleTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_expediente_recibe_la_marca_de_alergia_del_alta(): void
    {
        $branch = Branch::create(['name' => 'Unidad Principal']);
        $admin = User::forceCreate([
            'name' => 'Recepción', 'email' => 'recepcion.alergia@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'branch_id' => $branch->id, 'active' => true,
        ]);
        $paciente = Patient::factory()->create([
            'medical_history' => ['allergies' => true, 'notes' => 'Alergia a penicilina.'],
        ]);

        $props = $this->actingAs($admin)->get("/patients/{$paciente->id}/expediente")->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['patient']['allergies']);
        $this->assertTrue($props['patient']['medical_history']['allergies']);
        $this->assertSame('Alergia a penicilina.', $props['patient']['medical_history']['notes']);
    }

    public function test_ambas_pantallas_avisan_la_alergia_sin_detalle(): void
    {
        $proc = file_get_contents(resource_path('js/Pages/Interpretations.vue'));
        $exp = file_get_contents(resource_path('js/Pages/Expediente.vue'));

        $this->assertStringContainsString("medical_history?.allergies === true", $proc);
        $this->assertStringContainsString('Alérgica (sin detalle)', $proc);
        $this->assertStringContainsString("medical_history?.allergies === true", $exp);
        $this->assertStringContainsString('Alérgica (sin detalle)', $exp);
    }
}
