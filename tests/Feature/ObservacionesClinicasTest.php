<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\NursingPaeNote;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgery;
use App\Models\SurgicalTray;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OBSERVACIONES DE ENFERMERÍA, RECUPERACIÓN, CEYE Y DE LA NOTA PREOPERATORIA (27-oct-2026).
 *
 * - Recuperación: «tabulación de tiempos desde una hora a cinco, cada recuadro de 30 min».
 * - Registro clínico de enfermería (n.º 28): «agregar la nota de enfermería con PAE» y
 *   «eliminar el control de líquidos» (lo ya registrado se conserva y se sigue imprimiendo).
 * - CEYE: la charola en uso dice en qué cirugía y quirófano está.
 * - Nota preoperatoria en blanco: la firma queda en la misma hoja.
 */
class ObservacionesClinicasTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('expediente_qx_enabled', true);
        $this->branch = Branch::create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    private function estudio(): Study
    {
        $p = Patient::factory()->create();

        return Study::forceCreate(['patient_id' => $p->id, 'branch_id' => $this->branch->id,
            'payer_id' => Payer::firstOrCreate(['name' => 'Particular'], ['active' => true])->id,
            'study_date' => now(), 'status' => \App\Enums\StudyStatus::EN_PROCESO]);
    }

    public function test_recuperacion_imprime_cortes_cada_30_minutos_hasta_5_horas(): void
    {
        $study = $this->estudio();
        $this->actingAs($this->admin)->put("/studies/{$study->id}/recovery", [
            'intervals' => [
                ['moment' => 'entrada', 't' => '10:00', 'spo2' => 97],
                ['moment' => '150', 't' => '12:30', 'spo2' => 99, 'fc' => 71],
            ],
        ])->assertSessionHasNoErrors();

        $html = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/ucpa")->assertOk()->getContent();
        foreach (['30 min', '1 h 30', '2 h 30', '3 h 30', '4 h 30', '5 h', 'Salida'] as $corte) {
            $this->assertStringContainsString($corte, $html, "Falta el corte {$corte}.");
        }
        $this->assertStringContainsString('12:30', $html, 'La toma de las 2 h 30 sale en su corte.');
    }

    public function test_nota_de_enfermeria_con_pae_se_anexa_se_anula_y_se_imprime(): void
    {
        $study = $this->estudio();
        $this->actingAs($this->admin)->post("/studies/{$study->id}/nursing-pae", [
            'recorded_at' => now()->format('Y-m-d\TH:i'),
            'valoracion' => 'Paciente consciente, orientada; dolor 3/10 en herida.',
            'diagnostico' => 'Dolor agudo r/c herida quirúrgica m/p EVA 3.',
            'intervenciones' => 'Analgesia indicada, posición semifowler, vigilancia de apósito.',
            'evaluacion' => 'Dolor 1/10 a los 30 min.',
        ])->assertSessionHasNoErrors();

        // Sin diagnóstico de enfermería no se acepta (las etapas obligatorias del PAE).
        $this->actingAs($this->admin)->post("/studies/{$study->id}/nursing-pae", [
            'recorded_at' => now()->format('Y-m-d\TH:i'), 'valoracion' => 'x', 'intervenciones' => 'y',
        ])->assertSessionHasErrors('diagnostico');

        $nota = NursingPaeNote::where('study_id', $study->id)->firstOrFail();
        $this->assertNotNull($nota->shift);

        $json = $this->actingAs($this->admin)->getJson("/studies/{$study->id}/nursing-chart")->assertOk()->json();
        $this->assertCount(1, $json['pae']);

        $html = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/registro-enfermeria")->assertOk()->getContent();
        $this->assertStringContainsString('Nota de enfermería (PAE)', $html);
        $this->assertStringContainsString('Dolor agudo r/c herida quirúrgica', $html);
        $this->assertStringNotContainsString('Control de líquidos (ml)', $html, 'Sin líquidos registrados, la sección ya no sale.');

        // Inmutable: se anula con motivo, no se edita.
        $this->actingAs($this->admin)->post("/nursing-chart/pae/{$nota->id}/void", ['reason' => 'Paciente equivocada'])->assertSessionHasNoErrors();
        $this->assertNotNull($nota->fresh()->voided_at);
        $this->expectException(\LogicException::class);
        $nota->fresh()->update(['valoracion' => 'otra cosa']);
    }

    public function test_el_control_de_liquidos_ya_registrado_se_sigue_imprimiendo(): void
    {
        $study = $this->estudio();
        $this->actingAs($this->admin)->post("/studies/{$study->id}/nursing-fluids", [
            'recorded_at' => now()->format('Y-m-d\TH:i'), 'direction' => 'ingreso', 'category' => 'via_oral', 'volume_ml' => 250,
        ])->assertSessionHasNoErrors();

        $html = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/registro-enfermeria")->assertOk()->getContent();
        $this->assertStringContainsString('Control de líquidos (ml)', $html);
    }

    public function test_ceye_dice_en_que_cirugia_y_quirofano_esta_la_charola(): void
    {
        $study = $this->estudio();
        $qx = OperatingRoom::create(['name' => 'QX-1', 'branch_id' => $this->branch->id, 'active' => true]);
        Surgery::forceCreate([
            'study_id' => $study->id, 'branch_id' => $this->branch->id, 'patient_id' => $study->patient_id,
            'operating_room_id' => $qx->id, 'scheduled_start' => now(), 'scheduled_end' => now()->addHours(2),
            'status' => 'en_curso', 'procedure_planned' => 'Rinoplastia',
        ]);
        $tray = SurgicalTray::create(['code' => 'CH-RINO', 'name' => 'Rinoplastia', 'status' => 'en_uso', 'active' => true]);
        DB::table('study_tray')->insert(['study_id' => $study->id, 'surgical_tray_id' => $tray->id, 'created_at' => now(), 'updated_at' => now()]);
        $libre = SurgicalTray::create(['code' => 'CH-LIBRE', 'name' => 'Libre', 'status' => 'disponible', 'active' => true]);

        $trays = collect($this->actingAs($this->admin)->get('/inventory')->assertOk()->viewData('page')['props']['trays']);

        $u = $trays->firstWhere('id', $tray->id)['ubicacion'];
        $this->assertSame('Rinoplastia', $u['procedimiento']);
        $this->assertSame('QX-1', $u['quirofano']);
        $this->assertSame($study->id, $u['folio']);
        $this->assertNull($trays->firstWhere('id', $libre->id)['ubicacion']);
    }

    public function test_la_nota_preoperatoria_en_blanco_deja_menos_renglones_si_hay_diagnosticos(): void
    {
        $study = $this->estudio();
        $renglones = fn () => substr_count(
            $this->actingAs($this->admin)->get("/studies/{$study->id}/print/notas-clinicas?type=pre_operatoria")->assertOk()->getContent(),
            'height:.8cm;'
        );
        $sinDx = $renglones();
        foreach (['CA0J.0', 'J34.2'] as $i => $cie) {
            DB::table('study_diagnoses')->insert(['study_id' => $study->id, 'cie_code' => $cie, 'cie_title' => 'Dx '.$i,
                'kind' => 'preoperatorio', 'is_primary' => $i === 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertLessThanOrEqual(11, $sinDx, 'Con 16 renglones la firma se iba sola a otra hoja.');
        $this->assertSame($sinDx - 2, $renglones(), 'Cada diagnóstico listado ocupa un renglón.');
    }
}
