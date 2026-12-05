<?php

namespace Tests\Feature;

use App\Models\FormDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * H-050 (auditor, ciclo 123, 13-nov-2026): el autoguardado pintaba «Autoguardado HH:MM» aunque el
 * servidor hubiera rechazado el borrador. `fetch` no falla con 401 ni 419, y `useAutosave.js` ponía la
 * hora sin mirar la respuesta. En el simulacro de quirófano del 13-nov hubo dos `session.lost` en
 * `drafts/interpretacion` y `drafts/procedimiento.notaqx`: quien capturaba creía que la nota estaba a
 * salvo en el servidor.
 *
 * Lo que encontró esta prueba (15-nov): sin sesión, el PUT no responde 401 sino 302 al login, aunque
 * pida JSON, porque `bootstrap/app.php` solo responde JSON en `api/*`. `fetch` sigue la redirección y
 * recibe el 200 de /login: `res.ok` llega en true. Mirar solo `res.ok` no habría arreglado nada; hay
 * que preguntar antes por la sesión perdida (`isSessionLostResponse`: redirected, 401 o 419).
 *
 * Aquí se fija el contrato del servidor (sin sesión: redirección al login y nada guardado; con sesión:
 * 2xx) y que el código del navegador revise la sesión perdida antes que `res.ok`. El proyecto no tiene
 * pruebas de JS; por eso la segunda mitad lee el código, como `HoraEnRegistroEnfermeriaTest`.
 */
class AutoguardadoSesionPerdidaTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

    public function test_sin_sesion_el_borrador_redirige_al_login_y_no_se_guarda(): void
    {
        // 302 y no 401: por eso el navegador ve `redirected` y un 200, nunca un error.
        $this->putJson('/drafts/procedimiento.notaqx', ['payload' => ['hallazgos' => 'texto de prueba']], self::JSON)
            ->assertRedirect(route('login'));

        $this->assertSame(0, FormDraft::count());
    }

    public function test_con_sesion_el_borrador_se_guarda_con_respuesta_2xx(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson('/drafts/procedimiento.notaqx', ['payload' => ['hallazgos' => 'texto de prueba']], self::JSON)
            ->assertOk()
            ->assertJson(['saved' => true]);

        $this->assertSame(
            ['hallazgos' => 'texto de prueba'],
            FormDraft::where('user_id', $user->id)->where('form_key', 'procedimiento.notaqx')->value('payload'),
        );
    }

    public function test_el_autoguardado_solo_marca_la_hora_con_respuesta_2xx_y_avisa_la_sesion_perdida(): void
    {
        $js = file_get_contents(resource_path('js/composables/useAutosave.js'));

        // Primero la sesión perdida (la redirección al login llega con `res.ok` en true), después
        // `res.ok`; la hora solo se pone en esa segunda rama.
        $this->assertMatchesRegularExpression(
            '~\.then\(\(res\) => \{\s*if \(isSessionLostResponse\(res\)\) \{\s*sessionLost\.value = true;\s*notifySessionLost\(\);\s*\}'
            .'\s*else if \(res\.ok\) \{\s*sessionLost\.value = false;\s*lastSavedAt\.value = new Date\(\);\s*\}~',
            $js,
        );
        $this->assertSame(1, substr_count($js, 'lastSavedAt.value = new Date()'), 'la hora se pone en un solo lugar');
        // Lo que había antes (13-nov): la hora sin mirar la respuesta.
        $this->assertStringNotContainsString('.then(() => { lastSavedAt.value = new Date(); })', $js);
        $this->assertStringContainsString('lastSavedAt, sessionLost }', $js);
    }

    public function test_la_regla_de_sesion_perdida_es_una_sola_y_el_layout_escucha_el_aviso(): void
    {
        $regla = file_get_contents(resource_path('js/composables/useSessionLost.js'));
        $this->assertStringContainsString('res.redirected || res.status === 401 || res.status === 419', $regla);

        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
        $this->assertStringContainsString('window.addEventListener(SESSION_LOST_EVENT, onSessionLost)', $layout);
        $this->assertStringContainsString('window.removeEventListener(SESSION_LOST_EVENT, onSessionLost)', $layout);
        // Ya no hay una copia local de la regla.
        $this->assertStringNotContainsString('const isSessionLost =', $layout);
    }

    public function test_los_tres_indicadores_dicen_sin_guardar_cuando_la_sesion_se_cerro(): void
    {
        $pantallas = [
            'js/Pages/Expediente.vue' => ['noteDraft'],
            'js/Pages/Interpretations.vue' => ['editorDraft', 'qxDraft'],
        ];

        foreach ($pantallas as $archivo => $borradores) {
            $vue = file_get_contents(resource_path($archivo));
            foreach ($borradores as $draft) {
                $this->assertMatchesRegularExpression(
                    '~<span v-if="'.$draft.'\.sessionLost\.value"[^>]*>\s*Sin guardar: tu sesión se cerró\s*</span>\s*'
                    .'<span v-else-if="'.$draft.'\.lastSavedAt\.value"~u',
                    $vue,
                    "{$archivo}: {$draft}",
                );
            }
        }
    }
}
