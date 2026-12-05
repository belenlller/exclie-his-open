<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\SurgicalNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * la purga de datos de prueba y `seals:verify` tienen que entenderse.
 *
 * El 19-oct-2026 el arranque de PROD reportó «CADENA DE SELLOS ROTA: documento_ausente:
 * Interpretation #2». Borrar una paciente arrastra en cascada sus documentos sellados y el
 * sello se queda: sin constancia de qué se llevó la purga, una baja autorizada y una nota
 * borrada a mano se ven igual. Aquí se prueba que la purga nombre lo que se lleva, que el
 * verificador lo acepte por ese nombre, y que nada más quede tapado.
 */
class PurgedSealedDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private int $branchId;

    private int $payerId;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        Setting::set('clinic_live', false);

        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $this->payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->admin = User::forceCreate([
            'name' => 'Dra. Sello', 'email' => 'sello@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->branchId,
        ]);
    }

    /** Paciente con una nota quirúrgica finalizada (y sellada) por la ruta real. */
    private function pacienteConNotaSellada(string $nombre): SurgicalNote
    {
        $patient = Patient::forceCreate([
            'first_name' => $nombre, 'paternal_last_name' => 'Beta', 'gender' => 'Femenino', 'birth_date' => '1985-02-26',
            'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);
        $study = Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $this->branchId, 'payer_id' => $this->payerId,
            'study_date' => now(), 'status' => 1,
        ]);
        $this->actingAs($this->admin)->put("/studies/{$study->id}/surgical-note", [
            'findings' => 'Sin incidentes', 'surgery_time' => '90', 'finalize' => true,
        ])->assertSessionHasNoErrors();

        return SurgicalNote::where('study_id', $study->id)->firstOrFail();
    }

    public function test_la_purga_nombra_los_documentos_sellados_y_el_verificador_los_da_por_retirados(): void
    {
        $note = $this->pacienteConNotaSellada('PRUEBA-Ana');
        $this->pacienteConNotaSellada('Lucía');

        $this->artisan('his:purgar-datos-de-prueba')
            ->expectsOutputToContain('SurgicalNote#'.$note->id)
            ->assertExitCode(0);
        $this->assertNotNull(SurgicalNote::find($note->id), 'el ensayo no borra');

        $this->artisan('his:purgar-datos-de-prueba', ['--ejecutar' => true])->assertExitCode(0);

        $this->assertNull(SurgicalNote::find($note->id));
        $this->assertSame(2, DocumentSeal::count(), 'los sellos son la cadena probatoria: no se borran');
        $log = AuditLog::where('action', 'TEST_DATA_PURGED')->firstOrFail();
        $this->assertSame([SurgicalNote::class.'#'.$note->id], $log->new_values['documentos_sellados']);

        $this->artisan('seals:verify')
            ->expectsOutputToContain('1 documento(s) coinciden con su sello; 1 retirado(s) por la purga de datos de prueba')
            ->assertExitCode(0);
    }

    public function test_una_purga_no_tapa_un_documento_real_borrado_a_mano(): void
    {
        $this->pacienteConNotaSellada('PRUEBA-Ana');
        $real = $this->pacienteConNotaSellada('Lucía');

        $this->artisan('his:purgar-datos-de-prueba', ['--ejecutar' => true])->assertExitCode(0);
        DB::table('surgical_notes')->where('id', $real->id)->delete();

        $this->artisan('seals:verify')
            ->expectsOutputToContain("documento_ausente: SurgicalNote #{$real->id} estaba sellado y ya no existe.")
            ->assertExitCode(1);
    }

    public function test_una_purga_vieja_que_no_nombraba_documentos_se_sugiere_pero_no_se_da_por_buena(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        // Así quedaba el asiento antes de este cambio: sin `documentos_sellados`.
        $legacy = AuditLog::create([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Purga de datos de prueba: 1 pacientes, 0 cobros ($0.00), 0 servicios, 0 dependencias.',
            'new_values' => ['pacientes' => [99], 'cobros' => [], 'servicios' => [], 'dependencias' => []],
        ]);

        $this->artisan('seals:verify')
            ->expectsOutputToContain("Posible causa, sin confirmar: purga de datos de prueba anterior a que nombrara sus documentos sellados (audit_log #{$legacy->id}")
            ->assertExitCode(1);
    }

    /**
     * así quedó PROD el 21-oct-2026. Una purga vieja de la orden (#404) y, después, un
     * asiento con la misma acción escrito a mano por una cotización (#573). Sólo la primera
     * puede haberse llevado el documento; la alarma citaba a las dos.
     */
    public function test_un_asiento_que_no_escribio_la_orden_no_se_sugiere_como_causa(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        $legacy = AuditLog::create([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Purga de datos de prueba: 1 pacientes, 0 cobros ($0.00), 0 servicios, 0 dependencias.',
            'new_values' => ['pacientes' => [99], 'cobros' => [], 'servicios' => [], 'dependencias' => []],
        ]);
        $ajeno = AuditLog::create([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Cotización #1 de ejemplo, sin paciente ligado.',
            'new_values' => ['cotizaciones' => [1]],
        ]);

        [$exit, $out] = $this->verificarEnJson();
        $this->assertSame(1, $exit);
        $this->assertSame([$ajeno->id], $out['ignored_purges']);
        $this->assertStringContainsString(
            "documentos sellados (audit_log #{$legacy->id} del {$legacy->created_at->toDateString()}).",
            $out['breaks'][0]['detalle'],
            'sólo la purga de la orden se sugiere como causa',
        );
        $this->assertStringNotContainsString("#{$ajeno->id}", $out['breaks'][0]['detalle']);

        $this->artisan('seals:verify')
            ->expectsOutputToContain("sin considerar: asiento #{$ajeno->id} (TEST_DATA_PURGED que no escribió la orden de purga)")
            ->assertExitCode(1);
    }

    public function test_una_purga_vieja_que_no_borro_pacientes_no_se_sugiere_como_causa(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        AuditLog::create([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Purga de datos de prueba: 0 pacientes, 0 servicios, 1 dependencias.',
            'new_values' => ['pacientes' => [], 'servicios' => [], 'dependencias' => ['PRUEBA Aseguradora']],
        ]);

        [$exit, $out] = $this->verificarEnJson();
        $this->assertSame(1, $exit);
        $this->assertSame('documento_ausente', $out['breaks'][0]['tipo']);
        $this->assertSame("SurgicalNote #{$note->id} estaba sellado y ya no existe.", $out['breaks'][0]['detalle']);
    }

    /** @return array{0: int, 1: array<string, mixed>} [código de salida, salida --json] */
    private function verificarEnJson(): array
    {
        $exit = Artisan::call('seals:verify', ['--json' => true]);

        return [$exit, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
    }

    /** Purga vieja como la #404 de PROD: sin `documentos_sellados`, pero sí borró pacientes. */
    private function purgaVieja(array $extra = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Purga de datos de prueba: 1 pacientes, 0 cobros ($0.00), 0 servicios, 0 dependencias.',
            'new_values' => ['pacientes' => [99], 'cobros' => [], 'servicios' => [], 'dependencias' => []],
        ], $extra));
    }

    /**
     * 05-nov-2026: PROD reporta cada noche «documento_ausente: Interpretation #2», borrada por la
     * purga vieja #404. Una persona confirma la causa con `seals:atestiguar-retiro`: queda un
     * asiento y el verificador lo cuenta como retirado. Los sellos no se tocan.
     */
    public function test_atestiguar_el_retiro_deja_constancia_y_el_verificador_lo_acepta(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        $purga = $this->purgaVieja();
        $seal = DocumentSeal::firstOrFail();
        $selloAntes = DB::table('document_seals')->where('id', $seal->id)->first();

        $opciones = ['sello' => $seal->id, '--purga' => $purga->id, '--autorizo' => 'el responsable del producto', '--motivo' => 'Documento del beta test; la purga borró su paciente de prueba.'];

        // Sin --confirmar, es un ensayo.
        $this->artisan('seals:atestiguar-retiro', $opciones)->expectsOutputToContain('Ensayo')->assertExitCode(0);
        $this->assertSame(0, AuditLog::where('action', 'SEALED_DOCUMENT_RETIREMENT_ATTESTED')->count());
        $this->artisan('seals:verify')->assertExitCode(1);

        $this->artisan('seals:atestiguar-retiro', $opciones + ['--confirmar' => true])->assertExitCode(0);
        $log = AuditLog::where('action', 'SEALED_DOCUMENT_RETIREMENT_ATTESTED')->sole();
        $this->assertSame(SurgicalNote::class.'#'.$note->id, $log->new_values['documento']);
        $this->assertSame('el responsable del producto', $log->new_values['autorizo']);

        $this->artisan('seals:verify')
            ->expectsOutputToContain("constancia en audit_log #{$log->id}")
            ->assertExitCode(0);
        $this->assertEquals($selloAntes, DB::table('document_seals')->where('id', $seal->id)->first(), 'el sello no se toca');

        // Una segunda constancia del mismo documento se niega.
        $this->artisan('seals:atestiguar-retiro', $opciones + ['--confirmar' => true])->assertExitCode(1);
    }

    public function test_atestiguar_se_niega_si_las_condiciones_no_se_cumplen(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        $seal = DocumentSeal::firstOrFail();
        $purga = $this->purgaVieja();
        $base = ['sello' => $seal->id, '--purga' => $purga->id, '--autorizo' => 'el responsable del producto', '--motivo' => 'Documento del beta test.', '--confirmar' => true];

        // El documento todavía existe.
        $this->artisan('seals:atestiguar-retiro', $base)->expectsOutputToContain('sí existe')->assertExitCode(1);
        DB::table('surgical_notes')->where('id', $note->id)->delete();

        // Una purga que no borró pacientes no se lleva documentos en cascada.
        $sinPacientes = $this->purgaVieja(['new_values' => ['pacientes' => [], 'servicios' => [], 'dependencias' => []]]);
        $this->artisan('seals:atestiguar-retiro', ['--purga' => $sinPacientes->id] + $base)->assertExitCode(1);

        // Un asiento que no escribió la orden de purga.
        $ajeno = AuditLog::create(['action' => 'TEST_DATA_PURGED', 'description' => 'a mano', 'new_values' => ['cotizaciones' => [1]]]);
        $this->artisan('seals:atestiguar-retiro', ['--purga' => $ajeno->id] + $base)->assertExitCode(1);

        // Una purga anterior al sello no pudo llevárselo.
        $antes = $this->purgaVieja();
        DB::table('audit_log')->where('id', $antes->id)->update(['created_at' => $seal->sealed_at->copy()->subDay()]);
        $this->artisan('seals:atestiguar-retiro', ['--purga' => $antes->id] + $base)->assertExitCode(1);

        // Sin quién autoriza ni motivo.
        $this->artisan('seals:atestiguar-retiro', ['--autorizo' => '', '--motivo' => ''] + $base)->assertExitCode(1);

        // Un sello de cuando la clínica ya tenía datos reales: ninguna purga de prueba lo explica.
        Setting::set('clinic_live', true);
        DB::table('settings')->where('key', 'clinic_live')->update(['created_at' => $seal->sealed_at->copy()->subHour()]);
        $this->artisan('seals:atestiguar-retiro', $base)->expectsOutputToContain('datos reales')->assertExitCode(1);

        $this->assertSame(0, AuditLog::where('action', 'SEALED_DOCUMENT_RETIREMENT_ATTESTED')->count());
    }

    /** Un asiento de constancia escrito a mano que cita una purga cualquiera no retira nada. */
    public function test_una_constancia_que_no_cita_una_purga_vieja_no_retira(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        $ajeno = AuditLog::create(['action' => 'TEST_DATA_PURGED', 'description' => 'a mano', 'new_values' => ['cotizaciones' => [1]]]);
        AuditLog::create([
            'action' => 'SEALED_DOCUMENT_RETIREMENT_ATTESTED',
            'description' => 'a mano',
            'new_values' => ['documento' => SurgicalNote::class.'#'.$note->id, 'purga' => $ajeno->id],
        ]);

        $this->artisan('seals:verify')
            ->expectsOutputToContain("documento_ausente: SurgicalNote #{$note->id} estaba sellado y ya no existe.")
            ->assertExitCode(1);
    }

    /** Escribir a mano un asiento con `documentos_sellados` no da por retirada una nota borrada. */
    public function test_un_asiento_ajeno_no_retira_documentos_aunque_los_nombre(): void
    {
        $note = $this->pacienteConNotaSellada('Lucía');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        AuditLog::create([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Asiento escrito a mano.',
            'new_values' => ['documentos_sellados' => [SurgicalNote::class.'#'.$note->id]],
        ]);

        $this->artisan('seals:verify')
            ->expectsOutputToContain("documento_ausente: SurgicalNote #{$note->id} estaba sellado y ya no existe.")
            ->assertExitCode(1);
    }
}
