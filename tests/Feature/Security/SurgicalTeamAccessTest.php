<?php

namespace Tests\Feature\Security;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Anesthesiologist;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\SurgicalNote;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Services\DashboardWidgetService;
use App\Support\ViewAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * EL EQUIPO QUIRÚRGICO VE SU CIRUGÍA (12-nov-2026).
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * AgendaQX escribe `studies.radiologist_id` solo al programar y solo si el cirujano ya tenía
 * cuenta. Una cirugía agendada antes de ligar la cuenta del cirujano quedó con el campo nulo,
 * y el candado «solo mis asignados» (bandeja + `StudyPolicy`) lo dejaba fuera de su propia
 * cirugía: bandeja vacía y 403 en los impresos. Los ayudantes y el anestesiólogo nunca
 * entraban por ese campo.
 *
 * decisión de producto: «todo el equipo quirúrgico». Asignado = médico responsable, o
 * cirujano / primer ayudante / segundo ayudante / anestesiólogo cuya ficha del catálogo está
 * ligada a su cuenta, leído del equipo de la cirugía (AgendaQX) o de la nota quirúrgica.
 * Definición única: `Study::scopeAssignedTo`.
 *
 * Lo que la prueba cuida, además de que el equipo entre: que nadie ajeno entre (IDOR), que
 * el candado de unidad siga mandando y que lo de antes (responsable, «ver todos») no cambie.
 * Nombres ficticios.
 */
class SurgicalTeamAccessTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private Branch $unidad;

    private Payer $payer;

    protected function setUp(): void
    {
        parent::setUp();
        ViewAccess::flush();
        $this->unidad = Branch::create(['name' => 'Unidad Equipo Qx']);
        $this->payer = Payer::create(['name' => 'Particular Equipo Qx']);
    }

    /** Cada médico con su cédula ficticia: desde el 1-dic la ficha se liga a la cuenta por cédula. */
    private function medico(?int $branchId = null): User
    {
        return User::factory()->create([
            'role' => UserRole::MEDICO,
            'active' => true,
            'branch_id' => $branchId ?? $this->unidad->id,
            'professional_id' => 'FIC'.(900000 + ++self::$seq),
        ]);
    }

    /** Ficha ligada a $cuenta (misma cédula) o sin cuenta (sin cédula). */
    private function fichaCirujano(?User $cuenta): Surgeon
    {
        return Surgeon::create([
            'name' => 'Dr. Ficticio Cirujano '.(++self::$seq),
            'branch_id' => $this->unidad->id,
            'active' => true,
            'professional_id' => $cuenta?->professional_id,
            'user_id' => $cuenta?->id,
        ]);
    }

    private function fichaAnestesia(?User $cuenta): Anesthesiologist
    {
        return Anesthesiologist::create([
            'name' => 'Dra. Ficticia Anestesia '.(++self::$seq),
            'branch_id' => $this->unidad->id,
            'active' => true,
            'professional_id' => $cuenta?->professional_id,
            'user_id' => $cuenta?->id,
        ]);
    }

    /** Procedimiento que ya pasó recepción (la bandeja no muestra AGENDADO), de hoy. */
    private function procedimiento(array $attrs = []): Study
    {
        $patient = Patient::create([
            'first_name' => 'Paciente',
            'paternal_last_name' => 'Ficticia '.(++self::$seq),
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '6250000000',
        ]);

        return Study::create(array_merge([
            'patient_id' => $patient->id,
            'branch_id' => $this->unidad->id,
            'payer_id' => $this->payer->id,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
        ], $attrs));
    }

    /** Cirugía de AgendaQX ligada al procedimiento, con el equipo dado. */
    private function cirugia(Study $study, array $equipo): Surgery
    {
        return Surgery::create(array_merge([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'branch_id' => $study->branch_id,
            'payer_id' => $study->payer_id,
            'scheduled_start' => now(),
            'scheduled_end' => now()->addHours(2),
            'status' => 'en_curso',
        ], $equipo));
    }

    /** Ids de procedimientos que la bandeja le muestra a $user (hoy, sin filtros). */
    private function bandeja(User $user): array
    {
        $ids = [];
        $this->actingAs($user)->get('/procedimientos')->assertOk()
            ->assertInertia(function ($page) use (&$ids) {
                $ids = collect($page->toArray()['props']['studies'])->pluck('id')->all();
            });

        return $ids;
    }

    private function concederVerTodos(User $user): void
    {
        UserViewOverride::create([
            'user_id' => $user->id, 'view_key' => 'scope.todos_estudios', 'capability' => 'ver', 'enabled' => true,
        ]);
        ViewAccess::flush();
    }

    // ── El equipo entra ──────────────────────────────────────────────────────────────

    public static function puestos(): array
    {
        return [
            'cirujano' => ['surgeon_id', 'cirujano'],
            'primer ayudante' => ['assistant_surgeon_id', 'primer ayudante'],
            'segundo ayudante' => ['second_assistant_surgeon_id', 'segundo ayudante'],
            'anestesiólogo' => ['anesthesiologist_id', 'anestesiólogo'],
        ];
    }

    #[DataProvider('puestos')]
    public function test_cada_miembro_del_equipo_con_cuenta_ve_la_cirugia_y_la_abre(string $columna, string $puesto): void
    {
        $medico = $this->medico();
        $ficha = $columna === 'anesthesiologist_id' ? $this->fichaAnestesia($medico) : $this->fichaCirujano($medico);
        // El caso del 12-nov: `radiologist_id` quedó nulo porque la cuenta se ligó después.
        $study = $this->procedimiento(['radiologist_id' => null]);
        $this->cirugia($study, [$columna => $ficha->id]);

        $this->assertContains($study->id, $this->bandeja($medico),
            "El {$puesto} con cuenta ligada no ve su cirugía en la bandeja de Procedimientos.");
        $this->assertTrue(Gate::forUser($medico)->allows('view', $study),
            "StudyPolicy::view le niega al {$puesto} su propia cirugía.");
        $this->assertTrue(Gate::forUser($medico)->allows('view', $study->patient),
            "PatientPolicy::view le niega al {$puesto} el expediente de su paciente.");

        $response = $this->actingAs($medico)->get("/studies/{$study->id}/print/consentimiento");
        $this->assertNotSame(403, $response->status(), "El {$puesto} recibe 403 en el impreso de su cirugía.");
    }

    public function test_el_equipo_corregido_en_la_nota_quirurgica_tambien_cuenta(): void
    {
        // AgendaQX programó a otro ayudante y la nota quirúrgica lo corrigió: quien realmente
        // ayudó en la cirugía tiene que poder documentarla.
        $ayudanteReal = $this->medico();
        $programado = $this->fichaCirujano(null);
        $real = $this->fichaCirujano($ayudanteReal);
        $study = $this->procedimiento();
        $this->cirugia($study, ['assistant_surgeon_id' => $programado->id]);
        SurgicalNote::create(['study_id' => $study->id, 'assistant_surgeon_id' => $real->id]);

        $this->assertContains($study->id, $this->bandeja($ayudanteReal));
        $this->assertTrue(Gate::forUser($ayudanteReal)->allows('view', $study));
    }

    public function test_un_procedimiento_sin_cirugia_de_agenda_entra_por_la_nota(): void
    {
        $anestesiologa = $this->medico();
        $study = $this->procedimiento();
        SurgicalNote::create(['study_id' => $study->id, 'anesthesiologist_id' => $this->fichaAnestesia($anestesiologa)->id]);

        $this->assertContains($study->id, $this->bandeja($anestesiologa));
        $this->assertTrue(Gate::forUser($anestesiologa)->allows('view', $study));
    }

    // ── Nadie ajeno entra (IDOR) ───────────────────────────────────────────────────

    public function test_medico_ajeno_al_equipo_no_ve_la_cirugia_ni_alcanza_sus_impresos(): void
    {
        $miembro = $this->medico();
        $ajeno = $this->medico();
        // Equipo completo: un miembro con cuenta y el resto con fichas SIN cuenta (`user_id`
        // nulo). Una ficha sin cuenta no debe volverse comodín para cualquiera.
        $study = $this->procedimiento();
        $this->cirugia($study, [
            'surgeon_id' => $this->fichaCirujano($miembro)->id,
            'assistant_surgeon_id' => $this->fichaCirujano(null)->id,
            'second_assistant_surgeon_id' => $this->fichaCirujano(null)->id,
            'anesthesiologist_id' => $this->fichaAnestesia(null)->id,
        ]);
        SurgicalNote::create(['study_id' => $study->id, 'surgeon_id' => $this->fichaCirujano(null)->id]);
        // El ajeno sí tiene SU ficha ligada, pero en otra cirugía.
        $otro = $this->procedimiento();
        $this->cirugia($otro, ['surgeon_id' => $this->fichaCirujano($ajeno)->id]);

        $this->assertNotContains($study->id, $this->bandeja($ajeno), 'Un médico ajeno ve una cirugía que no es suya.');
        $this->assertContains($otro->id, $this->bandeja($ajeno));
        $this->assertFalse(Gate::forUser($ajeno)->allows('view', $study));
        $this->assertFalse(Gate::forUser($ajeno)->allows('view', $study->patient));

        $this->actingAs($ajeno)->get("/studies/{$study->id}/print/consentimiento")->assertForbidden();
    }

    public function test_sin_usuario_el_scope_no_abre_nada(): void
    {
        // `where(col, null)` se vuelve `IS NULL`: sin el corte, «asignado a nadie» abriría
        // todo procedimiento sin responsable y toda cirugía con fichas sin cuenta.
        $study = $this->procedimiento(['radiologist_id' => null]);
        $this->cirugia($study, ['surgeon_id' => $this->fichaCirujano(null)->id]);

        $this->assertSame(0, Study::query()->assignedTo(null)->count());
    }

    // ── El candado de unidad sigue mandando ────────────────────────────────────────

    public function test_un_miembro_del_equipo_en_otra_unidad_no_la_ve_sin_ver_todas_las_unidades(): void
    {
        $otraUnidad = Branch::create(['name' => 'Otra Unidad Equipo Qx']);
        $cirujano = $this->medico($otraUnidad->id);
        $study = $this->procedimiento(['radiologist_id' => null]);
        $this->cirugia($study, ['surgeon_id' => $this->fichaCirujano($cirujano)->id]);

        $this->assertFalse($cirujano->seesAllBranches(), 'Precondición: el médico no ve todas las unidades.');
        $this->assertNotContains($study->id, $this->bandeja($cirujano));
        $this->assertFalse(Gate::forUser($cirujano)->allows('view', $study));
        $this->actingAs($cirujano)->get("/studies/{$study->id}/print/consentimiento")->assertForbidden();
    }

    // ── Lo de antes no cambia ──────────────────────────────────────────────────────

    public function test_el_medico_responsable_sigue_viendo_su_procedimiento(): void
    {
        $medico = $this->medico();
        $study = $this->procedimiento(['radiologist_id' => $medico->id]); // sin cirugía ni nota

        $this->assertContains($study->id, $this->bandeja($medico));
        $this->assertTrue(Gate::forUser($medico)->allows('view', $study));
        $this->assertTrue(Gate::forUser($medico)->allows('view', $study->patient));
    }

    public function test_medico_con_ver_todos_los_procedimientos_ve_todo_como_antes(): void
    {
        $medico = $this->medico();
        $ajeno = $this->procedimiento(['radiologist_id' => $this->medico()->id]);
        $sinNadie = $this->procedimiento(['radiologist_id' => null]);

        $this->assertNotContains($ajeno->id, $this->bandeja($medico), 'Precondición: sin el permiso no lo ve.');

        $this->concederVerTodos($medico);

        $this->assertTrue($medico->seesAllStudies());
        $bandeja = $this->bandeja($medico);
        $this->assertContains($ajeno->id, $bandeja);
        $this->assertContains($sinNadie->id, $bandeja);
        $this->assertTrue(Gate::forUser($medico)->allows('view', $ajeno));
    }

    public function test_el_kpi_mis_asignados_cuenta_las_cirugias_del_equipo(): void
    {
        $anestesiologo = $this->medico();
        $study = $this->procedimiento();
        $this->cirugia($study, ['anesthesiologist_id' => $this->fichaAnestesia($anestesiologo)->id]);
        $this->procedimiento(['radiologist_id' => $this->medico()->id]); // de otro: no cuenta

        $data = (new DashboardWidgetService(null, now()->toDateString(), now()->toDateString(), $anestesiologo->id))
            ->compute(['mis_asignados']);

        $this->assertSame(1, $data['mis_asignados']['value'] ?? null);
    }

    // ── Sin N+1 en la bandeja ──────────────────────────────────────────────────────

    public function test_la_bandeja_del_equipo_no_hace_una_consulta_por_procedimiento(): void
    {
        $cirujano = $this->medico();
        $ficha = $this->fichaCirujano($cirujano);
        $nueva = function () use ($ficha) {
            $study = $this->procedimiento();
            $this->cirugia($study, ['surgeon_id' => $ficha->id]);
        };

        $nueva();
        $this->bandeja($cirujano); // calienta memos (permisos, ajustes)
        $consultas = function () use ($cirujano) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->bandeja($cirujano);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $conUno = $consultas();
        foreach (range(1, 4) as $_) {
            $nueva();
        }
        $conCinco = $consultas();

        $this->assertCount(5, $this->bandeja($cirujano));
        $this->assertSame($conUno, $conCinco,
            "La bandeja pasó de {$conUno} a {$conCinco} consultas con 4 procedimientos más: hay N+1.");
    }
}
