<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Simulacro 2 (18-nov-2026), Recepción: «se registraba más de una vez en base a cuántas veces se
 * le daba a guardar». La pantalla ya bloquea el botón mientras guarda; el servidor no crea un
 * segundo expediente para la MISMA alta dentro de dos minutos. Datos ficticios.
 */
class AltaPacienteDobleEnvioTest extends TestCase
{
    use RefreshDatabase;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();
        $branch = Branch::factory()->create(['name' => 'Sucursal de prueba']);
        $this->recepcion = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $branch->id]);
    }

    private function alta(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Prueba', 'paternal_last_name' => 'Doble', 'maternal_last_name' => 'Envio',
            'gender' => 'F', 'birth_date' => '1991-03-04',
            'state' => 'Chihuahua', 'municipality' => 'Chihuahua',
        ], $extra);
    }

    public function test_el_segundo_envio_identico_no_duplica_el_expediente(): void
    {
        $this->actingAs($this->recepcion)->from('/patients')
            ->post('/patients', $this->alta())
            ->assertRedirect('/patients')
            ->assertSessionHas('success', 'Se guardó a Prueba Doble Envio.');

        $this->actingAs($this->recepcion)->from('/patients')
            ->post('/patients', $this->alta())
            ->assertRedirect('/patients')
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'no se duplicó'));

        $this->assertSame(1, Patient::count());
    }

    public function test_con_solo_la_edad_tambien_se_detecta_el_doble_envio(): void
    {
        $datos = $this->alta(['birth_date' => null, 'edad' => 40]);
        $this->actingAs($this->recepcion)->post('/patients', $datos)->assertRedirect();
        $this->actingAs($this->recepcion)->post('/patients', $datos)->assertRedirect();

        $this->assertSame(1, Patient::count());
    }

    public function test_otra_persona_o_pasado_el_plazo_si_se_guarda(): void
    {
        $this->actingAs($this->recepcion)->post('/patients', $this->alta())->assertRedirect();
        // Mismo nombre, otra fecha de nacimiento: es otra persona.
        $this->actingAs($this->recepcion)->post('/patients', $this->alta(['birth_date' => '1985-01-01']))->assertRedirect();
        $this->assertSame(2, Patient::count());

        // Pasados los dos minutos ya no es un doble clic: el candado no decide por recepción.
        $this->travel(3)->minutes();
        $this->actingAs($this->recepcion)->post('/patients', $this->alta())->assertRedirect();
        $this->assertSame(3, Patient::count());
    }

    public function test_editar_sigue_actualizando_el_mismo_expediente(): void
    {
        $this->actingAs($this->recepcion)->post('/patients', $this->alta())->assertRedirect();
        $p = Patient::firstOrFail();

        $this->actingAs($this->recepcion)
            ->post('/patients', $this->alta(['id' => $p->id, 'occupation' => 'Docente']))
            ->assertRedirect()
            ->assertSessionHas('success', 'Se guardó a Prueba Doble Envio.');

        $this->assertSame(1, Patient::count());
        $this->assertSame('Docente', $p->fresh()->occupation);
    }

    public function test_un_dato_rechazado_regresa_el_error_como_texto(): void
    {
        // Lo que la pantalla ahora muestra en el aviso rojo (antes se perdía y la ventana se
        // quedaba abierta): sin fecha ni edad el servidor lo rechaza con un mensaje legible.
        $this->actingAs($this->recepcion)->from('/patients')
            ->post('/patients', $this->alta(['birth_date' => null]))
            ->assertRedirect('/patients')
            ->assertSessionHasErrors('birth_date');

        $this->assertIsString(session('errors')->first('birth_date'));
        $this->assertSame(0, Patient::count());
    }
}
