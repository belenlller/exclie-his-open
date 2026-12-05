<?php

namespace Tests\Feature;

use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 10-nov-2026: en una prueba de uso se llenó /registro/medico en Firefox con una CURP corta. Fallaron las dos
 * reglas de la CURP y el servidor mandó los errores como LISTA por campo (lo heredado del RIS de origen
 * en HandleInertiaRequests). El formulario pintó el resumen como JSON de nodos de Vue y la página
 * se congeló («This page is slowing down Firefox»). En el resto del sistema, cada aviso salía
 * como `[ "mensaje" ]`. Desde ahora cada campo trae UN mensaje, como texto.
 */
class ErroresComoTextoTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_registro_recibe_el_error_de_la_curp_como_texto(): void
    {
        Branch::factory()->create(['name' => 'Unidad Principal']);

        $datos = [
            'name' => 'Beta Prueba Registro',
            'email' => 'beta.registro@ejemplo.test',
            'specialty' => 'Cirugía plástica',
            'cedula_federal' => '544445',
            'curp' => 'ABC123',
            'acepta_aviso' => '1',
        ];
        $this->from('/registro/medico')->post('/registro/medico', $datos)
            ->assertRedirect('/registro/medico')->assertSessionHasErrors('curp');

        // Como el navegador: el envío rechazado regresa al formulario y ahí se pintan los errores.
        $this->followingRedirects()->from('/registro/medico')->post('/registro/medico', $datos)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Registro/Formulario')
                // Sin depender del idioma: el build del servidor corre la suite con APP_LOCALE=en.
                ->where('errors.curp', fn ($v) => is_string($v) && str_contains($v, '18')));
    }

    public function test_el_login_recibe_su_error_como_texto(): void
    {
        $this->from('/login')->post('/login', [
            'email' => 'nadie@ejemplo.test',
            'password' => 'incorrecta-123',
        ])->assertRedirect('/login');

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('errors.email', fn ($v) => is_string($v) && $v !== ''));
    }

    public function test_el_formulario_pinta_los_errores_sin_tocar_el_original(): void
    {
        // Defensa en el propio formulario: si alguna vez vuelve a llegar una lista, se pinta como
        // texto y no se convierte en nodos dentro del objeto reactivo de errores.
        $vista = file_get_contents(resource_path('js/Pages/Registro/Formulario.vue'));

        $this->assertStringContainsString('const texto = ', $vista);
        $this->assertStringContainsString('texto(p.error)', $vista);
        $this->assertStringContainsString('return texto(msg);', $vista);
    }
}
