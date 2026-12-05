<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REPROGRAMAR UNA CIRUGÍA = MOVERLA, NO SÓLO MARCARLA (26-oct-2026).
 *
 * Antes «reprogramar» sólo cambiaba el estatus y la cirugía se quedaba en su fecha vieja; para
 * moverla había que cancelarla y programar otra, con un procedimiento huérfano de por medio.
 * Ahora se mueve la misma cirugía con las mismas reglas que al programar.
 */
class ReprogramarCirugiaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private OperatingRoom $q1;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->q1 = OperatingRoom::create(['name' => 'Q1', 'branch_id' => $this->branch->id, 'active' => true]);
    }

    private function programar(string $inicio, string $fin, array $extra = []): Surgery
    {
        $this->actingAs($this->admin)->post('/agenda-qx/surgeries', array_merge([
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => $this->branch->id,
            'study_type_id' => StudyType::factory()->create(['is_qx' => true])->id,
            'payer_id' => Payer::factory()->create(['name' => 'Público en General'])->id,
            'operating_room_id' => $this->q1->id,
            'scheduled_start' => $inicio,
            'scheduled_end' => $fin,
        ], $extra))->assertSessionHasNoErrors();

        return Surgery::latest('id')->firstOrFail();
    }

    public function test_reprogramar_mueve_la_misma_cirugia_y_su_procedimiento(): void
    {
        $s = $this->programar('2026-11-03 08:00', '2026-11-03 10:00');
        $s->update(['status' => 'confirmada', 'confirmed_at' => now(), 'fasting_confirmed' => true, 'financial_ok' => true]);

        $this->actingAs($this->admin)->put("/agenda-qx/surgeries/{$s->id}/reprogramar", [
            'scheduled_start' => '2026-11-05 12:00', 'scheduled_end' => '2026-11-05 14:00',
            'operating_room_id' => $this->q1->id, 'motivo' => 'La paciente pidió otro día',
        ])->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame('2026-11-05 12:00', $s->scheduled_start->format('Y-m-d H:i'));
        $this->assertSame(120, $s->estimated_minutes);
        $this->assertSame('2026-11-05', $s->study->study_date->format('Y-m-d'), 'El procedimiento ligado se mueve con ella.');
        $this->assertSame('por_confirmar', $s->status, 'Lo confirmado era para otra fecha.');
        $this->assertNull($s->confirmed_at);
        $this->assertFalse((bool) $s->fasting_confirmed);
        $this->assertTrue((bool) $s->financial_ok, 'La cuenta no cambió.');
        $this->assertSame(1, Surgery::count(), 'No se crea otra cirugía.');

        $log = AuditLog::where('action', 'SURGERY_RESCHEDULED')->firstOrFail();
        $this->assertStringContainsString('03/11/2026 08:00', $log->description);
        $this->assertStringContainsString('05/11/2026 12:00', $log->description);
        $this->assertStringContainsString('La paciente pidió otro día', $log->description);
    }

    public function test_no_se_reprograma_encima_de_otra_cirugia_del_mismo_quirofano(): void
    {
        $this->programar('2026-11-05 12:00', '2026-11-05 14:00');
        $s = $this->programar('2026-11-03 08:00', '2026-11-03 10:00');

        $this->actingAs($this->admin)->put("/agenda-qx/surgeries/{$s->id}/reprogramar", [
            'scheduled_start' => '2026-11-05 13:00', 'scheduled_end' => '2026-11-05 15:00',
            'operating_room_id' => $this->q1->id, 'motivo' => 'Cambio de fecha',
        ])->assertSessionHasErrors('operating_room_id');

        $this->assertSame('2026-11-03 08:00', $s->fresh()->scheduled_start->format('Y-m-d H:i'));
    }

    public function test_moverla_dentro_de_su_propio_horario_no_choca_consigo_misma(): void
    {
        $cirujano = Surgeon::create(['name' => 'Dr. Prueba', 'branch_id' => $this->branch->id, 'active' => true]);
        $s = $this->programar('2026-11-03 08:00', '2026-11-03 10:00', ['surgeon_id' => $cirujano->id]);

        $this->actingAs($this->admin)->put("/agenda-qx/surgeries/{$s->id}/reprogramar", [
            'scheduled_start' => '2026-11-03 09:00', 'scheduled_end' => '2026-11-03 11:00',
            'operating_room_id' => $this->q1->id, 'motivo' => 'Se recorre una hora',
        ])->assertSessionHasNoErrors();
    }

    public function test_el_motivo_es_obligatorio_y_una_cirugia_terminada_no_se_mueve(): void
    {
        $s = $this->programar('2026-11-03 08:00', '2026-11-03 10:00');

        $this->actingAs($this->admin)->put("/agenda-qx/surgeries/{$s->id}/reprogramar", [
            'scheduled_start' => '2026-11-04 08:00', 'scheduled_end' => '2026-11-04 10:00', 'operating_room_id' => $this->q1->id,
        ])->assertSessionHasErrors('motivo');

        $s->update(['status' => 'finalizada']);
        $this->actingAs($this->admin)->put("/agenda-qx/surgeries/{$s->id}/reprogramar", [
            'scheduled_start' => '2026-11-04 08:00', 'scheduled_end' => '2026-11-04 10:00',
            'operating_room_id' => $this->q1->id, 'motivo' => 'Intento tardío',
        ])->assertStatus(422);
    }

    public function test_quien_solo_ve_la_agenda_no_reprograma(): void
    {
        $s = $this->programar('2026-11-03 08:00', '2026-11-03 10:00');
        // Un puesto que VE la agenda pero no tiene «editar» (la capacidad que exige mover citas).
        $perfil = \App\Models\AccessProfile::create(['name' => 'Sólo consulta', 'slug' => 'solo-consulta']);
        $perfil->capabilities()->create(['view_key' => 'menu.agenda_qx', 'capability' => 'ver', 'enabled' => true]);
        $usuario = User::factory()->create(['role' => UserRole::RECEPCION, 'access_profile_id' => $perfil->id]);
        \App\Support\ViewAccess::flush();

        $r = $this->actingAs($usuario)->put("/agenda-qx/surgeries/{$s->id}/reprogramar", [
            'scheduled_start' => '2026-11-04 08:00', 'scheduled_end' => '2026-11-04 10:00',
            'operating_room_id' => $this->q1->id, 'motivo' => 'Sin permiso',
        ]);

        $this->assertContains($r->status(), [302, 403]);
        $this->assertSame('2026-11-03 08:00', $s->fresh()->scheduled_start->format('Y-m-d H:i'));
        $this->assertSame(0, AuditLog::where('action', 'SURGERY_RESCHEDULED')->count());
    }

    public function test_la_agenda_sabe_que_servicios_tienen_precio_para_cada_dependencia(): void
    {
        $publico = Payer::factory()->create(['name' => 'Público en General']);
        $conPrecio = StudyType::factory()->create(['is_qx' => true, 'active' => true]);
        $sinPrecio = StudyType::factory()->create(['is_qx' => true, 'active' => true]);
        \App\Models\PriceList::create(['study_type_id' => $conPrecio->id, 'payer_id' => $publico->id, 'price' => 45000]);

        $this->actingAs($this->admin)->get('/agenda-qx')->assertInertia(fn ($p) => $p
            ->where("preciosPorServicio.{$conPrecio->id}", [$publico->id])
            ->missing("preciosPorServicio.{$sinPrecio->id}"));
    }
}
