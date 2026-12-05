<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CredentialRequest;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\Nurse;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\Surgeon;
use App\Models\User;
use App\Support\ClinicMode;
use Database\Seeders\ClinicaDemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * UNA SOLA FUENTE DE PERSONAL Y PASO A PRODUCCIÓN (26-oct-2026).
 *
 * el responsable del producto: «los médicos que se inscriben son los mismos que van a aparecer en los catálogos de
 * todo el sistema; también de enfermería». En producción, dos médicos del registro público
 * llevaban más de un mes «pendientes» sin que nadie lo notara, lo aprobado no traía la póliza
 * ni la cédula estatal, no se creaba la cuenta, y un médico dado de alta a mano en Médicos no
 * aparecía en la agenda quirúrgica. Aquí se prueba que eso ya no pasa, y que el paso a
 * producción retira lo ficticio sin borrar nada.
 */
class UnaSolaFuenteDePersonalTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);

        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
        AccessProfile::create(['name' => 'Médico especialista', 'slug' => 'medico']);
        AccessProfile::create(['name' => 'Enfermería (recuperación y hospitalaria)', 'slug' => 'enfermeria']);
    }

    private function documentosMinimos(string $titulo = 'titulo_medicina'): array
    {
        return [
            ['type' => $titulo, 'side' => 'frente', 'file' => UploadedFile::fake()->create('t.pdf', 10, 'application/pdf')],
            ['type' => 'cedula_federal_profesional', 'side' => 'frente', 'file' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')],
            ['type' => 'identificacion', 'side' => 'frente', 'file' => UploadedFile::fake()->image('i.jpg')],
            ['type' => 'fotografia', 'side' => null, 'file' => UploadedFile::fake()->image('f.jpg')],
        ];
    }

    private function aprobar(): \Illuminate\Testing\TestResponse
    {
        $solicitud = CredentialRequest::latest('id')->first();

        return $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar");
    }

    // ── Registro público → todos los catálogos ───────────────────────────────

    public function test_aprobar_a_un_medico_pasa_todo_lo_que_capturo_y_le_da_su_cuenta(): void
    {
        $this->post('/registro/medico', [
            'name' => 'Dr. Ficticio Uno Prueba', 'email' => 'ficticio.uno@ejemplo.test', 'phone' => '6140000000',
            'specialty' => 'Cirugía plástica', 'cedula_federal' => '1111111', 'cedula_estatal' => 'E-2222',
            'cedula_especialidad_federal' => '3333333', 'cedula_especialidad_estatal' => 'EE-4444',
            'council' => 'CMCPER', 'council_certified_on' => '2020-01-15', 'council_expires_on' => '2025-01-15',
            'recertified_on' => '2025-02-01', 'recert_expires_on' => '2030-02-01',
            'insurance_company' => 'Aseguradora de Ejemplo', 'insurance_policy' => 'POL-123',
            'insurance_coverage' => 5000000, 'insurance_expires_on' => '2027-06-30',
            'acepta_aviso' => '1', 'documentos' => $this->documentosMinimos(),
        ])->assertRedirect();

        $respuesta = $this->aprobar()->assertSessionHasNoErrors();

        $doctor = Doctor::firstOrFail();
        $this->assertSame('E-2222', $doctor->cedula_estatal);
        $this->assertSame('EE-4444', $doctor->specialty_license_state);
        $this->assertSame('2020-01-15', $doctor->council_certified_on->toDateString());
        $this->assertSame('2025-02-01', $doctor->recertified_on->toDateString());
        $this->assertSame('2030-02-01', $doctor->council_expires_on->toDateString(), 'La vigencia que manda es la de la recertificación.');
        $this->assertSame('Aseguradora de Ejemplo', $doctor->insurance_company);
        $this->assertSame('POL-123', $doctor->insurance_policy);
        $this->assertEquals(5000000, (float) $doctor->insurance_coverage);
        $this->assertSame('2027-06-30', $doctor->insurance_expires_on->toDateString());

        // En la agenda quirúrgica y en la nota quirúrgica: el catálogo de cirujanos.
        $cirujano = Surgeon::where('doctor_id', $doctor->id)->firstOrFail();
        $this->assertTrue($cirujano->active);

        // Su cuenta, con su puesto, ligada a su lugar en el equipo quirúrgico.
        $cuenta = User::where('email', 'ficticio.uno@ejemplo.test')->firstOrFail();
        $this->assertSame(UserRole::MEDICO, $cuenta->role);
        $this->assertSame('Médico especialista', $cuenta->accessProfile?->name);
        $this->assertFalse((bool) $cuenta->is_demo);
        $this->assertSame($cuenta->id, $cirujano->user_id, 'Sin el vínculo el cirujano no ve sus cirugías.');

        // La contraseña temporal sale UNA vez, en el aviso al administrador, y sirve.
        $aviso = session('success');
        $this->assertMatchesRegularExpression('/contraseña temporal es ([A-Za-z0-9]{5}-[A-Za-z0-9]{5})/u', $aviso);
        preg_match('/contraseña temporal es ([A-Za-z0-9]{5}-[A-Za-z0-9]{5})/u', $aviso, $m);
        $this->assertTrue(Hash::check($m[1], $cuenta->password));
        $this->assertStringNotContainsString($m[1], AuditLog::pluck('description')->join(' '), 'La contraseña no va a la bitácora.');
    }

    public function test_aprobar_a_enfermeria_la_mete_a_su_catalogo_con_sus_datos_y_su_cuenta(): void
    {
        $this->post('/registro/enfermeria', [
            'name' => 'Enf. Ficticia Dos Prueba', 'email' => 'ficticia.dos@ejemplo.test', 'phone' => '6141111111',
            'cedula_federal' => '5555555', 'cedula_estatal' => 'E-6666', 'university' => 'Universidad de Ejemplo',
            'birth_date' => '1990-05-05', 'address' => 'Calle Falsa 123',
            'curp' => 'FIDP900505MCHCRS09',
            'acepta_aviso' => '1', 'documentos' => $this->documentosMinimos('titulo_enfermeria'),
        ])->assertRedirect();

        $this->aprobar()->assertSessionHasNoErrors();

        $enfermera = Nurse::firstOrFail();
        $this->assertSame('ficticia.dos@ejemplo.test', $enfermera->email);
        $this->assertSame('6141111111', $enfermera->phone);
        $this->assertSame('E-6666', $enfermera->cedula_estatal);
        $this->assertSame('Universidad de Ejemplo', $enfermera->university);
        $this->assertSame('1990-05-05', $enfermera->birth_date->toDateString());
        $this->assertTrue($enfermera->active);
        $this->assertArrayNotHasKey('curp', $enfermera->getAttributes(), 'La CURP se queda en la solicitud.');

        $cuenta = User::where('email', 'ficticia.dos@ejemplo.test')->firstOrFail();
        $this->assertSame(UserRole::ENFERMERIA, $cuenta->role);
        $this->assertSame($cuenta->id, $enfermera->user_id);

        // Y la agenda quirúrgica la ofrece.
        $this->actingAs($this->admin)->get('/agenda-qx')->assertInertia(fn ($p) => $p
            ->where('nurses', fn ($lista) => collect($lista)->pluck('name')->contains('Enf. Ficticia Dos Prueba')));
    }

    public function test_si_ya_tenia_usuario_con_ese_correo_se_liga_y_no_se_duplica(): void
    {
        // Con SU cédula: desde el 1-dic-2026 la ficha se liga por cédula, no por correo
        // (el caso de un correo ajeno está en FichaQuirurgicaLigadaPorCedulaTest).
        $existente = User::factory()->create(['email' => 'ya.existe@ejemplo.test', 'role' => UserRole::MEDICO, 'professional_id' => '7777777']);
        $this->post('/registro/medico', [
            'name' => 'Dr. Ya Existe', 'email' => 'ya.existe@ejemplo.test', 'specialty' => 'Cirugía general',
            'cedula_federal' => '7777777', 'acepta_aviso' => '1', 'documentos' => $this->documentosMinimos(),
        ]);

        $this->aprobar()->assertSessionHasNoErrors();

        $this->assertSame(1, User::where('email', 'ya.existe@ejemplo.test')->count());
        $this->assertSame($existente->id, Surgeon::firstOrFail()->user_id);
        $this->assertStringNotContainsString('contraseña temporal', session('success'));
    }

    // ── Alta a mano en Médicos → catálogos ───────────────────────────────────

    public function test_un_medico_dado_de_alta_en_medicos_aparece_en_la_agenda_quirurgica(): void
    {
        $this->actingAs($this->admin)->post('/medicos', [
            'name' => 'Dra. Alta Manual Prueba', 'doctor_type' => 'especialista', 'active' => true,
            'specialty' => 'Cirugía plástica', 'professional_id' => '8888888',
        ])->assertSessionHasNoErrors();

        $doctor = Doctor::firstOrFail();
        $cirujano = Surgeon::where('doctor_id', $doctor->id)->firstOrFail();
        $this->assertSame('8888888', $cirujano->professional_id);

        $this->actingAs($this->admin)->get('/agenda-qx')->assertInertia(fn ($p) => $p
            ->where('surgeons', fn ($lista) => collect($lista)->pluck('name')->contains('Dra. Alta Manual Prueba')));

        // Corregir el nombre en Médicos lo corrige en la agenda; darlo de baja lo saca de ella.
        $this->actingAs($this->admin)->put("/medicos/{$doctor->id}", [
            'name' => 'Dra. Alta Manual Corregida', 'doctor_type' => 'especialista', 'active' => false,
            'specialty' => 'Cirugía plástica', 'professional_id' => '8888888',
        ])->assertSessionHasNoErrors();

        $cirujano->refresh();
        $this->assertSame('Dra. Alta Manual Corregida', $cirujano->name);
        $this->assertFalse($cirujano->active);
        $this->assertSame(1, Surgeon::count(), 'Editar no duplica.');
    }

    public function test_un_anestesiologo_va_a_anestesiologos_aunque_lo_hayan_clasificado_como_especialista(): void
    {
        $this->actingAs($this->admin)->post('/medicos', [
            'name' => 'Dr. Anestesia Prueba', 'doctor_type' => 'especialista', 'active' => true,
            'specialty' => 'Anestesiología', 'professional_id' => '9999999',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Anesthesiologist::where('professional_id', '9999999')->count());
        $this->assertSame(0, Surgeon::count());
    }

    public function test_la_orden_pone_al_dia_a_los_medicos_que_nunca_entraron_a_su_catalogo(): void
    {
        $huerfano = Doctor::create(['name' => 'Dr. Sin Catalogo', 'doctor_type' => 'especialista', 'active' => true, 'professional_id' => '1212121']);
        $ligado = Doctor::create(['name' => 'Dra. Ya Ligada', 'doctor_type' => 'anestesiologo', 'active' => true, 'professional_id' => '3434343']);
        Anesthesiologist::create(['name' => 'Dra. Ya Ligada', 'doctor_id' => $ligado->id, 'professional_id' => '3434343', 'active' => true]);

        $this->artisan('catalogos:sincronizar-medicos')->assertSuccessful();
        $this->assertSame(0, Surgeon::count(), 'El ensayo no escribe.');

        $this->artisan('catalogos:sincronizar-medicos --ejecutar')->assertSuccessful();
        $this->assertSame(1, Surgeon::where('doctor_id', $huerfano->id)->count());
        $this->assertSame(1, Anesthesiologist::count(), 'Lo que ya estaba ligado no se duplica.');

        $this->artisan('catalogos:sincronizar-medicos --ejecutar')->expectsOutputToContain('Nada que poner al día')->assertSuccessful();
    }

    // ── Aviso de pendientes ──────────────────────────────────────────────────

    public function test_las_solicitudes_pendientes_se_ven_en_el_menu(): void
    {
        $this->post('/registro/medico', [
            'name' => 'Dr. Pendiente Prueba', 'email' => 'p@ejemplo.test', 'specialty' => 'Cirugía',
            'cedula_federal' => '4545454', 'acepta_aviso' => '1', 'documentos' => $this->documentosMinimos(),
        ]);

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('menuBadges', fn ($b) => ($b['menu.medicos'] ?? 0) === 1));
    }

    // ── Paso a producción ────────────────────────────────────────────────────

    public function test_pasar_a_produccion_retira_lo_ficticio_sin_borrar_y_cierra_el_modo_demo(): void
    {
        $demo = User::factory()->create(['email' => 'medico@his.test', 'is_demo' => true, 'active' => true]);
        $real = User::factory()->create(['email' => 'real@clinica.test', 'is_demo' => false, 'active' => true]);
        $empleadoDemo = Employee::create(['nombre' => 'Laura Recepción', 'puesto' => 'Recepción', 'activo' => true, 'fecha_ingreso' => '2026-01-01', 'branch_id' => $this->branch->id]);
        $empleadoReal = Employee::create(['nombre' => 'Persona Real Prueba', 'puesto' => 'Admisión', 'activo' => true, 'fecha_ingreso' => '2026-01-01', 'branch_id' => $this->branch->id]);
        $doctorDemo = Doctor::create(['name' => 'Dr. Emiliano Vargas Sotelo', 'doctor_type' => 'especialista', 'active' => true, 'professional_id' => '0000001']);
        Surgeon::create(['name' => 'Dr. Emiliano Vargas Sotelo', 'doctor_id' => $doctorDemo->id, 'professional_id' => '0000001', 'active' => true]);
        $doctorReal = Doctor::create(['name' => 'Dra. Real Prueba', 'doctor_type' => 'especialista', 'active' => true, 'professional_id' => '1010101']);
        Supplier::create(['name' => ClinicaDemoDataSeeder::PROVEEDOR_DEMO, 'active' => true, 'bank_name' => 'Banco de Demostración', 'bank_is_demo' => true]);
        // Duplicados « *@» capturados a mano. El único quirófano lleva cirugías reales.
        $quirofano = \DB::table('operating_rooms')->insertGetId(['branch_id' => $this->branch->id, 'name' => 'Quirofano 1 *@', 'active' => true]);
        $convenio = \DB::table('payers')->insertGetId(['name' => 'Seguros de Ejemplo *@', 'active' => true]);

        $this->artisan('his:pasar-a-produccion')->assertSuccessful();
        $this->assertFalse(ClinicMode::esReal(), 'El ensayo no enciende nada.');
        $this->assertTrue($demo->fresh()->active);

        $this->artisan('his:pasar-a-produccion --ejecutar')->assertSuccessful();

        $this->assertTrue(ClinicMode::esReal());
        $this->assertFalse($demo->fresh()->active);
        $this->assertTrue($real->fresh()->active, 'Las cuentas reales siguen entrando.');
        $this->assertFalse((bool) $empleadoDemo->fresh()->activo);
        $this->assertNotNull($empleadoDemo->fresh()->fecha_baja);
        $this->assertTrue((bool) $empleadoReal->fresh()->activo);
        $this->assertFalse($doctorDemo->fresh()->active);
        $this->assertFalse(Surgeon::where('professional_id', '0000001')->first()->active);
        $this->assertTrue($doctorReal->fresh()->active);
        $proveedor = Supplier::where('name', ClinicaDemoDataSeeder::PROVEEDOR_DEMO)->first();
        $this->assertFalse((bool) $proveedor->active);
        $this->assertNull($proveedor->bank_name);

        $this->assertSame('Quirofano 1', \DB::table('operating_rooms')->find($quirofano)->name);
        $this->assertSame(1, (int) \DB::table('operating_rooms')->find($quirofano)->active, 'El único quirófano no se apaga.');
        $this->assertSame(0, (int) \DB::table('payers')->find($convenio)->active);

        // Nada se borró, y quedó constancia.
        $this->assertSame(2, Doctor::count());
        $this->assertSame(2, Employee::count());
        $this->assertSame(1, AuditLog::where('action', 'CLINIC_WENT_LIVE')->count());

        // Una cuenta demo ya no entra.
        $this->post('/login', ['email' => 'medico@his.test', 'password' => 'password'])->assertSessionHasErrors();
        $this->assertGuest();

        // Y la orden no vuelve a correr.
        $this->artisan('his:pasar-a-produccion --ejecutar')->expectsOutputToContain('ya está en uso real')->assertSuccessful();
    }

    public function test_sin_correo_saliente_en_produccion_el_enlace_de_recuperacion_no_va_a_los_registros(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $usuario = User::factory()->create(['email' => 'alguien@clinica.test']);
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);

        // Con el entorno en «production» el CSRF deja de saltarse como en pruebas.
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])
            ->post('/forgot-password', ['email' => 'alguien@clinica.test'])
            ->assertSessionHas('status', fn ($s) => str_contains((string) $s, 'administrador de la clínica'));

        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $this->assertSame(0, \DB::table('password_reset_tokens')->count(), 'No debe quedar un token vivo que nadie recibió.');
    }
}
