<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CredentialRequest;
use App\Models\Doctor;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use App\Support\ViewAccess;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * LA FICHA QUIRÚRGICA SE LIGA A LA CUENTA POR CÉDULA (recorrido de pruebas del 30-nov-2026).
 *
 * La clínica programó una cirugía con un médico y al médico no le aparecía: ni en su bandeja de
 * Procedimientos ni al filtrar por «Médico responsable». Su ficha de cirujano estaba ligada a la
 * cuenta de un ADMINISTRADOR: la solicitud de registro llegó con el correo de esa cuenta, y al
 * aprobarla se ligaba «la cuenta que tenga ese correo». AgendaQX copió esa liga al médico
 * responsable. La cuenta real del médico se creó después y nada la ligó.
 *
 * Regla desde el 1-dic: la ficha se liga a la cuenta ACTIVA con su misma cédula (sin espacios ni
 * mayúsculas); sin cuenta con esa cédula queda sin ligar; con varias no adivina. Nombres,
 * correos y cédulas ficticios.
 */
class FichaQuirurgicaLigadaPorCedulaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
        ViewAccess::flush();
        Setting::set('quirofano_enabled', true);

        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    private function documentosMinimos(): array
    {
        return [
            ['type' => 'titulo_medicina', 'side' => 'frente', 'file' => UploadedFile::fake()->create('t.pdf', 10, 'application/pdf')],
            ['type' => 'cedula_federal_profesional', 'side' => 'frente', 'file' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')],
            ['type' => 'identificacion', 'side' => 'frente', 'file' => UploadedFile::fake()->image('i.jpg')],
            ['type' => 'fotografia', 'side' => null, 'file' => UploadedFile::fake()->image('f.jpg')],
        ];
    }

    private function aprobarUltimaSolicitud(): TestResponse
    {
        $solicitud = CredentialRequest::latest('id')->firstOrFail();

        return $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar");
    }

    /** Alta de una cuenta en Configuración › Usuarios, como lo hace administración. */
    private function altaDeCuenta(array $datos): User
    {
        $this->actingAs($this->admin)->post('/configuracion/usuarios', array_merge([
            'password' => 'secreta-123',
            'role' => UserRole::MEDICO->value,
            'branch_id' => $this->branch->id,
            'show_kpis' => false,
            'active' => true,
        ], $datos))->assertSessionHasNoErrors()->assertRedirect();

        return User::where('email', $datos['email'])->firstOrFail();
    }

    /** Lo necesario para programar una cirugía en AgendaQX. */
    private function catalogoQx(): array
    {
        return [
            'payer' => Payer::factory()->create(['name' => 'Particular']),
            'patient' => Patient::factory()->create(),
            'servicio' => StudyType::factory()->create(['name' => 'Procedimiento ficticio', 'is_qx' => true]),
            'quirofano' => OperatingRoom::create(['name' => 'Quirófano 1', 'branch_id' => $this->branch->id, 'active' => true]),
        ];
    }

    private function programar(Surgeon $cirujano, array $qx, ?Carbon $inicio = null): Study
    {
        $inicio ??= now()->addDay()->setTime(9, 0);
        $this->actingAs($this->admin)->post('/agenda-qx/surgeries', [
            'patient_id' => $qx['patient']->id,
            'branch_id' => $this->branch->id,
            'study_type_id' => $qx['servicio']->id,
            'payer_id' => $qx['payer']->id,
            'surgeon_id' => $cirujano->id,
            'operating_room_id' => $qx['quirofano']->id,
            'scheduled_start' => $inicio->toDateTimeString(),
            'scheduled_end' => $inicio->copy()->addHours(2)->toDateTimeString(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Study::latest('id')->firstOrFail();
    }

    private function bitacoraDeLiga(int $fichaId, string $clase = Surgeon::class)
    {
        return AuditLog::where('action', 'STAFF_ACCOUNT_LINK')->where('model_type', $clase)->where('model_id', $fichaId)->orderBy('id')->get();
    }

    // ── La causa ─────────────────────────────────────────────────────────────

    public function test_la_solicitud_con_el_correo_de_un_administrador_no_le_liga_la_ficha_del_medico(): void
    {
        // Lo que pasó el 29-nov: la solicitud llegó con el correo de una cuenta de administración
        // (sin cédula), y la cuenta del médico se dio de alta una hora después.
        $delCorreo = User::factory()->create([
            'role' => UserRole::ADMIN, 'email' => 'administracion@ejemplo.test', 'branch_id' => $this->branch->id,
        ]);
        $this->post('/registro/medico', [
            'name' => 'Dr. Ficticio Cinco Prueba', 'email' => 'administracion@ejemplo.test', 'specialty' => 'Cirugía general',
            'cedula_federal' => '5550001', 'acepta_aviso' => '1', 'documentos' => $this->documentosMinimos(),
        ])->assertRedirect();

        $this->aprobarUltimaSolicitud()->assertSessionHasNoErrors()->assertRedirect();

        $ficha = Surgeon::where('professional_id', '5550001')->firstOrFail();
        $this->assertNotSame($delCorreo->id, $ficha->user_id,
            'La ficha del médico quedó ligada a la cuenta del correo (un administrador): sus cirugías nacen a nombre de esa cuenta y él no las ve.');
        $this->assertNull($ficha->user_id, 'Ninguna cuenta activa tiene su cédula: la ficha debe quedar sin ligar.');
        $this->assertStringContainsString('quedó SIN cuenta', session('success'), 'El aviso debe decir que la ficha no tiene cuenta.');

        // La cuenta del médico llega después, con la cédula capturada con espacios y otra caja.
        $cuenta = $this->altaDeCuenta(['name' => 'Dr. Ficticio Cinco Prueba', 'email' => 'dr.cinco@ejemplo.test', 'professional_id' => ' 555 0001 ']);

        $this->assertSame($cuenta->id, $ficha->fresh()->user_id, 'La cuenta creada después de la ficha no quedó ligada a ella.');
        $asiento = $this->bitacoraDeLiga($ficha->id)->last();
        $this->assertNotNull($asiento, 'El cambio de liga no quedó en audit_log.');
        $this->assertNull($asiento->old_values['user_id']);
        $this->assertSame($cuenta->id, $asiento->new_values['user_id']);
        $this->assertSame($this->admin->id, $asiento->user_id, 'La bitácora debe decir quién hizo el cambio que ligó la ficha.');

        // Y la cirugía que programa administración nace a nombre del médico, no de quien programa.
        $study = $this->programar($ficha->fresh(), $this->catalogoQx());
        $this->assertSame($cuenta->id, $study->radiologist_id);
    }

    public function test_en_catalogos_la_ficha_no_se_liga_a_la_cuenta_que_se_elija_sino_a_la_de_su_cedula(): void
    {
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => 'abc-123', 'branch_id' => $this->branch->id]);

        // El formulario viejo mandaba la cuenta elegida en el selector: aquí, la de quien captura.
        $this->actingAs($this->admin)->post('/catalogs/staff', [
            'type' => 'surgeon', 'name' => 'Dr. Ficticio Seis Prueba', 'professional_id' => 'ABC-123 ',
            'active' => true, 'user_id' => $this->admin->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $ficha = Surgeon::where('name', 'Dr. Ficticio Seis Prueba')->firstOrFail();
        $this->assertSame($medico->id, $ficha->user_id, 'La ficha se ligó a la cuenta elegida y no a la de su cédula.');
        $this->assertStringContainsString('misma cédula', session('success'));

        // Ni escribiendo `user_id` directo en el modelo se puede ligar a otra cuenta.
        $ficha->forceFill(['user_id' => $this->admin->id])->save();
        $this->assertSame($medico->id, $ficha->fresh()->user_id);
        $this->assertStringContainsString("se pidió la cuenta #{$this->admin->id}", $this->bitacoraDeLiga($ficha->id)->last()->description);
    }

    // ── La regla ─────────────────────────────────────────────────────────────

    public function test_con_dos_cuentas_activas_con_la_misma_cedula_no_adivina(): void
    {
        $una = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => 'X1']);
        $otra = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => ' x 1']);

        $this->actingAs($this->admin)->post('/catalogs/staff', [
            'type' => 'anesthesiologist', 'name' => 'Dra. Ficticia Ocho Prueba', 'professional_id' => 'X1', 'active' => true,
        ])->assertSessionHasNoErrors();

        $ficha = Anesthesiologist::where('name', 'Dra. Ficticia Ocho Prueba')->firstOrFail();
        $this->assertNull($ficha->user_id, 'Con dos cuentas con la misma cédula no se elige ninguna.');
        $this->assertStringContainsString('2 cuentas activas', session('success'));

        // Se corrige una de las cuentas (deja de estar activa) y al guardar la ficha se liga a la única.
        $otra->forceFill(['active' => false])->save();
        $this->actingAs($this->admin)->post('/catalogs/staff', [
            'type' => 'anesthesiologist', 'id' => $ficha->id, 'name' => 'Dra. Ficticia Ocho Prueba', 'professional_id' => 'X1', 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame($una->id, $ficha->fresh()->user_id);
    }

    public function test_con_dos_cuentas_conserva_la_que_ya_tenia_si_es_una_de_ellas(): void
    {
        $una = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => 'Q9']);
        $ficha = Surgeon::create(['name' => 'Dr. Ficticio Nueve Prueba', 'professional_id' => 'Q9', 'active' => true]);
        $this->assertSame($una->id, $ficha->user_id);

        // Nace una segunda cuenta con la misma cédula: la liga que ya cuadraba no se mueve ni se borra.
        User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => 'q9']);
        $this->assertSame($una->id, $ficha->fresh()->user_id);
    }

    public function test_una_cuenta_inactiva_no_se_liga_y_al_reactivarla_si(): void
    {
        $cuenta = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => 'Y2', 'active' => false]);
        $ficha = Surgeon::create(['name' => 'Dr. Ficticio Diez Prueba', 'professional_id' => 'Y2', 'active' => true]);
        $this->assertNull($ficha->user_id);

        $cuenta->update(['active' => true]);
        $this->assertSame($cuenta->id, $ficha->fresh()->user_id);
    }

    public function test_sin_cedula_en_la_ficha_queda_sin_ligar(): void
    {
        $this->actingAs($this->admin)->post('/catalogs/staff', [
            'type' => 'surgeon', 'name' => 'Dr. Ficticio Once Prueba', 'active' => true, 'user_id' => $this->admin->id,
        ])->assertSessionHasNoErrors();

        $this->assertNull(Surgeon::where('name', 'Dr. Ficticio Once Prueba')->value('user_id'));
        $this->assertStringContainsString('captura su cédula', session('success'));
    }

    public function test_corregir_la_cedula_en_medicos_o_en_la_cuenta_mantiene_la_liga(): void
    {
        $cuentaA = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => '1112223']);
        $cuentaB = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => '9998887']);

        // Alta en Médicos: su reflejo en cirujanos nace con la cédula y se liga a la cuenta A.
        $this->actingAs($this->admin)->post('/medicos', [
            'name' => 'Dra. Ficticia Doce Prueba', 'doctor_type' => 'especialista', 'active' => true,
            'professional_id' => '1112223', 'specialty' => 'Cirugía plástica',
        ])->assertSessionHasNoErrors();
        $doctor = Doctor::where('name', 'Dra. Ficticia Doce Prueba')->firstOrFail();
        $ficha = Surgeon::where('doctor_id', $doctor->id)->firstOrFail();
        $this->assertSame($cuentaA->id, $ficha->user_id);

        // La cédula estaba mal: se corrige en Médicos y la ficha pasa a la cuenta que sí la tiene.
        $this->actingAs($this->admin)->put("/medicos/{$doctor->id}", [
            'name' => 'Dra. Ficticia Doce Prueba', 'doctor_type' => 'especialista', 'active' => true,
            'professional_id' => '9998887', 'specialty' => 'Cirugía plástica',
        ])->assertSessionHasNoErrors();
        $this->assertSame($cuentaB->id, $ficha->fresh()->user_id);

        // Otra ficha sin cuenta; la cuenta tenía la cédula mal capturada y se corrige en Usuarios.
        $sola = Surgeon::create(['name' => 'Dr. Ficticio Trece Prueba', 'professional_id' => '4445556', 'active' => true]);
        $cuentaC = User::factory()->create(['role' => UserRole::MEDICO, 'professional_id' => '4445565', 'email' => 'dr.trece@ejemplo.test', 'name' => 'Dr. Ficticio Trece Prueba']);
        $this->assertNull($sola->fresh()->user_id);
        $this->altaDeCuenta(['id' => $cuentaC->id, 'name' => 'Dr. Ficticio Trece Prueba', 'email' => 'dr.trece@ejemplo.test', 'professional_id' => '4445556']);
        $this->assertSame($cuentaC->id, $sola->fresh()->user_id);
    }

    // ── De punta a punta ─────────────────────────────────────────────────────

    public function test_de_punta_a_punta_el_medico_ve_la_cirugia_que_le_programa_administracion(): void
    {
        $this->seed(AccessProfileSeeder::class);
        $perfil = AccessProfile::where('slug', 'medico')->firstOrFail();
        $this->assertSame('Médico especialista', $perfil->name);

        $medico = User::factory()->create([
            'name' => 'Dra. Ficticia Catorce Prueba', 'role' => UserRole::MEDICO, 'access_profile_id' => $perfil->id,
            'branch_id' => $this->branch->id, 'professional_id' => '3216549', 'active' => true,
        ]);
        $otroMedico = User::factory()->create([
            'role' => UserRole::MEDICO, 'access_profile_id' => $perfil->id, 'branch_id' => $this->branch->id,
            'professional_id' => '3216550', 'active' => true,
        ]);
        $this->assertTrue($medico->fresh()->limitedToAssignedStudies(), 'Precondición: el perfil sembrado limita al médico a sus asignados.');

        // Su ficha nace desde Médicos con su cédula y queda ligada a su cuenta.
        $this->actingAs($this->admin)->post('/medicos', [
            'name' => 'Dra. Ficticia Catorce Prueba', 'doctor_type' => 'especialista', 'active' => true,
            'professional_id' => '3216549', 'specialty' => 'Cirugía plástica',
        ])->assertSessionHasNoErrors();
        $ficha = Surgeon::where('professional_id', '3216549')->firstOrFail();
        $this->assertSame($medico->id, $ficha->user_id);

        // Administración programa hoy y confirma la llegada (la bandeja no muestra Agendados).
        $qx = $this->catalogoQx();
        $study = $this->programar($ficha, $qx, today()->setTime(7, 0));
        $this->assertSame($medico->id, $study->radiologist_id);
        $surgery = Surgery::where('study_id', $study->id)->firstOrFail();
        $this->actingAs($this->admin)->post("/agenda-qx/surgeries/{$surgery->id}/confirm", ['patient_arrived' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);

        // Un procedimiento de otro médico, para comprobar que no se le cuela.
        $ajeno = Study::create([
            'patient_id' => $qx['patient']->id, 'branch_id' => $this->branch->id, 'payer_id' => $qx['payer']->id,
            'study_date' => now(), 'status' => StudyStatus::EN_PROCESO, 'radiologist_id' => $otroMedico->id,
        ]);

        $suBandeja = $this->idsDeLaBandeja($medico);
        $this->assertContains($study->id, $suBandeja, 'El médico no ve en su bandeja la cirugía que le programaron.');
        $this->assertNotContains($ajeno->id, $suBandeja);

        $filtrada = $this->idsDeLaBandeja($this->admin, ['medico_id' => $medico->id]);
        $this->assertContains($study->id, $filtrada, 'Al filtrar por «Médico responsable» no aparece su cirugía.');
        $this->assertNotContains($ajeno->id, $filtrada);
    }

    private function idsDeLaBandeja(User $user, array $filtros = []): array
    {
        $ids = [];
        $this->actingAs($user)->get('/procedimientos?'.http_build_query($filtros))->assertOk()
            ->assertInertia(function ($page) use (&$ids) {
                $ids = collect($page->toArray()['props']['studies'])->pluck('id')->all();
            });

        return $ids;
    }
}
