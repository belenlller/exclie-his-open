<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Todo `throttle:N,M` lleva nombre propio (`throttle:N,M,nombre`).
 *
 * Sin nombre, Laravel usa UN solo contador por usuario con sesión, o por dominio e IP sin
 * sesión, y cada ruta lo compara contra su propio máximo: una ruta de mucho uso agota el
 * límite de otra más estricta (así nació el 429 del registro de médicos). El 25-nov-2026 las
 * 16 rutas con límite ya llevaban nombre; esta prueba impide que entre una sin él.
 */
class ThrottlePrefixesTest extends TestCase
{
    public function test_ningun_throttle_numerico_va_sin_nombre(): void
    {
        $sinNombre = [];
        $conNombre = 0;

        foreach (Route::getRoutes() as $ruta) {
            foreach ($ruta->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'throttle:')) {
                    continue;
                }
                $partes = explode(',', substr($middleware, strlen('throttle:')));
                // `throttle:api` (limitador con nombre) trae su propia llave; solo vigilamos N,M.
                if (! is_numeric($partes[0])) {
                    continue;
                }
                if (count($partes) < 3 || trim($partes[2]) === '') {
                    $sinNombre[] = implode('|', $ruta->methods()).' '.$ruta->uri().' → '.$middleware;
                } else {
                    $conNombre++;
                }
            }
        }

        $this->assertSame([], $sinNombre, 'Hay throttle sin nombre propio: comparte contador con las demás rutas.');
        $this->assertGreaterThan(0, $conNombre, 'No se encontró ningún throttle: la prueba dejó de mirar las rutas.');
    }

    public function test_dos_rutas_con_limite_no_comparten_contador(): void
    {
        // Cuatro verificaciones de impresos (30 por minuto) no gastan el límite del enlace de
        // resultados (3 por minuto): la cuarta petición al enlace sigue sin ser 429.
        for ($i = 0; $i < 4; $i++) {
            $this->get('/impreso/AAAAAAAAAAAA');
        }

        $respuesta = $this->post(route('results.request-link'), []);

        $this->assertNotSame(429, $respuesta->getStatusCode());
    }
}
