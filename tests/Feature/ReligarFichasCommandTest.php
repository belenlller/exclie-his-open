<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `his:religar-fichas`: pone al día las fichas que quedaron ligadas a otra cuenta antes del
 * arreglo del 1-dic-2026 y el médico responsable de sus procedimientos.
 *
 * El estado heredado se arma con inserciones directas (`DB::table`): con el modelo ya no se puede
 * ligar una ficha a una cuenta de otra cédula, que es justo lo que hay que corregir. Datos
 * ficticios.
 */
class ReligarFichasCommandTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private Branch $branch;

    private Payer $payer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->payer = Payer::factory()->create(['name' => 'Particular']);
    }

    private function cuenta(UserRole $rol, ?string $cedula, bool $activa = true): User
    {
        return User::factory()->create([
            'name' => 'Persona Ficticia '.(++self::$seq),
            'role' => $rol, 'professional_id' => $cedula, 'active' => $activa, 'branch_id' => $this->branch->id,
        ]);
    }

    /** Ficha como quedó antes del arreglo, sin pasar por la regla del modelo. */
    private function fichaHeredada(string $tabla, ?string $cedula, ?int $userId): int
    {
        return DB::table($tabla)->insertGetId([
            'name' => 'Ficha Ficticia '.(++self::$seq), 'professional_id' => $cedula, 'user_id' => $userId,
            'branch_id' => $this->branch->id, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function procedimiento(?int $responsable, array $equipo): Study
    {
        $patient = Patient::factory()->create();
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => now(), 'status' => StudyStatus::EN_PROCESO, 'radiologist_id' => $responsable,
        ]);
        Surgery::create(array_merge([
            'study_id' => $study->id, 'patient_id' => $patient->id, 'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id, 'scheduled_start' => now(), 'scheduled_end' => now()->addHours(2),
            'status' => 'por_confirmar',
        ], $equipo));

        return $study;
    }

    /**
     * El caso del 29-nov y sus vecinos:
     *  · F1: cirujano ligado a un administrador (sin cédula); su médico tiene cuenta → se religa.
     *  · F4: cirujano sin cuenta; existe una cuenta con su cédula → se liga.
     *  · F2: sin cédula; F3: anestesióloga con dos cuentas con su cédula; F6: ligado a una cuenta
     *    sin cédula y nadie tiene la suya → solo se reportan.
     *  · F5: ligado a la cuenta con su cédula → no se toca.
     */
    private function escenario(): array
    {
        $admin = $this->cuenta(UserRole::ADMIN, null);
        $medico = $this->cuenta(UserRole::MEDICO, '5550001');
        $otroMedico = $this->cuenta(UserRole::MEDICO, '5550009');
        $medicoF4 = $this->cuenta(UserRole::MEDICO, '7770002');
        $dup1 = $this->cuenta(UserRole::MEDICO, 'DUP1');
        $dup2 = $this->cuenta(UserRole::MEDICO, 'dup 1');
        $bien = $this->cuenta(UserRole::MEDICO, 'OK1');
        $sinCedula = $this->cuenta(UserRole::MEDICO, null);

        $f1 = $this->fichaHeredada('surgeons', '555 0001', $admin->id);
        $f2 = $this->fichaHeredada('surgeons', null, null);
        $f3 = $this->fichaHeredada('anesthesiologists', 'DUP1', null);
        $f4 = $this->fichaHeredada('surgeons', '7770002', null);
        $f5 = $this->fichaHeredada('surgeons', 'OK1', $bien->id);
        $f6 = $this->fichaHeredada('surgeons', '8880003', $sinCedula->id);

        $s1 = $this->procedimiento($admin->id, ['surgeon_id' => $f1]);           // cambia
        $s2 = $this->procedimiento(null, ['surgeon_id' => $f1]);                 // cambia
        $s3 = $this->procedimiento($otroMedico->id, ['surgeon_id' => $f1]);      // asignado por otra vía: no
        $s4 = $this->procedimiento($admin->id, ['assistant_surgeon_id' => $f1]); // F1 es ayudante: no
        $s5 = $this->procedimiento(null, ['surgeon_id' => $f4]);                 // cambia
        $s6 = $this->procedimiento(null, ['surgeon_id' => $f2]);                 // ficha sin correspondencia: no

        return compact('admin', 'medico', 'otroMedico', 'medicoF4', 'dup1', 'dup2', 'bien', 'sinCedula',
            'f1', 'f2', 'f3', 'f4', 'f5', 'f6', 's1', 's2', 's3', 's4', 's5', 's6');
    }

    private function corre(bool $deVerdad = false): array
    {
        $codigo = Artisan::call('his:religar-fichas', $deVerdad ? ['--de-verdad' => true] : []);

        return [$codigo, Artisan::output()];
    }

    public function test_el_simulacro_imprime_el_plan_sin_nombres_y_no_escribe(): void
    {
        $e = $this->escenario();
        $asientos = AuditLog::count();

        [$codigo, $salida] = $this->corre();

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString("cirujano #{$e['f1']}: cuenta #{$e['admin']->id} → cuenta #{$e['medico']->id} · 2 procedimiento(s)", $salida);
        $this->assertStringContainsString("cirujano #{$e['f4']}: sin cuenta → cuenta #{$e['medicoF4']->id} · 1 procedimiento(s)", $salida);
        $this->assertStringContainsString("procedimiento #{$e['s1']->id}: cuenta #{$e['admin']->id} → cuenta #{$e['medico']->id}", $salida);
        $this->assertStringContainsString("procedimiento #{$e['s2']->id}: sin cuenta → cuenta #{$e['medico']->id}", $salida);
        $this->assertStringContainsString('Sin correspondencia única (solo se reporta; no se desliga ni se toca): 3', $salida);
        $this->assertStringContainsString("anestesiólogo #{$e['f3']}", $salida);
        $this->assertStringContainsString('2 cuentas activas con su cédula', $salida);
        $this->assertStringContainsString("cirujano #{$e['f6']} (cuenta #{$e['sinCedula']->id})", $salida);
        $this->assertStringContainsString('SIMULACRO', $salida);
        $this->assertStringNotContainsString('Ficticia', $salida, 'El simulacro no imprime nombres de personas.');

        // Nada escrito.
        $this->assertSame($e['admin']->id, (int) DB::table('surgeons')->where('id', $e['f1'])->value('user_id'));
        $this->assertNull(DB::table('surgeons')->where('id', $e['f4'])->value('user_id'));
        $this->assertSame($e['admin']->id, $e['s1']->fresh()->radiologist_id);
        $this->assertNull($e['s2']->fresh()->radiologist_id);
        $this->assertSame($asientos, AuditLog::count());
    }

    public function test_de_verdad_religa_corrige_solo_lo_debido_deja_bitacora_y_es_idempotente(): void
    {
        $e = $this->escenario();

        [$codigo, $salida] = $this->corre(true);
        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('Hecho: 2 fichas ligadas y 3 procedimientos', $salida);

        // (a) Fichas.
        $this->assertSame($e['medico']->id, Surgeon::find($e['f1'])->user_id);
        $this->assertSame($e['medicoF4']->id, Surgeon::find($e['f4'])->user_id);
        $this->assertNull(Surgeon::find($e['f2'])->user_id);
        $this->assertNull(Anesthesiologist::find($e['f3'])->user_id, 'Con dos cuentas no se adivina.');
        $this->assertSame($e['bien']->id, Surgeon::find($e['f5'])->user_id);
        $this->assertSame($e['sinCedula']->id, Surgeon::find($e['f6'])->user_id, 'Sin correspondencia única no se desliga.');

        // (b) Procedimientos.
        $this->assertSame($e['medico']->id, $e['s1']->fresh()->radiologist_id);
        $this->assertSame($e['medico']->id, $e['s2']->fresh()->radiologist_id);
        $this->assertSame($e['otroMedico']->id, $e['s3']->fresh()->radiologist_id, 'Lo asignado por otra vía no se toca.');
        $this->assertSame($e['admin']->id, $e['s4']->fresh()->radiologist_id, 'Solo cuenta el cirujano, no el ayudante.');
        $this->assertSame($e['medicoF4']->id, $e['s5']->fresh()->radiologist_id);
        $this->assertNull($e['s6']->fresh()->radiologist_id);

        // Bitácora: una por ficha y una por procedimiento.
        $liga = AuditLog::where('action', 'STAFF_ACCOUNT_LINK')->where('model_id', $e['f1'])->sole();
        $this->assertSame(['user_id' => $e['admin']->id], $liga->old_values);
        $this->assertSame($e['medico']->id, $liga->new_values['user_id']);
        $this->assertStringContainsString('his:religar-fichas', $liga->description);
        $this->assertSame(2, AuditLog::where('action', 'STAFF_ACCOUNT_LINK')->count());
        $procs = AuditLog::where('action', 'STUDY_RESPONSIBLE_RELINKED')->get();
        $this->assertEqualsCanonicalizing([$e['s1']->id, $e['s2']->id, $e['s5']->id], $procs->pluck('study_id')->all());
        $this->assertSame(['radiologist_id' => $e['admin']->id], $procs->firstWhere('study_id', $e['s1']->id)->old_values);

        // Idempotente.
        $asientos = AuditLog::count();
        [$codigo, $salida] = $this->corre(true);
        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('Nada que cambiar.', $salida);
        $this->assertSame($asientos, AuditLog::count());
    }

    public function test_tambien_corrige_los_procedimientos_de_una_ficha_que_la_regla_ligo_antes(): void
    {
        // La cirugía se programó cuando la ficha no tenía cuenta; la cuenta del médico llegó
        // después y el modelo ligó la ficha (con asiento en la bitácora).
        $f7 = $this->fichaHeredada('surgeons', '6660004', null);
        $s7 = $this->procedimiento(null, ['surgeon_id' => $f7]);
        $cuenta = $this->cuenta(UserRole::MEDICO, '6660004');
        $this->assertSame($cuenta->id, Surgeon::find($f7)->user_id);

        [, $salida] = $this->corre();
        $this->assertStringContainsString("procedimiento #{$s7->id}: sin cuenta → cuenta #{$cuenta->id}", $salida);

        $this->corre(true);
        $this->assertSame($cuenta->id, $s7->fresh()->radiologist_id);
    }
}
