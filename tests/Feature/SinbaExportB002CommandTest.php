<?php

namespace Tests\Feature;

use App\Domain\Compliance\Sinba\SinbaB002Layout;
use App\Models\AdmissionRecord;
use App\Models\AnesthesiaRecord;
use App\Models\ClinicalNote;
use App\Models\Doctor;
use App\Models\NursingVitalSign;
use App\Models\User;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El comando `sinba:export-b002` contra BD real: un egreso presupone un ingreso, así que
 * solo salen los procedimientos con Hoja de Ingreso, y cada fila respeta el contrato de 82 campos.
 */
class SinbaExportB002CommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_exporta_solo_procedimientos_con_hoja_de_ingreso(): void
    {
        $patient = Patient::factory()->create([
            'first_name' => 'ANA',
            'paternal_last_name' => 'NUÑEZ',
            'curp' => 'PELA850720MDFRPN04',
            'civil_status' => 'Casado(a)',
            'state' => 'Chihuahua',
            'municipality' => 'Chihuahua',
        ]);
        $doctor = Doctor::factory()->create(['professional_id' => 'CED-77']);

        $conIngreso = Study::factory()->create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id]);
        AdmissionRecord::create([
            'study_id' => $conIngreso->id,
            'patient_id' => $patient->id,
            'admitted_at' => '2026-10-01 07:45:00',
        ]);
        Study::factory()->create(['patient_id' => $patient->id]); // consulta sin ingreso: no es egreso

        $out = tempnam(sys_get_temp_dir(), 'b002');
        $this->artisan('sinba:export-b002', ['--out' => $out])->assertSuccessful();

        $raw = file_get_contents($out);
        @unlink($out);

        // ISO-8859-1 como la muestra oficial: la Ñ es un solo byte 0xD1 y no hay salto final.
        $this->assertStringContainsString("NU\xD1EZ", $raw);
        $this->assertFalse(mb_check_encoding($raw, 'UTF-8'));
        $this->assertStringEndsNotWith("\n", $raw);
        $lines = explode("\n", mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1'));

        $this->assertCount(2, $lines, 'header + 1 egreso');
        $this->assertSame(implode('|', SinbaB002Layout::names()), $lines[0]);

        $row = array_combine(SinbaB002Layout::names(), explode('|', $lines[1]));
        $this->assertSame('PELA850720MDFRPN04', $row['CURPPACIENTE']);
        $this->assertSame('NUÑEZ', $row['PRIMERAPELLIDO']);
        $this->assertSame('01/10/2026', $row['FECHAINGRESO']);
        $this->assertSame('CED-77', $row['CEDULARESPONSABLE']);
        $this->assertSame('', $row['FECHAEGRESO'], 'sin discharged_at no se inventa el egreso');
        $this->assertSame('', $row['CLUES']);
        // Corte 3: claves de los catálogos oficiales DGIS (Texto 2 / Texto 3 con ceros a la izquierda).
        $this->assertSame('5', $row['ESTADOCONYUGAL']);
        $this->assertSame('08', $row['ENTIDADRESIDENCIA']);
        $this->assertSame('019', $row['MUNICIPIORESIDENCIA']);
        // Corte 4: sin nota de egreso finalizada no hay motivo, y MINISTERIOPUBLICO no se presupone.
        $this->assertSame('', $row['MOTIVOEGRESO']);
        $this->assertSame('', $row['MINISTERIOPUBLICO']);
        // Corte 5: sin peso ni talla en el expediente, el 999 que pide la guía.
        $this->assertSame('999', $row['PESO']);
        $this->assertSame('999', $row['TALLA']);
    }

    /** Corte 5: peso y talla salen de la gráfica de signos de enfermería; una toma anulada no cuenta. */
    public function test_peso_y_talla_salen_de_la_grafica_de_enfermeria(): void
    {
        $patient = Patient::factory()->create(['first_name' => 'ANA', 'paternal_last_name' => 'RIOS', 'birth_date' => '1985-07-20']);
        $study = Study::factory()->create(['patient_id' => $patient->id]);
        AdmissionRecord::create([
            'study_id' => $study->id,
            'patient_id' => $patient->id,
            'admitted_at' => '2026-10-01 07:45:00',
        ]);
        $enfermera = User::factory()->create();
        NursingVitalSign::create([
            'study_id' => $study->id, 'taken_at' => '2026-10-01 07:50:00', 'weight' => 99.5, 'height' => 1.99,
            'recorded_by' => $enfermera->id, 'voided_at' => '2026-10-01 07:55:00', 'voided_by' => $enfermera->id,
            'void_reason' => 'captura equivocada',
        ]);
        NursingVitalSign::create([
            'study_id' => $study->id, 'taken_at' => '2026-10-01 08:00:00', 'fc' => 72, 'recorded_by' => $enfermera->id,
        ]);
        NursingVitalSign::create([
            'study_id' => $study->id, 'taken_at' => '2026-10-01 08:10:00', 'weight' => 62.4, 'height' => 1.61,
            'recorded_by' => $enfermera->id,
        ]);

        $out = tempnam(sys_get_temp_dir(), 'b002');
        $this->artisan('sinba:export-b002', ['--out' => $out])->assertSuccessful();
        $lines = explode("\n", mb_convert_encoding(file_get_contents($out), 'UTF-8', 'ISO-8859-1'));
        @unlink($out);

        $this->assertCount(2, $lines);
        $row = array_combine(SinbaB002Layout::names(), explode('|', $lines[1]));
        $this->assertSame('62.400', $row['PESO']);
        $this->assertSame('161', $row['TALLA']);
    }

    /**
     * Corte 4: MOTIVOEGRESO sale de la última nota de egreso FINALIZADA. La corrección en borrador (que
     * pasa a ser la vigente) y las notas de otro tipo no cuentan.
     */
    public function test_motivo_de_egreso_sale_de_la_nota_de_egreso_finalizada(): void
    {
        $patient = Patient::factory()->create(['first_name' => 'ANA', 'paternal_last_name' => 'RIOS']);
        $study = Study::factory()->create(['patient_id' => $patient->id]);
        AdmissionRecord::create([
            'study_id' => $study->id,
            'patient_id' => $patient->id,
            'admitted_at' => '2026-10-01 07:45:00',
        ]);

        $nota = fn (string $type, array $structured, ?string $finalizedAt, ?bool $current, int $version, string $group) =>
            ClinicalNote::create([
                'patient_id' => $patient->id, 'study_id' => $study->id, 'type' => $type,
                'content' => 'texto', 'structured' => $structured, 'note_group' => $group,
                'is_current' => $current, 'version' => $version, 'finalized_at' => $finalizedAt,
            ]);
        // Grupo A: v1 finalizada con «Traslado», v2 finalizada con «Mejoría», v3 borrador vigente con «Fuga».
        $nota('egreso', ['motivo_egreso' => 'Traslado', 'estado_alta' => 'estable'], '2026-10-01 12:00:00', null, 1, 'a');
        $nota('egreso', ['motivo_egreso' => 'Alta por mejoría', 'estado_alta' => 'estable'], '2026-10-01 13:00:00', null, 2, 'a');
        $nota('egreso', ['motivo_egreso' => 'Fuga', 'estado_alta' => 'estable'], null, true, 3, 'a');
        // Otra nota finalizada, de otro tipo y más reciente: no cuenta.
        $nota('evolucion', ['motivo_egreso' => 'Defunción'], '2026-10-01 14:00:00', true, 1, 'b');

        $out = tempnam(sys_get_temp_dir(), 'b002');
        $this->artisan('sinba:export-b002', ['--out' => $out])->assertSuccessful();
        $lines = explode("\n", mb_convert_encoding(file_get_contents($out), 'UTF-8', 'ISO-8859-1'));
        @unlink($out);

        $this->assertCount(2, $lines);
        $row = array_combine(SinbaB002Layout::names(), explode('|', $lines[1]));
        $this->assertSame('2', $row['MOTIVOEGRESO']);
        $this->assertSame('-1', $row['MINISTERIOPUBLICO']);
        $this->assertSame('', $row['FECHAEGRESO'], 'la nota no trae fecha de egreso: no se inventa');
        $this->assertSame('', $row['CLUESREFERIDO']);
        $this->assertSame('', $row['FOLIOCERTIFICADODEFUNCION']);
    }

    /**
     * Corte 6: sin tomas en la gráfica de enfermería, peso y talla salen de la nota de ingreso FINALIZADA (su
     * última versión finalizada), por encima de la preanestésica; la corrección en borrador y la nota
     * preoperatoria no cuentan. La nota de egreso sigue dando MOTIVOEGRESO con la carga ampliada.
     */
    public function test_peso_y_talla_salen_de_la_nota_de_ingreso_finalizada(): void
    {
        $patient = Patient::factory()->create(['first_name' => 'ANA', 'paternal_last_name' => 'RIOS', 'birth_date' => '1985-07-20']);
        $study = Study::factory()->create(['patient_id' => $patient->id]);
        AdmissionRecord::create([
            'study_id' => $study->id,
            'patient_id' => $patient->id,
            'admitted_at' => '2026-10-01 07:45:00',
        ]);
        AnesthesiaRecord::create([
            'study_id' => $study->id,
            'pre_eval' => ['exam' => ['peso' => '80', 'talla' => '180']], 'finalized_at' => '2026-10-01 10:00:00',
        ]);

        $nota = fn (string $type, array $structured, ?string $finalizedAt, ?bool $current, int $version, string $group) =>
            ClinicalNote::create([
                'patient_id' => $patient->id, 'study_id' => $study->id, 'type' => $type,
                'content' => 'texto', 'structured' => $structured, 'note_group' => $group,
                'is_current' => $current, 'version' => $version, 'finalized_at' => $finalizedAt,
            ]);
        $nota('pre_operatoria', ['signos_vitales' => ['peso' => '55', 'talla' => '155']], '2026-10-01 07:00:00', true, 1, 'p');
        $nota('ingreso', ['signos_vitales' => ['peso' => '70', 'talla' => '1.70']], '2026-10-01 08:00:00', null, 1, 'i');
        $nota('ingreso', ['signos_vitales' => ['peso' => '71.5', 'talla' => '172']], '2026-10-01 09:00:00', null, 2, 'i');
        $nota('ingreso', ['signos_vitales' => ['peso' => '99', 'talla' => '199']], null, true, 3, 'i');
        $nota('egreso', ['motivo_egreso' => 'Alta por mejoría', 'estado_alta' => 'estable'], '2026-10-01 18:00:00', true, 1, 'e');

        $out = tempnam(sys_get_temp_dir(), 'b002');
        $this->artisan('sinba:export-b002', ['--out' => $out])->assertSuccessful();
        $lines = explode("\n", mb_convert_encoding(file_get_contents($out), 'UTF-8', 'ISO-8859-1'));
        @unlink($out);

        $this->assertCount(2, $lines);
        $row = array_combine(SinbaB002Layout::names(), explode('|', $lines[1]));
        $this->assertSame('71.500', $row['PESO']);
        $this->assertSame('172', $row['TALLA']);
        $this->assertSame('2', $row['MOTIVOEGRESO']);
    }
}
