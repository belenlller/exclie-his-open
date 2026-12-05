<?php

namespace Tests\Unit;

use App\Domain\Compliance\Sinba\SinbaB002Exporter;
use App\Domain\Compliance\Sinba\SinbaB002Layout;
use App\Domain\Compliance\Sinba\SinbaSeulInvalidWords;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyDiagnosis;
use App\Models\AdmissionRecord;
use App\Models\AnesthesiaRecord;
use App\Models\NursingRecord;
use App\Models\NursingVitalSign;
use App\Models\ClinicalNote;
use App\Models\Doctor;
use App\Models\Surgeon;
use App\Models\Surgery;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Motor del exportador SINBA GIIS-B002-05-09 (primer corte de código).
 *
 * Blinda la capa de FORMATO — independiente de las 3 decisiones de esquema pendientes del responsable del producto.
 * Sin BD: usa modelos en memoria (relaciones seteadas con setRelation) para probar el mapeo y los
 * transforms puros. El contrato clave: siempre 82 campos, columnas FALTA vacías (sin dato inventado).
 */
class SinbaB002ExporterTest extends TestCase
{
    private SinbaB002Exporter $exporter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exporter = new SinbaB002Exporter;
    }

    public function test_el_layout_tiene_exactamente_82_columnas(): void
    {
        $this->assertSame(82, SinbaB002Layout::count());
        $this->assertCount(82, SinbaB002Layout::names());
        // El header emitido también trae 82 campos pipe-delimited.
        $this->assertCount(82, explode('|', $this->exporter->header()));
    }

    public function test_serialize_row_siempre_emite_82_campos_incluso_vacio(): void
    {
        $line = $this->exporter->serializeRow([]);
        $this->assertCount(82, explode('|', $line));
        // Fila vacía: 81 pipes, ningún dato.
        $this->assertSame(81, substr_count($line, '|'));
    }

    public function test_serialize_row_rechaza_columna_desconocida(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->exporter->serializeRow(['NO_EXISTE' => 'x']);
    }

    public function test_serialize_row_respeta_el_orden_del_layout(): void
    {
        $line = $this->exporter->serializeRow([
            'NOMBRE' => 'JUAN',
            'CEDULARESPONSABLE' => '12345',
        ]);
        $fields = explode('|', $line);
        // NOMBRE es la columna 4 (índice 3); CEDULARESPONSABLE la 82 (índice 81).
        $this->assertSame('JUAN', $fields[3]);
        $this->assertSame('12345', $fields[81]);
        $this->assertSame('', $fields[0]); // CLUES (FALTA) vacío
    }

    public function test_sanitize_name_vacia_placeholders_anonimos(): void
    {
        $this->assertSame('', $this->exporter->sanitizeName('DESCONOCIDO'));
        $this->assertSame('', $this->exporter->sanitizeName('  sin nombre '));
        $this->assertSame('', $this->exporter->sanitizeName('XXX'));
        // Un nombre real se conserva tal cual.
        $this->assertSame('María', $this->exporter->sanitizeName('María'));
    }

    public function test_sanitize_especifique_aplica_catalogo_oficial_seul(): void
    {
        // Un valor que repite una opción ya catalogada se invalida (se emite vacío).
        $this->assertSame('', $this->exporter->sanitizeEspecifique('ESPECIFIQUEPROCEDENCIA', 'CONSULTA EXTERNA'));
        // Sin acentos ni mayúsculas: SEUL compara normalizado.
        $this->assertSame('', $this->exporter->sanitizeEspecifique('ESPECIFIQUEPROCEDENCIA', 'consulta  externa'));
        $this->assertSame('', $this->exporter->sanitizeEspecifique('OTROMETODO', 'Hormonal Oral'));
        // Un valor genuinamente "otro" (no catalogado) se conserva.
        $this->assertSame('Traslado externo privado', $this->exporter->sanitizeEspecifique('ESPECIFIQUEPROCEDENCIA', 'Traslado externo privado'));
        // Una columna que NO es de especifique no filtra por catálogo.
        $this->assertSame('CONSULTA EXTERNA', $this->exporter->sanitizeEspecifique('NOMBRE', 'CONSULTA EXTERNA'));
    }

    public function test_catalogo_seul_solo_cubre_campos_especifique_de_b002(): void
    {
        // Contrato: solo las 2 columnas de especifique de B002 mapean a un campo del catálogo.
        $this->assertSame('especifiqueProcedencia', SinbaSeulInvalidWords::fieldForColumn('ESPECIFIQUEPROCEDENCIA'));
        $this->assertSame('otroMetodo', SinbaSeulInvalidWords::fieldForColumn('OTROMETODO'));
        $this->assertNull(SinbaSeulInvalidWords::fieldForColumn('CURPPACIENTE'));
        // El catálogo transcrito trae exactamente los 2 grupos de la sección Egresos del PDF.
        $this->assertSame(['especifiqueProcedencia', 'otroMetodo'], array_keys(SinbaSeulInvalidWords::BY_FIELD));
        // Un campo desconocido nunca invalida.
        $this->assertFalse(SinbaSeulInvalidWords::isInvalid('campoInexistente', 'CONSULTA'));
    }

    public function test_formato_de_fecha_dd_mm_aaaa(): void
    {
        $this->assertSame('05/03/1990', $this->exporter->formatDate('1990-03-05'));
        $this->assertSame('', $this->exporter->formatDate(null));
        $this->assertSame('', $this->exporter->formatDate(''));
    }

    public function test_derivaciones_desde_curp(): void
    {
        // CURP de ejemplo: posición 11 = 'M' (mujer), posiciones 12-13 = 'DF'.
        $curp = 'GOMC900305MDFRNL08';
        $this->assertSame('2', $this->exporter->curpSex($curp)); // M -> 2 (mujer)
        $this->assertSame('DF', $this->exporter->curpStateLetters($curp));
        // Hombre: posición 11 = 'H' -> 1.
        $this->assertSame('1', $this->exporter->curpSex('GOMC900305HDFRNL08'));
    }

    public function test_map_study_llena_solo_columnas_existe_y_deja_falta_vacio(): void
    {
        $patient = new Patient([
            'first_name' => 'ANA',
            'paternal_last_name' => 'PEREZ',
            'maternal_last_name' => 'LOPEZ',
            'birth_date' => '1985-07-20',
            'curp' => 'PELA850720MDFRPN04',
        ]);

        $doctor = new Doctor(['professional_id' => 'CED-99887']);

        $primary = new StudyDiagnosis(['cie_title' => 'Neumonia', 'is_primary' => true]);
        $secondary = new StudyDiagnosis(['cie_title' => 'Otra', 'is_primary' => false]);

        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('doctor', $doctor);
        $study->setRelation('diagnoses', new Collection([$secondary, $primary]));

        $values = $this->exporter->mapStudy($study);

        // Columnas EXISTE llenas con dato real.
        $this->assertSame('ANA', $values['NOMBRE']);
        $this->assertSame('PEREZ', $values['PRIMERAPELLIDO']);
        $this->assertSame('LOPEZ', $values['SEGUNDOAPELLIDO']);
        $this->assertSame('20/07/1985', $values['FECHANACIMIENTO']);
        $this->assertSame('PELA850720MDFRPN04', $values['CURPPACIENTE']);
        $this->assertSame('Neumonia', $values['DESCRIPCIONAFECCIONPRINCIPAL']);
        $this->assertSame('CED-99887', $values['CEDULARESPONSABLE']);
        // Derivadas de CURP.
        $this->assertSame('2', $values['SEXOCURP']);
        $this->assertSame('DF', $values['ENTIDADNACIMIENTO']);

        // Una columna FALTA nunca se rellena.
        $this->assertArrayNotHasKey('CLUES', $values);

        // La fila serializada mantiene el contrato de 82 campos.
        $this->assertCount(82, explode('|', $this->exporter->serializeRow($values)));
    }

    /**
     * Corte auditoría PARCIAL (2026-07-23): las 15 columnas marcadas PARCIAL en el layout se auditaron
     * contra el diccionario y TODAS siguen sin ser exportables (exigen CATALOG_KEY / estructura / episodio
     * que HIS aún no captura). Este test blinda esa clasificación honesta: `mapStudy` no llena ninguna
     * PARCIAL y la fila serializada las emite VACÍAS. Si alguien intenta cablear una PARCIAL con dato de
     * texto libre sin pasar por catálogo, este test truena y obliga a documentar la reclasificación.
     */
    public function test_columnas_parcial_se_emiten_vacias_hasta_tener_catalogo(): void
    {
        $patient = new Patient([
            'first_name' => 'ANA',
            'paternal_last_name' => 'PEREZ',
            'maternal_last_name' => 'LOPEZ',
            'birth_date' => '1985-07-20',
            'curp' => 'PELA850720MDFRPN04',
            // Datos que en HIS existen como texto libre pero NO son catálogo B002:
            'gender' => 'Otro',
            'civil_status' => 'Casada',
            'state' => 'CHIHUAHUA',
            'municipality' => 'JUAREZ',
        ]);

        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('doctor', new Doctor(['professional_id' => 'CED-1', 'name' => 'DR JUAN PEREZ']));
        $study->setRelation('diagnoses', new Collection);

        $values = $this->exporter->mapStudy($study);
        $coverage = SinbaB002Layout::coverage();
        $fields = explode('|', $this->exporter->serializeRow($values));
        $names = SinbaB002Layout::names();

        $parcial = array_keys(array_filter($coverage, static fn ($s) => $s === SinbaB002Layout::PARCIAL));
        // El layout debe tener exactamente 11 PARCIAL: las 15 del RIS de origen menos FECHAINGRESO, que en HIS
        // es EXISTE (Hoja de Ingreso), y menos ESTADOCONYUGAL/ENTIDADRESIDENCIA/MUNICIPIORESIDENCIA, que
        // el corte 3 (catálogos DGIS) volvió DERIVABLE. Contrato de cobertura del corte.
        $this->assertCount(11, $parcial);
        foreach (['ESTADOCONYUGAL', 'ENTIDADRESIDENCIA', 'MUNICIPIORESIDENCIA'] as $corte3) {
            $this->assertSame(SinbaB002Layout::DERIVABLE, $coverage[$corte3]);
        }
        $this->assertSame(SinbaB002Layout::EXISTE, $coverage['FECHAINGRESO']);

        foreach ($parcial as $name) {
            // mapStudy nunca llena una PARCIAL con dato de texto libre.
            $this->assertArrayNotHasKey($name, $values, "PARCIAL {$name} no debe llenarse en mapStudy");
            // Y la posición correspondiente en la fila serializada sale vacía.
            $pos = array_search($name, $names, true);
            $this->assertSame('', $fields[$pos], "PARCIAL {$name} debe emitirse vacía");
        }
    }

    public function test_map_study_sin_paciente_no_revienta(): void
    {
        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);

        $values = $this->exporter->mapStudy($study);
        $this->assertSame(82, count(explode('|', $this->exporter->serializeRow($values))));
    }

    public function test_columnas_no_aplica_se_emiten_con_su_valor_del_diccionario(): void
    {
        // Regla del 100% de variables: las N-A NO van vacías, van con su sentinela no-aplica.
        // Cada valor es la regla "en caso contrario, se debe registrar el valor X" del DICCIONARIO
        // OFICIAL (GIIS-B002-05-09.pdf), no una inferencia de la muestra; los IDs citados son los del
        // PDF. En el alcance de HIS el antecedente nunca se cumple → siempre aplica ese "en caso
        // contrario". La muestra DFSSA (EGR-DFSSA-2605.txt:3-5) coincide y corrobora.
        $na = $this->exporter->naDefaults();

        // Terapia intensiva/intermedia (IDs 38-41): "en caso contrario, 0" — HIS sin esos servicios.
        $this->assertSame('0', $na['TERAPIAINTENSIVADIAS']);
        $this->assertSame('0', $na['TERAPIAINTENSIVAHORAS']);
        $this->assertSame('0', $na['TERAPIAINTERMEDIADIAS']);
        $this->assertSame('0', $na['TERAPIAINTERMEDIAHORAS']);
        // Bloque obstétrico: aplica solo con código CIE de embarazo/parto; "en caso contrario" el
        // diccionario fija el sentinela por variable (ID entre paréntesis).
        $this->assertSame('-1', $na['EXTRACCIONEXPULSION']);       // ID 73: "en caso contrario, -1"
        $this->assertSame('88', $na['EDADGESTACIONAL']);           // ID 74: "en caso contrario, 88 (NO APLICA)"
        $this->assertSame('-1', $na['TIPOATENCIONOBSTETRICA']);    // ID 75: "en caso contrario, -1"
        $this->assertSame('-1', $na['TIPOPARTO']);                 // ID 76: "en caso contrario, -1"
        $this->assertSame('-1', $na['TIPOPROCABORTO']);            // ID 77: "en caso contrario, -1"
        $this->assertSame('-1', $na['PRODUCTOEMBARAZO']);          // ID 78: "en caso contrario, -1"
        $this->assertSame('0', $na['TOTALPRODUCTOS']);             // ID 79: "en caso contrario, 0"
        $this->assertSame('-1', $na['PLANIFICACIONFAMILIAR']);     // ID 80: "en caso contrario, -1"
        // Campos de texto libre: su no-aplica es vacío (regla explícita del diccionario).
        $this->assertSame('', $na['OTROMETODO']);                  // ID 81: "en caso contrario, se debe dejar vacío"
        $this->assertSame('', $na['PRODUCTOS']);                   // Sección producto: "no aplica → campo vacío (||)"
    }

    public function test_na_defaults_coincide_exactamente_con_las_columnas_no_aplica_del_layout(): void
    {
        // Contrato: toda columna N-A del layout tiene default, y ningún default apunta a otra cosa.
        $naLayout = array_keys(array_filter(
            SinbaB002Layout::coverage(),
            static fn (string $status) => $status === SinbaB002Layout::NO_APLICA
        ));
        sort($naLayout);

        $naDefaults = array_keys($this->exporter->naDefaults());
        sort($naDefaults);

        $this->assertSame($naLayout, $naDefaults);
        $this->assertCount(14, $naDefaults); // 4 terapia + 10 obstétricas
    }

    public function test_dato_real_sobreescribe_el_sentinela_no_aplica(): void
    {
        // Si algún día se captura un valor real de una columna N-A (p. ej. OTB en var 72), el mapeo
        // manda: el default no debe pisar el dato. Aquí lo probamos por serialización directa.
        $line = $this->exporter->serializeRow(array_merge(
            $this->exporter->naDefaults(),
            ['PLANIFICACIONFAMILIAR' => '3']
        ));
        $fields = explode('|', $line);
        // PLANIFICACIONFAMILIAR es la columna 72 (índice 71).
        $this->assertSame('3', $fields[71]);
        // Y una N-A no sobreescrita conserva su sentinela (TERAPIAINTENSIVADIAS = col 38, índice 37).
        $this->assertSame('0', $fields[37]);
    }

    public function test_map_study_emite_los_sentinelas_no_aplica_en_toda_fila(): void
    {
        // Incluso una fila sin paciente ni diagnóstico debe traer los N-A poblados (100% de variables).
        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);

        $values = $this->exporter->mapStudy($study);
        $this->assertSame('0', $values['TERAPIAINTENSIVADIAS']);
        $this->assertSame('88', $values['EDADGESTACIONAL']);
        $this->assertSame('-1', $values['PLANIFICACIONFAMILIAR']);
    }

    public function test_numero_servicios_adicional_se_deriva_a_cero(): void
    {
        // Derivación honesta con respaldo del diccionario (var 35: valores 0/1/2, "en caso contrario 0").
        // HIS no tiene módulo de servicios adicionales (var 36 en estado FALTA) → conteo = 0.
        $this->assertSame('0', $this->exporter->derivedDefaults()['NUMEROSERVICIOSADICIONAL']);

        // Se emite en toda fila, incluso sin paciente, y es DERIVABLE en el layout (no N-A ni FALTA).
        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);
        $values = $this->exporter->mapStudy($study);
        $this->assertSame('0', $values['NUMEROSERVICIOSADICIONAL']);
        $this->assertSame(
            SinbaB002Layout::DERIVABLE,
            SinbaB002Layout::coverage()['NUMEROSERVICIOSADICIONAL']
        );
    }

    public function test_mujer_fertil_no_se_fabrica(): void
    {
        // Honestidad de cumplimiento: MUJERFERTIL es clínica (embarazo/puerperio), NO derivable de
        // sexo+edad. Se reclasificó a FALTA y el exportador NUNCA la rellena (ni N-A ni derivado).
        $this->assertSame(SinbaB002Layout::FALTA, SinbaB002Layout::coverage()['MUJERFERTIL']);
        $this->assertArrayNotHasKey('MUJERFERTIL', $this->exporter->naDefaults());
        $this->assertArrayNotHasKey('MUJERFERTIL', $this->exporter->derivedDefaults());

        // Incluso con una paciente mujer en edad fértil (CURP posición 11 = 'M'), sale vacía.
        $patient = new Patient([
            'first_name' => 'ANA',
            'birth_date' => '1990-05-10',
            'curp' => 'PELA900510MDFRPN04',
        ]);
        $study = new Study;
        $study->setRelation('patient', $patient);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);
        $values = $this->exporter->mapStudy($study);

        $this->assertSame('2', $values['SEXOCURP']); // sí la reconoce como mujer...
        $this->assertArrayNotHasKey('MUJERFERTIL', $values); // ...pero NO afirma su estado obstétrico.
    }

    public function test_paisorigen_se_deriva_del_pais_de_la_curp_del_paciente(): void
    {
        // Var 8 PAISORIGEN = país de nacimiento del PACIENTE (dict ID 8). Derivable de la CURP:
        // estado mexicano en pos. 12-13 → 142 (MÉXICO); NE / inválida / ausente → 248 (NO ESPECIFICADO,
        // fallback explícito del diccionario). Reclasificada FALTA → DERIVABLE.
        $this->assertSame(SinbaB002Layout::DERIVABLE, SinbaB002Layout::coverage()['PAISORIGEN']);

        // Transform puro: solo un estado mexicano confirma México.
        $this->assertSame('142', $this->exporter->curpCountry('PELA850720MDFRPN04')); // DF -> México
        $this->assertSame('142', $this->exporter->curpCountry('XXXX000101HNTXXX00')); // NT (Nayarit)
        $this->assertSame('248', $this->exporter->curpCountry('XEXX010101HNEXXXA4')); // NE -> extranjero
        $this->assertSame('248', $this->exporter->curpCountry('XXXX000101H99XXX00')); // código no-estado

        // Base default: toda fila trae PAISORIGEN, y sin CURP es el 248 honesto (no un valor vacío).
        $this->assertSame('248', $this->exporter->derivedDefaults()['PAISORIGEN']);

        // Paciente con CURP mexicana → 142.
        $mx = new Study;
        $mx->setRelation('patient', new Patient(['curp' => 'PELA850720MDFRPN04']));
        $mx->setRelation('doctor', null);
        $mx->setRelation('diagnoses', new Collection);
        $this->assertSame('142', $this->exporter->mapStudy($mx)['PAISORIGEN']);

        // Paciente extranjero (CURP NE) → 248, sin afirmar un país concreto.
        $ne = new Study;
        $ne->setRelation('patient', new Patient(['curp' => 'XEXX010101HNEXXXA4']));
        $ne->setRelation('doctor', null);
        $ne->setRelation('diagnoses', new Collection);
        $this->assertSame('248', $this->exporter->mapStudy($ne)['PAISORIGEN']);

        // Sin paciente → conserva el default 248 (variable obligatoria, 100% de columnas).
        $sinPac = new Study;
        $sinPac->setRelation('patient', null);
        $sinPac->setRelation('doctor', null);
        $sinPac->setRelation('diagnoses', new Collection);
        $this->assertSame('248', $this->exporter->mapStudy($sinPac)['PAISORIGEN']);

        // PAISNACIMIENTO (var 77, del PRESTADOR) NO se confunde con PAISORIGEN: sigue FALTA y vacía.
        $this->assertSame(SinbaB002Layout::FALTA, SinbaB002Layout::coverage()['PAISNACIMIENTO']);
        $this->assertArrayNotHasKey('PAISNACIMIENTO', $this->exporter->mapStudy($mx));
    }

    public function test_derived_defaults_no_pisan_las_no_aplica(): void
    {
        // Contrato: N-A y derivados fijos son conjuntos de columnas disjuntos (no compiten por la misma).
        $overlap = array_intersect_key($this->exporter->naDefaults(), $this->exporter->derivedDefaults());
        $this->assertSame([], $overlap);
    }

    /**
     * HIS sí tiene el episodio de ingreso (el RIS de origen no): FECHAINGRESO sale de la Hoja de Ingreso en
     * dd/mm/aaaa. Sin hoja, la columna se emite vacía — nunca se toma la fecha del procedimiento.
     */
    public function test_fecha_ingreso_sale_de_la_hoja_de_ingreso(): void
    {
        $study = new Study(['study_date' => '2026-10-02 09:00:00']);
        $study->setRelation('patient', null);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);
        $study->setRelation('admissionRecord', new AdmissionRecord(['admitted_at' => '2026-10-01 18:30:00']));

        $this->assertSame('01/10/2026', $this->exporter->mapStudy($study)['FECHAINGRESO']);

        $sinHoja = new Study(['study_date' => '2026-10-02 09:00:00']);
        $sinHoja->setRelation('patient', null);
        $sinHoja->setRelation('doctor', null);
        $sinHoja->setRelation('diagnoses', new Collection);
        $sinHoja->setRelation('admissionRecord', null);

        $values = $this->exporter->mapStudy($sinHoja);
        $this->assertArrayNotHasKey('FECHAINGRESO', $values);
        $pos = array_search('FECHAINGRESO', SinbaB002Layout::names(), true);
        $this->assertSame('', explode('|', $this->exporter->serializeRow($values))[$pos]);
    }

    /**
     * La cédula del responsable es la del médico TRATANTE: el cirujano de la agenda manda sobre el
     * médico del estudio (que puede ser solo quien refiere —). Sin cirugía, la del médico.
     */
    public function test_cedula_responsable_es_la_del_medico_tratante(): void
    {
        $surgery = new Surgery;
        $surgery->setRelation('surgeon', new Surgeon(['name' => 'DRA CIRUJANA', 'professional_id' => 'CED-QX-1']));

        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('diagnoses', new Collection);
        $study->setRelation('admissionRecord', null);
        $study->setRelation('doctor', new Doctor(['name' => 'DR QUE REFIERE', 'professional_id' => 'CED-REF-9']));
        $study->setRelation('surgery', $surgery);

        $this->assertSame('CED-QX-1', $this->exporter->mapStudy($study)['CEDULARESPONSABLE']);

        $study->setRelation('surgery', null);
        $this->assertSame('CED-REF-9', $this->exporter->mapStudy($study)['CEDULARESPONSABLE']);
    }

    public function test_el_documento_sale_en_iso_8859_1_como_la_muestra_oficial(): void
    {
        $doc = $this->exporter->document(['NOMBRE|PRIMERAPELLIDO', 'MARÍA|NÚÑEZ']);

        // Muestra EGR-DFSSA-2605.txt: Ñ = 0xD1, LF sin CR, sin salto final.
        $this->assertSame("NOMBRE|PRIMERAPELLIDO\nMAR\xCDA|N\xDA\xD1EZ", $doc);
        $this->assertFalse(mb_check_encoding($doc, 'UTF-8'), 'no debe seguir en UTF-8');
    }

    public function test_latin1_compone_acentos_descompuestos_y_no_inventa_letras(): void
    {
        // e + U+0301 (texto pegado desde macOS) debe llegar como é, no como "e?".
        $this->assertSame("JOS\xC9", $this->exporter->toLatin1("JOSE\u{0301}"));
        // Puntuación tipográfica → ASCII; emoji fuera (un "?" sería un dato falso).
        $this->assertSame("A-B 'C' \"D\"...", $this->exporter->toLatin1("A\u{2014}B \u{2018}C\u{2019} \u{201C}D\u{201D}\u{2026}\u{1F600}"));
        $this->assertStringNotContainsString('?', $this->exporter->toLatin1("ANA \u{1F600} \u{4E2D}"));
    }

    public function test_respaldo_sin_intl_compone_las_letras_del_espanol(): void
    {
        // La imagen de PROD no trae intl: este es el camino que corre allá.
        $this->assertSame('NÚÑEZ PEÑA JOSÉ GÜERO', $this->exporter->composeSpanishMarks(
            "NU\u{0301}N\u{0303}EZ PEN\u{0303}A JOSE\u{0301} GU\u{0308}ERO"
        ));
    }
    /**
     * Corte 4: correspondencia explícita del motivo de egreso de la nota (texto libre + estado de alta) a
     * la clave de la guía (ID 45). Sin empate, con dos motivos, negado o contradictorio → vacía.
     */
    public function test_motivo_de_egreso_por_correspondencia_explicita(): void
    {
        $casos = [
            ['Mejoría', 'estable', '2'],
            ['Alta por mejoría sin complicaciones', 'estable', '2'],
            ["mejori\u{0301}a", null, '2'],              // acento descompuesto (texto pegado desde macOS)
            ['ALTA VOLUNTARIA', null, '3'],
            ['Por voluntad propia', 'estable', '3'],
            ['Traslado a otro hospital', 'delicado', '4'],
            ['Curación', '', '1'],
            ['Fuga', null, '6'],
            ['otro', 'estable', '7'],
            ['', 'defuncion', '5'],
            ['Defunción', 'defuncion', '5'],
            ['Falleció', null, '5'],
            ['Defunción', 'estable', ''],                  // contradicción con el estado de alta
            ['Mejoría', 'defuncion', ''],                  // contradicción con el estado de alta
            ['Sin mejoría', 'grave', ''],                  // motivo negado
            ['No hubo mejoría', 'grave', ''],              // negación separada del motivo
            ['Sin complicaciones, alta por mejoría', 'estable', ''], // «sin» antes: conservador, vacía
            ['Mejoría. No requiere traslado', 'estable', ''], // «no» antes de «traslado»: vacía
            ['Mejoría, se traslada', 'estable', ''],       // dos motivos
            ['Domicilio', 'estable', ''],                  // sin palabra reconocible
            ['', 'estable', ''],
            [null, null, ''],
        ];
        foreach ($casos as [$motivo, $estado, $esperado]) {
            $this->assertSame($esperado, $this->exporter->dischargeReasonCode($motivo, $estado),
                sprintf('motivo «%s», estado «%s»', $motivo ?? 'null', $estado ?? 'null'));
        }
    }

    /** Corte 4: MINISTERIOPUBLICO (ID 67) es -1 si el motivo es conocido y no es defunción. */
    public function test_ministerio_publico_depende_del_motivo_de_egreso(): void
    {
        $this->assertSame('-1', $this->exporter->publicProsecutorCode('2'));
        $this->assertSame('-1', $this->exporter->publicProsecutorCode('4'));
        $this->assertSame('', $this->exporter->publicProsecutorCode('5')); // 1/2: HIS no lo captura
        $this->assertSame('', $this->exporter->publicProsecutorCode(''));
    }

    /** Corte 4: la nota que cuenta es la de egreso FINALIZADA más reciente; sin ella, las dos vacías. */
    public function test_map_study_toma_la_ultima_nota_de_egreso_finalizada(): void
    {
        $nota = fn (string $type, string $motivo, ?string $finalizedAt, int $id) => tap(new ClinicalNote([
            'type' => $type, 'structured' => ['motivo_egreso' => $motivo, 'estado_alta' => 'estable'],
            'finalized_at' => $finalizedAt,
        ]), fn ($n) => $n->id = $id);

        $study = new Study;
        $study->setRelation('patient', null);
        $study->setRelation('doctor', null);
        $study->setRelation('diagnoses', new Collection);
        $study->setRelation('clinicalNotes', new Collection([
            $nota('egreso', 'Traslado', '2026-10-01 12:00:00', 1),
            $nota('egreso', 'Mejoría', '2026-10-01 13:00:00', 2),
            $nota('egreso', 'Fuga', null, 3),                        // borrador de corrección
            $nota('evolucion', 'Defunción', '2026-10-01 14:00:00', 4), // otro tipo
        ]));

        $values = $this->exporter->mapStudy($study);
        $this->assertSame('2', $values['MOTIVOEGRESO']);
        $this->assertSame('-1', $values['MINISTERIOPUBLICO']);

        $sinNota = new Study;
        $sinNota->setRelation('patient', null);
        $sinNota->setRelation('doctor', null);
        $sinNota->setRelation('diagnoses', new Collection);
        $sinNota->setRelation('clinicalNotes', new Collection([$nota('egreso', 'Mejoría', null, 5)]));
        $values = $this->exporter->mapStudy($sinNota);
        $this->assertArrayNotHasKey('MOTIVOEGRESO', $values);
        $this->assertArrayNotHasKey('MINISTERIOPUBLICO', $values);
        $fields = array_combine(SinbaB002Layout::names(), explode('|', $this->exporter->serializeRow($values)));
        $this->assertSame('', $fields['MOTIVOEGRESO']);
        $this->assertSame('', $fields['MINISTERIOPUBLICO']);
    }

    /** Contrato de cobertura tras el corte 5: 8 EXISTE, 16 DERIVABLE, 11 PARCIAL, 33 FALTA, 14 N-A. */
    public function test_cobertura_del_corte_5(): void
    {
        $conteo = array_count_values(SinbaB002Layout::coverage());
        $this->assertSame(8, $conteo[SinbaB002Layout::EXISTE]);
        $this->assertSame(16, $conteo[SinbaB002Layout::DERIVABLE]);
        $this->assertSame(11, $conteo[SinbaB002Layout::PARCIAL]);
        $this->assertSame(33, $conteo[SinbaB002Layout::FALTA]);
        $this->assertSame(14, $conteo[SinbaB002Layout::NO_APLICA]);
        $this->assertSame(SinbaB002Layout::DERIVABLE, SinbaB002Layout::coverage()['MOTIVOEGRESO']);
        $this->assertSame(SinbaB002Layout::DERIVABLE, SinbaB002Layout::coverage()['MINISTERIOPUBLICO']);
        $this->assertSame(SinbaB002Layout::DERIVABLE, SinbaB002Layout::coverage()['PESO']);
        $this->assertSame(SinbaB002Layout::DERIVABLE, SinbaB002Layout::coverage()['TALLA']);
        $this->assertSame(SinbaB002Layout::PARCIAL, SinbaB002Layout::coverage()['FECHAEGRESO']);
    }

    /** Corte 5: PESO (guía ID 13) — kg con tres decimales, rango por edad, vacía si está mal, 999 sin dato. */
    public function test_peso_por_la_regla_de_la_guia(): void
    {
        $adulta = ['1985-07-20', '2026-10-01 07:45:00'];

        $this->assertSame('62.500', $this->exporter->weightCode([[62.5, 'kg']], ...$adulta));
        $this->assertSame('85.495', $this->exporter->weightCode([['85,495', 'kg']], ...$adulta));
        $this->assertSame('70.000', $this->exporter->weightCode([['70 kg', 'kg']], ...$adulta));
        $this->assertSame('70.000', $this->exporter->weightCode([[' 70 Kilos ', 'kg']], ...$adulta));
        $this->assertSame('400.000', $this->exporter->weightCode([[400, 'kg']], ...$adulta));
        // Sin ninguna captura: el 999 que pide la guía.
        $this->assertSame('999', $this->exporter->weightCode([], ...$adulta));
        $this->assertSame('999', $this->exporter->weightCode([[null, 'kg'], ['', 'kg'], ['  ', 'kg']], ...$adulta));
        // Captura que no es un número de kilos, o fuera de rango: vacía (no se adivina ni se dice «no se registró»).
        foreach (['60-65', 'aprox. 60', 'no se pesó', '1.60 m', '401', '4.5'] as $malo) {
            $this->assertSame('', $this->exporter->weightCode([[$malo, 'kg']], ...$adulta), $malo);
        }
        // El primer candidato VÁLIDO gana; uno malo antes no tapa uno bueno después.
        $this->assertSame('64.000', $this->exporter->weightCode([['sesenta', 'kg'], [64, 'kg'], [70, 'kg']], ...$adulta));
        // Rango por edad: en años desde 5 kg; en meses hasta 20; en días hasta 12; en horas de 0.5 a 8.
        $this->assertSame('', $this->exporter->weightCode([[4.5, 'kg']], '2024-01-01', '2026-10-01'));
        $this->assertSame('9.000', $this->exporter->weightCode([[9, 'kg']], '2026-03-01', '2026-10-01'));
        $this->assertSame('', $this->exporter->weightCode([[21, 'kg']], '2026-03-01', '2026-10-01'));
        $this->assertSame('', $this->exporter->weightCode([[13, 'kg']], '2026-09-20', '2026-10-01'));
        $this->assertSame('3.955', $this->exporter->weightCode([[3.955, 'kg']], '2026-10-01', '2026-10-01 18:00:00'));
        $this->assertSame('', $this->exporter->weightCode([[9, 'kg']], '2026-10-01', '2026-10-01 18:00:00'));
        // Sin fecha de nacimiento solo aplica el rango general.
        $this->assertSame('4.500', $this->exporter->weightCode([[4.5, 'kg']]));
    }

    /** Corte 5: TALLA (guía ID 14) — cm enteros de 20 a 220; la unidad escrita manda; si no, el campo o la magnitud. */
    public function test_talla_por_la_regla_de_la_guia(): void
    {
        $this->assertSame('160', $this->exporter->heightCode([[1.6, 'm']]));        // gráfica de enfermería, metros
        $this->assertSame('163', $this->exporter->heightCode([[1.625, 'm']]));      // se redondea al centímetro
        $this->assertSame('165', $this->exporter->heightCode([['165', 'cm']]));     // preanestésica, cm
        $this->assertSame('165', $this->exporter->heightCode([['1.65', 'cm']]));    // número de metros en campo de cm
        $this->assertSame('158', $this->exporter->heightCode([['1,58 m', null]]));  // corta estancia con unidad
        $this->assertSame('158', $this->exporter->heightCode([['158 cms', null]]));
        $this->assertSame('158', $this->exporter->heightCode([['1.58', null]]));    // corta estancia sin unidad
        $this->assertSame('999', $this->exporter->heightCode([]));
        $this->assertSame('999', $this->exporter->heightCode([[null, 'm'], ['', 'cm']]));
        // Ilegible, ambigua (entre 2.5 y 20 sin unidad), contradictoria o fuera de 20-220 → vacía.
        foreach ([['1.65 cm', 'cm'], ['165 m', null], ['12', null], ['2.30', null], ['221', 'cm'], ['ciento sesenta', 'cm']] as [$mala, $campo]) {
            $this->assertSame('', $this->exporter->heightCode([[$mala, $campo]]), $mala);
        }
        $this->assertSame('170', $this->exporter->heightCode([['alta', 'cm'], ['170', 'cm']]));
    }

    /**
     * Corte 5: prioridad de fuentes — gráfica de enfermería (tomas no anuladas, la más antigua primero), luego la
     * preanestésica solo si el registro de anestesia está FINALIZADO, luego la hoja de corta estancia.
     */
    public function test_map_study_toma_peso_y_talla_por_prioridad_de_fuente(): void
    {
        $base = function (): Study {
            $study = new Study(['study_date' => '2026-10-01']);
            $study->setRelation('patient', new Patient(['birth_date' => '1985-07-20']));
            $study->setRelation('doctor', null);
            $study->setRelation('diagnoses', new Collection);
            $study->setRelation('clinicalNotes', new Collection);
            $study->setRelation('nursingVitalSigns', new Collection);
            $study->setRelation('anesthesiaRecord', null);
            $study->setRelation('nursingRecords', new Collection);

            return $study;
        };
        $toma = fn (string $at, ?float $peso, ?float $talla, ?string $anulada = null, int $id = 1) => tap(
            new NursingVitalSign(['taken_at' => $at, 'weight' => $peso, 'height' => $talla, 'voided_at' => $anulada]),
            fn ($v) => $v->id = $id,
        );
        $anestesia = fn (?string $finalizada) => new AnesthesiaRecord([
            'pre_eval' => ['exam' => ['peso' => '71', 'talla' => '172']], 'finalized_at' => $finalizada,
        ]);
        $cortaEstancia = new NursingRecord(['short_stay' => ['peso' => '73.5', 'talla' => '1.74']]);

        // 1. Gráfica de enfermería: la toma anulada no cuenta; gana la más antigua no anulada.
        $study = $base();
        $study->setRelation('nursingVitalSigns', new Collection([
            $toma('2026-10-01 12:00:00', 69.0, 1.69, null, 3),
            $toma('2026-10-01 07:00:00', 99.0, 1.99, '2026-10-01 07:05:00', 1),
            $toma('2026-10-01 08:00:00', 68.0, 1.68, null, 2),
        ]));
        $study->setRelation('anesthesiaRecord', $anestesia('2026-10-01 10:00:00'));
        $study->setRelation('nursingRecords', new Collection([$cortaEstancia]));
        $values = $this->exporter->mapStudy($study);
        $this->assertSame('68.000', $values['PESO']);
        $this->assertSame('168', $values['TALLA']);

        // 2. Sin gráfica: la preanestésica FINALIZADA.
        $study = $base();
        $study->setRelation('anesthesiaRecord', $anestesia('2026-10-01 10:00:00'));
        $study->setRelation('nursingRecords', new Collection([$cortaEstancia]));
        $values = $this->exporter->mapStudy($study);
        $this->assertSame('71.000', $values['PESO']);
        $this->assertSame('172', $values['TALLA']);

        // 3. Anestesia en borrador: no cuenta; queda la hoja de corta estancia.
        $study = $base();
        $study->setRelation('anesthesiaRecord', $anestesia(null));
        $study->setRelation('nursingRecords', new Collection([$cortaEstancia]));
        $values = $this->exporter->mapStudy($study);
        $this->assertSame('73.500', $values['PESO']);
        $this->assertSame('174', $values['TALLA']);

        // 4. Nada capturado en ninguna de las tres: el 999 de la guía en las dos.
        $values = $this->exporter->mapStudy($base());
        $this->assertSame('999', $values['PESO']);
        $this->assertSame('999', $values['TALLA']);
    }

    /**
     * Corte 6: la nota de ingreso y la historia clínica FINALIZADAS (bloque `signos_vitales`) entran después de la
     * gráfica de enfermería y antes de la preanestésica. De cada nota cuenta la última versión finalizada; la
     * corrección en borrador y las notas de otros tipos no cuentan.
     */
    public function test_map_study_lee_peso_y_talla_de_la_nota_de_ingreso_y_la_historia_clinica(): void
    {
        $base = function (array $notas, ?AnesthesiaRecord $anestesia = null, array $tomas = []): Study {
            $study = new Study(['study_date' => '2026-10-01']);
            $study->setRelation('patient', new Patient(['birth_date' => '1985-07-20']));
            $study->setRelation('doctor', null);
            $study->setRelation('diagnoses', new Collection);
            $study->setRelation('clinicalNotes', new Collection($notas));
            $study->setRelation('nursingVitalSigns', new Collection($tomas));
            $study->setRelation('anesthesiaRecord', $anestesia);
            $study->setRelation('nursingRecords', new Collection);

            return $study;
        };
        $nota = fn (string $type, array $signos, ?string $finalizada, string $grupo, int $version, int $id) => tap(new ClinicalNote([
            'type' => $type, 'structured' => ['signos_vitales' => $signos], 'note_group' => $grupo,
            'version' => $version, 'finalized_at' => $finalizada,
        ]), fn ($n) => $n->id = $id);
        $anestesia = new AnesthesiaRecord([
            'pre_eval' => ['exam' => ['peso' => '80', 'talla' => '180']], 'finalized_at' => '2026-10-01 10:00:00',
        ]);
        $ingreso = [
            $nota('ingreso', ['peso' => '70', 'talla' => '1.70'], '2026-10-01 08:00:00', 'a', 1, 10),
            $nota('ingreso', ['peso' => '71,5', 'talla' => '172'], '2026-10-01 09:00:00', 'a', 2, 11), // corrección finalizada
            $nota('ingreso', ['peso' => '99', 'talla' => '199'], null, 'a', 3, 12),                    // corrección en borrador
            $nota('pre_operatoria', ['peso' => '55', 'talla' => '155'], '2026-10-01 07:00:00', 'p', 1, 5), // otro tipo
            $nota('evolucion', ['peso' => '56', 'talla' => '156'], '2026-10-01 07:30:00', 'e', 1, 6),      // otro tipo
        ];

        // 1. La nota de ingreso gana a la preanestésica, con su última versión finalizada.
        $values = $this->exporter->mapStudy($base($ingreso, $anestesia));
        $this->assertSame('71.500', $values['PESO']);
        $this->assertSame('172', $values['TALLA']);

        // 2. La gráfica de enfermería sigue primero.
        $toma = tap(new NursingVitalSign(['taken_at' => '2026-10-01 08:00:00', 'weight' => 68.0, 'height' => 1.68]), fn ($v) => $v->id = 1);
        $values = $this->exporter->mapStudy($base($ingreso, $anestesia, [$toma]));
        $this->assertSame('68.000', $values['PESO']);
        $this->assertSame('168', $values['TALLA']);

        // 3. Ingreso sin peso: el peso sale de la historia clínica y la talla del ingreso, que va antes.
        $values = $this->exporter->mapStudy($base([
            $nota('historia_clinica', ['peso' => '64.2', 'talla' => '160 cm'], '2026-10-01 07:00:00', 'h', 1, 3),
            $nota('ingreso', ['peso' => '', 'talla' => '1.66'], '2026-10-01 08:00:00', 'i', 1, 4),
        ], $anestesia));
        $this->assertSame('64.200', $values['PESO']);
        $this->assertSame('166', $values['TALLA']);

        // 4. Historia clínica sin finalizar y notas de otros tipos: no cuentan; queda la preanestésica.
        $values = $this->exporter->mapStudy($base([
            $nota('historia_clinica', ['peso' => '64.2', 'talla' => '160'], null, 'h', 1, 3),
            $nota('pre_operatoria', ['peso' => '55', 'talla' => '155'], '2026-10-01 07:00:00', 'p', 1, 5),
        ], $anestesia));
        $this->assertSame('80.000', $values['PESO']);
        $this->assertSame('180', $values['TALLA']);

        // 5. Dos notas de ingreso: va primero la que se abrió antes, aunque su corrección se finalizara después.
        $values = $this->exporter->mapStudy($base([
            $nota('ingreso', ['peso' => '75', 'talla' => '175'], '2026-10-02 09:00:00', 'b', 1, 30),
            $nota('ingreso', ['peso' => '72', 'talla' => '1.72'], '2026-10-01 08:00:00', 'a', 1, 20),
            $nota('ingreso', ['peso' => '73', 'talla' => '1.73'], '2026-10-03 08:00:00', 'a', 2, 40),
        ]));
        $this->assertSame('73.000', $values['PESO']);
        $this->assertSame('173', $values['TALLA']);

        // 6. Peso capturado en la nota pero ilegible y nada más: vacía, no 999 (el dato existe y está mal).
        $values = $this->exporter->mapStudy($base([
            $nota('ingreso', ['peso' => 'no se pesó', 'talla' => ''], '2026-10-01 08:00:00', 'a', 1, 1),
        ]));
        $this->assertSame('', $values['PESO']);
        $this->assertSame('999', $values['TALLA']);
    }
}
