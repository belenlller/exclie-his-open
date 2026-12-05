<?php

namespace Tests\Feature;

use App\Mail\PortalAccessLinkMail;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * PORTAL PÚBLICO DE RESULTADOS.
 *
 * Obligación transversal del contrato: cada sistema entrega resultados por portal web Y por
 * impresos con folio trazable. La clínica tenía la mitad; su ausencia era además la causa de
 * que los 62 PDF de diagnóstico dieran 500.
 *
 * Esto sirve PHI SIN sesión de personal, así que lo que se prueba primero no es que funcione
 * sino que no se abra de más:
 *  · el acceso es por TOKEN OPACO, no por «expediente + fecha de nacimiento» (credencial
 *    adivinable sobre identificadores enumerables);
 *  · la fecha de nacimiento es SEGUNDO factor DETRÁS del token, que es cosa distinta;
 *  · pedir un enlace responde siempre lo mismo, exista o no el correo (anti-enumeración);
 *  · el `studyId` del PDF es enumerable: no basta con tener sesión de paciente.
 */
class ResultPortalTest extends TestCase
{
    use RefreshDatabase;

    private function estudioAprobado(array $paciente = []): Study
    {
        $study = Study::factory()
            ->for(Patient::factory()->state($paciente + [
                'birth_date' => '1990-05-04',
                'email' => 'paciente@ejemplo.test',
            ]))
            ->create(['status' => 11]);

        $medico = User::factory()->create(['active' => true]);
        Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => StudyType::factory()->create()->id,
            'user_id' => $medico->id,
            'text' => 'Hallazgos.', 'is_current' => true, 'version' => 1,
            'status' => 11, 'approved_at' => now(), 'approved_by' => $medico->id,
        ]);

        return $study->fresh();
    }

    // ── Cómo NO se entra ───────────────────────────────────────────────────────────

    public function test_no_hay_acceso_con_expediente_y_fecha_de_nacimiento(): void
    {
        // El patrón del legacy: usuario = número de expediente, contraseña = fecha de
        // nacimiento. Sobre identificadores enumerables eso no es una credencial.
        $study = $this->estudioAprobado();

        $this->post('/resultados/verificar', [
            'expediente' => $study->patient_id,
            'birth_date' => '1990-05-04',
        ])->assertRedirect('/resultados');

        $this->assertFalse(session()->has('patient_auth_id'));
    }

    public function test_un_token_inventado_no_abre_nada(): void
    {
        $this->get('/resultados/ver/'.str_repeat('a', 40))
            ->assertRedirect('/resultados');

        $this->assertFalse(session()->has('patient_auth_id'));
    }

    public function test_un_token_vencido_no_abre_nada(): void
    {
        $study = $this->estudioAprobado();
        $token = ResultToken::issueFor($study);
        $token->forceFill(['expires_at' => now()->subHour()])->save();

        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados');

        $this->assertFalse(session()->has('patient_auth_id'));
    }

    public function test_el_token_solo_deja_pendiente_el_segundo_factor_no_da_acceso(): void
    {
        // El token es el factor primario; por sí solo NO muestra PHI.
        $study = $this->estudioAprobado();
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados/verificar');

        $this->assertFalse(session()->has('patient_auth_id'), 'El token abrió el expediente sin segundo factor');
        $this->get('/resultados/dashboard')->assertRedirect('/resultados');
    }

    public function test_el_segundo_factor_equivocado_no_entra_y_se_bloquea_al_insistir(): void
    {
        $study = $this->estudioAprobado();
        $token = ResultToken::issueFor($study);
        $this->get("/resultados/ver/{$token->token}");

        for ($i = 0; $i < 4; $i++) {
            $this->post('/resultados/verificar', ['birth_date' => '1980-01-01'])
                ->assertRedirect('/resultados/verificar');
        }

        // Al quinto intento se cancela la sesión pendiente y hay que pedir enlace nuevo.
        $this->post('/resultados/verificar', ['birth_date' => '1980-01-01'])
            ->assertRedirect('/resultados');

        $this->assertFalse(session()->has('patient_auth_id'));
    }

    public function test_con_fecha_de_nacimiento_aproximada_no_hay_segundo_factor(): void
    {
        // 27-oct-2026: el alta acepta sólo la edad y guarda «hoy menos N años» marcada como
        // estimada. Esa fecha no la sabe la paciente y la puede deducir quien vea el alta.
        $study = $this->estudioAprobado(Patient::nacimiento(null, 35));
        $aproximada = $study->patient->birth_date->format('Y-m-d');
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/ver/{$token->token}")
            ->assertRedirect('/resultados')
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'fecha de nacimiento completa'));
        $this->assertFalse(session()->has('pending_token_id'));

        // Ni con la fecha aproximada exacta, por POST directo con una sesión pendiente.
        session([
            'pending_token_id' => $token->id,
            'pending_study_id' => $study->id,
            'pending_patient_id' => $study->patient_id,
            'pending_2fa_attempts' => 0,
        ]);
        $this->post('/resultados/verificar', ['birth_date' => $aproximada])->assertRedirect('/resultados');

        $this->assertFalse(session()->has('patient_auth_id'));
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'PATIENT_PORTAL_2FA_UNAVAILABLE')->count());
        $this->assertSame(0, \App\Models\AuditLog::where('action', 'PATIENT_PORTAL_2FA_FAILED')->count());
    }

    public function test_sin_fecha_de_nacimiento_no_hay_segundo_factor(): void
    {
        // Alta con sólo el nombre: birth_date nulo.
        $study = $this->estudioAprobado(['birth_date' => null]);
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados');

        $this->assertFalse(session()->has('pending_token_id'));
        $this->assertFalse(session()->has('patient_auth_id'));
    }

    public function test_al_capturar_la_fecha_real_el_mismo_enlace_ya_abre(): void
    {
        $study = $this->estudioAprobado(Patient::nacimiento(null, 35));
        $token = ResultToken::issueFor($study);
        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados');

        $study->patient->update(Patient::nacimiento('1990-05-04', null));

        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados/verificar');
        $this->post('/resultados/verificar', ['birth_date' => '1990-05-04'])
            ->assertRedirect('/resultados/dashboard');
        $this->assertSame($study->patient_id, session('patient_auth_id'));
    }

    // ── Cómo SÍ se entra ───────────────────────────────────────────────────────────

    public function test_token_mas_fecha_de_nacimiento_abre_el_expediente(): void
    {
        $study = $this->estudioAprobado();
        $token = ResultToken::issueFor($study);

        $this->get("/resultados/ver/{$token->token}");
        $this->post('/resultados/verificar', ['birth_date' => '1990-05-04'])
            ->assertRedirect('/resultados/dashboard');

        $this->assertSame($study->patient_id, session('patient_auth_id'));
        $this->get('/resultados/dashboard')->assertOk();
    }

    public function test_la_paciente_descarga_su_pdf_pero_no_el_de_otra(): void
    {
        $mio = $this->estudioAprobado();
        $ajeno = $this->estudioAprobado(['email' => 'otra@ejemplo.test']);

        $token = ResultToken::issueFor($mio);
        $this->get("/resultados/ver/{$token->token}");
        $this->post('/resultados/verificar', ['birth_date' => '1990-05-04']);

        $this->get("/resultados/pdf/{$mio->id}")->assertOk();

        // El identificador del estudio es enumerable: tener sesión de paciente no basta.
        $this->get("/resultados/pdf/{$ajeno->id}")->assertForbidden();
    }

    // ── Solicitar enlace ───────────────────────────────────────────────────────────

    public function test_pedir_enlace_responde_igual_exista_o_no_el_correo(): void
    {
        Mail::fake();
        $this->estudioAprobado();

        $conCuenta = $this->post('/resultados/solicitar-enlace', ['email' => 'paciente@ejemplo.test']);
        $sinCuenta = $this->post('/resultados/solicitar-enlace', ['email' => 'nadie@ejemplo.test']);

        // Misma redirección y mismo mensaje: por la respuesta no se puede averiguar quién
        // es paciente de la clínica.
        $this->assertSame($conCuenta->getTargetUrl(), $sinCuenta->getTargetUrl());
        $this->assertSame(
            session()->get('status'),
            $sinCuenta->getSession()->get('status'),
        );

        Mail::assertSent(PortalAccessLinkMail::class, 1);
    }

    public function test_el_portal_no_se_indexa_ni_se_cachea(): void
    {
        // Es PHI servida sin sesión de personal.
        $res = $this->get('/resultados')->assertOk();

        $this->assertStringContainsString('noindex', strtolower($res->headers->get('X-Robots-Tag') ?? ''));
        $this->assertStringContainsString('no-store', strtolower($res->headers->get('Cache-Control') ?? ''));
    }

    public function test_el_portal_lleva_la_marca_de_esta_clinica_y_no_la_del_sistema_de_origen(): void
    {
        // Al portar esta pantalla venía QUEMADO el nombre del consultorio de origen, y se
        // publicó así: cualquiera que abriera el portal de la clínica leía el nombre de otro
        // consultorio. Es marca ajena en el código, y aquí es más caro que en un impreso,
        // porque es la cara pública al paciente.
        //
        // La regla no es «no digas ese nombre»: es que la marca salga de `ClinicIdentity`,
        // la misma fuente que el membrete. Así el mismo código sirve de demo de Exclie sin
        // tocar una línea.
        \App\Models\Setting::set('company_name', 'Clínica de Prueba');

        $props = $this->get('/resultados')->assertOk()->viewData('page')['props'];

        $this->assertSame('Clínica de Prueba', $props['clinic']['name'] ?? null);
    }

    public function test_el_portal_no_ofrece_accesos_que_este_sistema_no_tiene(): void
    {
        // La pantalla portada traía dos caminos más: cuenta con contraseña y «entrar como
        // paciente de demostración». Los dos apuntaban a rutas del sistema de origen que aquí
        // NO existen — un botón que lleva a un 404 es peor que no tenerlo, y el de demostración
        // además cargaba el correo de una paciente de la otra clínica.
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('portal.login.password'));

        $html = (string) $this->get('/resultados')->assertOk()->getContent();

        $this->assertStringNotContainsString('/portal/login/password', $html);
        $this->assertSame([], \Tests\Support\ClientTraces::find($html), 'El portal lleva el rastro de otra clínica.');
    }

    public function test_ninguna_pantalla_del_portal_ni_el_correo_llevan_marca_ajena(): void
    {
        // Barrido, no un caso: la marca del sistema de origen estaba en las TRES pantallas y
        // en el correo. Corregir sólo la que se vio habría dejado las otras publicadas.
        $archivos = array_merge(
            glob(resource_path('js/Pages/ResultPortal*.vue')) ?: [],
            [resource_path('views/emails/portal-access-link.blade.php')],
        );

        $this->assertGreaterThanOrEqual(4, count($archivos), 'Faltan archivos del portal por revisar');

        $sucios = [];
        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            // Se buscan nombres propios de OTRAS clínicas de la familia por huella
            // (Tests\Support\ClientTraces): la lista en claro no vive en el repositorio.
            foreach (\Tests\Support\ClientTraces::find($contenido) as $ajeno) {
                $sucios[] = basename($archivo).": {$ajeno}";
            }
        }

        $this->assertSame([], $sucios, implode("\n", array_merge(
            ['Marca de otra clínica en el portal. La identidad sale de `ClinicIdentity`,',
             'la misma fuente que el membrete — así el código sirve de demo sin tocarlo:'],
            $sucios,
        )));
    }

    public function test_salir_cierra_la_sesion_de_la_paciente(): void
    {
        $study = $this->estudioAprobado();
        $token = ResultToken::issueFor($study);
        $this->get("/resultados/ver/{$token->token}");
        $this->post('/resultados/verificar', ['birth_date' => '1990-05-04']);

        $this->post('/resultados/logout')->assertRedirect();

        $this->assertFalse(session()->has('patient_auth_id'));
        $this->get('/resultados/dashboard')->assertRedirect('/resultados');
    }
}
