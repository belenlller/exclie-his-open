<?php

namespace Tests\Unit;

use App\Domain\Compliance\Sinba\SinbaB002Exporter;
use App\Domain\Compliance\Sinba\SinbaB002Layout;
use App\Domain\Compliance\Sinba\SinbaDgisCatalogs;
use App\Models\AdmissionRecord;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/**
 * M-005 corte 3: ESTADOCONYUGAL (17), ENTIDADRESIDENCIA (26) y MUNICIPIORESIDENCIA (27) con la
 * CATALOG_KEY de los catálogos OFICIALES de la DGIS (gobi.salud.gob.mx), nunca con dato inventado.
 *
 * Datos de paciente ficticios. Sin BD: modelos en memoria.
 *
 * Las pruebas que LEEN los xlsx (ZipArchive + XMLReader) corren en un proceso aparte: con PHP 8.5.12 de
 * Homebrew, después de leerlos, la suite completa bajo `php artisan test` (impresora de Collision) moría
 * con SIGSEGV en `Exception::getTraceAsString` (`zend_trace_to_string`, NULL+0x88) aunque cada prueba
 * pasara; con `vendor/bin/phpunit` directo, no. Aisladas, el estado que deja la lectura muere con su
 * proceso. Producción nunca lee los xlsx: carga el archivo generado.
 */
class SinbaDgisCatalogsTest extends TestCase
{
    private SinbaDgisCatalogs $dgis;

    private SinbaB002Exporter $exporter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dgis = new SinbaDgisCatalogs;
        $this->exporter = new SinbaB002Exporter($this->dgis);
    }

    // --- Evidencia: el dato sale de los xlsx oficiales y de nada más ------------------------------------

    public function test_los_xlsx_de_evidencia_son_los_descargados_de_la_dgis(): void
    {
        foreach (SinbaDgisCatalogs::SOURCES as $src) {
            $path = base_path(SinbaDgisCatalogs::EVIDENCE_DIR.'/'.$src['file']);
            $this->assertFileExists($path);
            $this->assertSame($src['sha256'], hash_file('sha256', $path), $src['file']);
            $this->assertSame($src['bytes'], filesize($path), $src['file']);
            $this->assertStringStartsWith('https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/', $src['url']);
        }
    }

    public function test_el_dato_generado_declara_los_sha256_y_las_filas_de_la_evidencia(): void
    {
        $generated = file_get_contents(base_path(SinbaDgisCatalogs::DATA_FILE));
        foreach (SinbaDgisCatalogs::SOURCES as $src) {
            $this->assertStringContainsString("{$src['file']}  sha256 {$src['sha256']}  ({$src['rows']} filas)", $generated);
        }
        $data = SinbaDgisCatalogs::load();
        $this->assertCount(SinbaDgisCatalogs::SOURCES['ESTADO_CONYUGAL']['rows'], $data['estado_conyugal']);
        $this->assertCount(SinbaDgisCatalogs::SOURCES['ENTIDAD_FEDERATIVA']['rows'], $data['entidades']);
        $this->assertSame(SinbaDgisCatalogs::SOURCES['MUNICIPIOS']['rows'], array_sum(array_map('count', $data['municipios'])));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_el_dato_generado_se_reconstruye_identico_desde_los_xlsx(): void
    {
        $built = SinbaDgisCatalogs::build(base_path(SinbaDgisCatalogs::EVIDENCE_DIR));

        // Mismo contenido que carga el exportador, byte a byte en su forma exportada.
        $this->assertSame(SinbaDgisCatalogs::export($built), file_get_contents(base_path(SinbaDgisCatalogs::DATA_FILE)));
        $this->assertEquals($built, SinbaDgisCatalogs::load());

        // Conteos de filas útiles de cada xlsx.
        $this->assertCount(9, $built['estado_conyugal']);
        $this->assertCount(35, $built['entidades']);            // 00, 01..32, 88, 99
        $this->assertSame(2478, array_sum(array_map('count', $built['municipios'])));
        $this->assertCount(32, $built['municipios']);           // municipios solo de las 32 entidades
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_el_comando_check_confirma_que_el_dato_coincide(): void
    {
        $this->artisan('sinba:catalogos-dgis', ['--check' => true])->assertSuccessful();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_el_catalogo_conyugal_confirma_los_fallbacks_del_diccionario(): void
    {
        $built = SinbaDgisCatalogs::build(base_path(SinbaDgisCatalogs::EVIDENCE_DIR));
        $this->assertSame('NO ESPECIFICADO', $built['estado_conyugal'][0]);
        $this->assertSame('NO APLICA', $built['estado_conyugal'][8]);
        $this->assertSame(['CHIHUAHUA', 'CH'], $built['entidades']['08']);
        $this->assertSame('JUÁREZ', $built['municipios']['08']['037']);
    }

    // --- Estado conyugal (var 17) ----------------------------------------------------------------------

    public function test_las_5_opciones_de_his_empatan_con_la_etiqueta_oficial(): void
    {
        $esperado = [
            'Soltero(a)' => ['1', 'SOLTERO(A)'],
            'Casado(a)' => ['5', 'CASADO(A)'],
            'Divorciado(a)' => ['3', 'DIVORCIADO(A)'],
            'Viudo(a)' => ['2', 'VIUDO(A)'],
            'Unión Libre' => ['4', 'UNION LIBRE'],
        ];
        foreach ($esperado as $texto => [$clave, $etiqueta]) {
            $this->assertSame($clave, $this->dgis->civilStatusKey($texto), $texto);
            $this->assertSame($etiqueta, $this->dgis->civilStatusLabel($clave));
            $this->assertSame($clave, $this->exporter->civilStatusCode($texto, 40));
        }

        // Variantes que también captura HIS (portal y agenda).
        $this->assertSame('4', $this->dgis->civilStatusKey('Unión libre'));
        $this->assertSame('1', $this->dgis->civilStatusKey('Soltero/a'));
        $this->assertSame('5', $this->dgis->civilStatusKey('casada'));
    }

    public function test_estado_conyugal_sigue_los_fallbacks_de_la_guia(): void
    {
        // Menor de 10 años → 8 NO APLICA, aunque traiga el «Soltero(a)» por omisión del formulario.
        $this->assertSame('8', $this->exporter->civilStatusCode('Soltero(a)', 9));
        $this->assertSame('1', $this->exporter->civilStatusCode('Soltero(a)', 10));
        // Vacío o no reconocido → 0 NO ESPECIFICADO (la guía no da otro valor para "se desconoce").
        $this->assertSame('0', $this->exporter->civilStatusCode(null, 40));
        $this->assertSame('0', $this->exporter->civilStatusCode('  ', 40));
        $this->assertSame('0', $this->exporter->civilStatusCode('Comprometida', 40));
        // Los centinelas del catálogo no se asignan por nombre.
        $this->assertNull($this->dgis->civilStatusKey('SE IGNORA'));
        $this->assertNull($this->dgis->civilStatusKey('NO APLICA'));
        // Sin fecha de nacimiento no se aplica la regla de edad.
        $this->assertSame('5', $this->exporter->civilStatusCode('Casado(a)', null));
    }

    // --- Entidad (var 26) ------------------------------------------------------------------------------

    public function test_entidad_con_y_sin_acentos_y_sinonimos(): void
    {
        $casos = [
            'CHIHUAHUA' => '08', 'Chihuahua' => '08', ' chihuahua ' => '08', 'Chih.' => '08',
            'Nuevo León' => '19', 'NUEVO LEON' => '19',
            'Querétaro' => '22', 'QUERETARO' => '22',
            'San Luis Potosí' => '24',
            'Ciudad de México' => '09', 'CIUDAD DE MEXICO' => '09', 'CDMX' => '09', 'Distrito Federal' => '09', 'D.F.' => '09',
            'Estado de México' => '15', 'MÉXICO' => '15', 'Edo. de México' => '15', 'Edomex' => '15',
            'Coahuila' => '05', 'Coahuila de Zaragoza' => '05',
            'Michoacán' => '16', 'Veracruz' => '30',
        ];
        foreach ($casos as $texto => $clave) {
            $this->assertSame($clave, $this->dgis->stateKey($texto), $texto);
        }
        // Texto 2, con cero a la izquierda.
        $this->assertMatchesRegularExpression('/^\d{2}$/', $this->dgis->stateKey('Aguascalientes'));
        $this->assertSame('01', $this->dgis->stateKey('Aguascalientes'));
    }

    public function test_entidad_sin_empate_no_se_adivina(): void
    {
        $this->assertNull($this->dgis->stateKey('Texas'));
        $this->assertNull($this->dgis->stateKey('Chihuahua, Chih.'));
        $this->assertNull($this->dgis->stateKey(''));
        // Los centinelas del catálogo no se asignan por nombre.
        $this->assertNull($this->dgis->stateKey('SE IGNORA'));
        $this->assertNull($this->dgis->stateKey('NO ESPECIFICADO'));
        $this->assertNull($this->dgis->stateKey('NO APLICA'));
    }

    // --- Municipio (var 27) ----------------------------------------------------------------------------

    public function test_municipio_dentro_de_la_entidad_resuelta(): void
    {
        $this->assertSame('019', $this->dgis->municipalityKey('08', 'Chihuahua'));
        $this->assertSame('037', $this->dgis->municipalityKey('08', 'Juárez'));
        $this->assertSame('037', $this->dgis->municipalityKey('08', 'Cd. Juárez'));
        $this->assertSame('037', $this->dgis->municipalityKey('08', 'Ciudad Juarez'));
        $this->assertSame('020', $this->dgis->municipalityKey('08', 'CHINIPAS'));
        $this->assertSame('022', $this->dgis->municipalityKey('08', 'Dr. Belisario Domínguez'));
        // La relación es por EFE_KEY: el mismo nombre en otra entidad da otra clave.
        $guerreroCoahuila = $this->dgis->municipalityKey('05', 'Guerrero');
        $this->assertNotNull($guerreroCoahuila);
        $this->assertSame('GUERRERO', $this->dgis->municipalityName('05', $guerreroCoahuila));
        $this->assertSame('031', $this->dgis->municipalityKey('08', 'Guerrero'));
        $this->assertNotSame('031', $guerreroCoahuila);
        // El prefijo «Alcaldía» de la Ciudad de México se ignora.
        $this->assertSame('014', $this->dgis->municipalityKey('09', 'Alcaldía Benito Juárez'));
    }

    public function test_municipio_ambiguo_o_sin_empate_es_null(): void
    {
        // En el catálogo oficial, Oaxaca (20) tiene dos municipios SAN JUAN MIXTEPEC (208 y 209).
        $this->assertNull($this->dgis->municipalityKey('20', 'San Juan Mixtepec'));
        $this->assertNull($this->dgis->municipalityKey('20', 'San Pedro Mixtepec'));
        // Sin empate.
        $this->assertNull($this->dgis->municipalityKey('08', 'Springfield'));
        // Existe, pero no en esa entidad (Juárez de Chihuahua no es municipio de Aguascalientes).
        $this->assertNull($this->dgis->municipalityKey('01', 'Ciudad Juárez'));
    }

    public function test_residencia_aplica_los_fallbacks_de_la_guia(): void
    {
        $this->assertSame(['08', '019'], $this->exporter->residenceCodes('CHIHUAHUA', 'CHIHUAHUA'));
        $this->assertSame(['08', '037'], $this->exporter->residenceCodes('Chihuahua', 'Cd. Juárez'));
        // Estado no descrito → 00 NO ESPECIFICADO y municipio 999 NO ESPECIFICADO.
        $this->assertSame(['00', '999'], $this->exporter->residenceCodes('', 'Juárez'));
        $this->assertSame(['00', '999'], $this->exporter->residenceCodes(null, null));
        // Estado resuelto, municipio no descrito → 999.
        $this->assertSame(['08', '999'], $this->exporter->residenceCodes('Chihuahua', ''));
        // Municipio ambiguo o sin empate → vacío (no se adivina).
        $this->assertSame(['20', ''], $this->exporter->residenceCodes('Oaxaca', 'San Juan Mixtepec'));
        $this->assertSame(['08', ''], $this->exporter->residenceCodes('Chihuahua', 'Springfield'));
        // Estado con texto que no empata → ambas vacías (99/00/88 serían una suposición).
        $this->assertSame(['', ''], $this->exporter->residenceCodes('Texas', 'Houston'));
    }

    // --- Fila completa del exportador ------------------------------------------------------------------

    public function test_fila_del_exportador_con_las_tres_columnas_llenas(): void
    {
        $patient = new Patient([
            'first_name' => 'PACIENTE',
            'paternal_last_name' => 'PRUEBA',
            'maternal_last_name' => 'FICTICIA',
            'birth_date' => '1985-07-20',
            'curp' => 'PEPF850720MCHRRC09',
            'civil_status' => 'Unión Libre',
            'state' => 'Chihuahua',
            'municipality' => 'Cd. Juárez',
        ]);
        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('doctor', new Doctor(['professional_id' => 'CED-1']));
        $study->setRelation('diagnoses', new Collection);
        $study->setRelation('admissionRecord', new AdmissionRecord(['admitted_at' => '2026-10-01 07:45:00']));

        $line = $this->exporter->serializeRow($this->exporter->mapStudy($study));
        $fields = explode('|', $line);
        $this->assertCount(82, $fields);
        $row = array_combine(SinbaB002Layout::names(), $fields);

        $this->assertSame('4', $row['ESTADOCONYUGAL']);
        $this->assertSame('08', $row['ENTIDADRESIDENCIA']);
        $this->assertSame('037', $row['MUNICIPIORESIDENCIA']);
        // Posiciones del layout oficial: 17, 26 y 27 (1-based).
        $this->assertSame('4', $fields[16]);
        $this->assertSame('08', $fields[25]);
        $this->assertSame('037', $fields[26]);
        // PAISRESIDENCIA (25) sigue FALTA: no se infiere aquí.
        $this->assertSame('', $row['PAISRESIDENCIA']);
    }

    public function test_menor_de_10_anios_a_la_fecha_de_ingreso_sale_no_aplica(): void
    {
        $patient = new Patient([
            'birth_date' => '2017-10-02',
            'civil_status' => 'Soltero(a)', // valor por omisión del formulario
            'state' => 'CHIHUAHUA',
            'municipality' => 'CHIHUAHUA',
        ]);
        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);
        $study->setRelation('admissionRecord', new AdmissionRecord(['admitted_at' => '2027-10-01 08:00:00']));

        // Un día antes de cumplir 10 años.
        $this->assertSame('8', $this->exporter->mapStudy($study)['ESTADOCONYUGAL']);
    }
}
