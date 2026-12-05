<?php

namespace Tests\Feature\Security;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\CsvCell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Inyección de fórmulas en los CSV que exporta el sistema (revisión 2026-11-25, traída de
 * Ángeles y comprobada aquí).
 *
 * Los dos CSV de la clínica (Reportes, con sus once tipos, y el histórico de pacientes) escribían
 * tal cual lo que alguien tecleó: nombres de paciente (también los del pre-registro público del
 * portal, que solo pide `string|max:100`), motivos, teléfonos y correos. Una celda que empieza
 * con `=`, `+`, `-`, `@`, tabulador o salto de línea la hoja de cálculo la toma como fórmula al
 * abrir el archivo. Ahora lleva un apóstrofo delante; los números quedan intactos.
 *
 * Datos ficticios; las «fórmulas» son cadenas de prueba sin efecto.
 */
class CsvFormulaInjectionTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $payer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por proceso: con RefreshDatabase la BD se revierte pero
        // el cache no (ver PatientHistorySegmentationTest).
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->branch = Branch::create(['name' => 'Unidad ficticia']);
        $this->payer = Payer::create(['name' => 'Pagador ficticio', 'active' => true]);
        $this->admin = User::forceCreate([
            'name' => 'Administración ficticia',
            'email' => 'csv-admin@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    private function procedimiento(Patient $p): Study
    {
        return Study::create([
            'patient_id' => $p->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id,
            'doctor_id' => null,
            'study_date' => now()->setTime(10, 0),
            'status' => StudyStatus::ENTREGADO->value,
        ]);
    }

    /** @return list<string> todas las celdas del CSV, ya sin BOM */
    private function celdas(string $csv): array
    {
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $h = fopen('php://memory', 'r+');
        fwrite($h, $csv);
        rewind($h);
        $celdas = [];
        while (($fila = fgetcsv($h, null, ',', '"', '\\')) !== false) {
            foreach ($fila as $c) {
                $celdas[] = (string) $c;
            }
        }
        fclose($h);

        return $celdas;
    }

    /** Ninguna celda debe empezar (tras espacios) con un disparador de fórmula. */
    private function assertSinFormulas(array $celdas): void
    {
        foreach ($celdas as $c) {
            $this->assertDoesNotMatchRegularExpression('/^[ \x{00A0}]*[=+@\t\r\n]/u', $c, "celda que la hoja tomaría como fórmula: {$c}");
            if (! is_numeric($c)) {
                $this->assertDoesNotMatchRegularExpression('/^[ \x{00A0}]*-/u', $c, "celda que la hoja tomaría como fórmula: {$c}");
            }
        }
    }

    public function test_la_celda_segura_neutraliza_formulas_y_respeta_numeros(): void
    {
        $this->assertSame("'=1+1", CsvCell::safe('=1+1'));
        $this->assertSame("'+52 dato", CsvCell::safe('+52 dato'));
        $this->assertSame("'-x", CsvCell::safe('-x'));
        $this->assertSame("'@SUMA(A1)", CsvCell::safe('@SUMA(A1)'));
        $this->assertSame("'\tx", CsvCell::safe("\tx"));
        $this->assertSame("'\r=x", CsvCell::safe("\r=x"));
        $this->assertSame("'\n=x", CsvCell::safe("\n=x"));
        // Detrás de espacios o de un espacio duro también: la hoja los ignora al evaluar.
        $this->assertSame("'  =1+1", CsvCell::safe('  =1+1'));
        $this->assertSame("'\u{00A0}=1+1", CsvCell::safe("\u{00A0}=1+1"));
        // Un UTF-8 inválido no puede servir para colarse (la regex no usa /u).
        $this->assertSame("'=1+1\xFF", CsvCell::safe("=1+1\xFF"));

        // Números y texto normal, intactos.
        $this->assertSame('-150.00', CsvCell::safe('-150.00'));
        $this->assertSame('+526141234567', CsvCell::safe('+526141234567'));
        $this->assertSame(42, CsvCell::safe(42));
        $this->assertSame(-3.5, CsvCell::safe(-3.5));
        $this->assertNull(CsvCell::safe(null));
        $this->assertSame('', CsvCell::safe(''));
        $this->assertSame('¡Hola! María', CsvCell::safe('¡Hola! María'));
        $this->assertSame('—', CsvCell::safe('—'));
        $this->assertSame('2026-11-25', CsvCell::safe('2026-11-25'));
        $this->assertSame(['a', "'=b", 3], CsvCell::row(['a', '=b', 3]));
    }

    public function test_el_csv_de_reportes_no_deja_formulas(): void
    {
        $p = Patient::create([
            'first_name' => '=HIPERVINCULO("https://ejemplo.test")',
            'paternal_last_name' => '@Ficticia',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '-6141234567x',
            'referred_by' => '+Referente ficticio',
        ]);
        $this->procedimiento($p)->forceFill(['placeholder_reason' => "\t=motivo"])->save();

        $csv = $this->actingAs($this->admin)->get('/reports/export?'.http_build_query([
            'tipo' => 'sinmedico',
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ]))->assertOk()->streamedContent();

        $celdas = $this->celdas($csv);
        $this->assertNotEmpty(array_filter($celdas, fn ($c) => str_contains($c, 'HIPERVINCULO')), 'la paciente viene en el CSV');
        $this->assertNotEmpty(array_filter($celdas, fn ($c) => str_contains($c, 'Referente ficticio')), 'el referente viene en el CSV');
        $this->assertSinFormulas($celdas);
    }

    public function test_el_csv_del_historico_de_pacientes_tampoco_deja_formulas(): void
    {
        // El CSV compone «Paterno Materno, Nombre»: la fórmula va en el apellido paterno.
        $p = Patient::create([
            'first_name' => 'Ficticia',
            'paternal_last_name' => '+SUMA(1;1)',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141234567',
            'email' => '=correo@ejemplo.test',
        ]);
        $this->procedimiento($p);

        $csv = $this->actingAs($this->admin)->get('/patients/history-export')->assertOk()->streamedContent();

        $celdas = $this->celdas($csv);
        $this->assertNotEmpty(array_filter($celdas, fn ($c) => str_contains($c, 'SUMA(1;1)')), 'la paciente viene en el CSV');
        $this->assertNotEmpty(array_filter($celdas, fn ($c) => str_contains($c, 'correo@ejemplo.test')), 'el correo viene en el CSV');
        $this->assertSinFormulas($celdas);
    }
}
