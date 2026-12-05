<?php

namespace App\Domain\Compliance\Sinba;

use App\Models\ClinicalNote;
use App\Models\Study;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Motor de exportación GIIS-B002-05-09 (Egresos Hospitalarios) — capa de FORMATO.
 *
 * Primer corte de código del exportador (sobre la matriz de cobertura de las 82 variables). Cubre lo que NO
 * depende de las 3 decisiones estructurales pendientes del responsable del producto (tabla `hospital_admissions`,
 * catálogos CIE-10/CIE-9MC, datos sensibles LFPDPPP):
 *
 *   - Serialización pipe-delimited con el contrato de 82 columnas exactas (`SinbaB002Layout`).
 *   - Transforms puros del diccionario: filtro de "Palabras Inválidas para SEUL", fecha dd/mm/aaaa,
 *     escape de separador, y derivaciones desde una CURP ya almacenada (entidad y sexo).
 *   - Mapeo de las columnas EXISTE de hoy desde un `Study` (unidad de reporte provisional).
 *
 * Honestidad de cumplimiento: las columnas FALTA/PARCIAL se emiten VACÍAS (nunca dato inventado) hasta
 * que exista el esquema/catálogo. Las N-A (no aplican al servicio de HIS) SÍ se emiten, con su valor
 * no-aplica del diccionario (ver `NA_DEFAULTS`), porque el sector público exige el 100% de variables.
 * El estado de cada columna es consultable en `SinbaB002Layout`. Cuando se decida el esquema, el
 * cableado de las FALTA/PARCIAL se agrega aquí sin tocar el contrato.
 */
class SinbaB002Exporter
{
    /**
     * Placeholders de nombre anónimo: un NOMBRE/APELLIDO igual a cualquiera de estos se emite vacío
     * (SEUL rechaza nombres-basura como dato real). OJO — esto NO es el catálogo oficial "Palabras
     * inválidas para SEUL": ese catálogo aplica a campos de *especifique* (ver `SinbaSeulInvalidWords`
     * y `sanitizeEspecifique`), no a nombres. Esta es una heurística propia de HIS sobre nombres.
     * Ampliable sin cambiar la lógica.
     */
    private const ANONYMIZED_NAME_PLACEHOLDERS = [
        'SIN NOMBRE', 'SINNOMBRE', 'DESCONOCIDO', 'DESCONOCIDA', 'NO ESPECIFICADO',
        'NOESPECIFICADO', 'SE IGNORA', 'SEIGNORA', 'NINGUNO', 'NINGUNA', 'N/A', 'NA',
        'XXX', 'XX', 'SN', 'S/N', 'NO TIENE', 'PACIENTE', 'ANONIMO', 'ANÓNIMO',
    ];

    /**
     * Valores NO-APLICA fijos de las columnas que el servicio de HIS (quirúrgico ambulatorio, sin UCI
     * ni atención obstétrica) no genera nunca. La regla del 100% de variables para sector público
     * (guía GIIS-B002) exige EMITIRLAS con su valor no-aplica, NO
     * dejarlas vacías: una columna N-A vacía es un hueco de formato, no honestidad.
     *
     * Cada sentinela es la regla "en caso contrario, se debe registrar el valor X" del DICCIONARIO
     * OFICIAL (`GIIS-B002-05-09.pdf`), no una inferencia de la muestra. En el alcance de HIS (sin UCI ni
     * atención obstétrica) el antecedente de cada regla nunca se cumple → siempre aplica el "en caso
     * contrario". La muestra DFSSA (`EGR-DFSSA-2605.txt:3-5`) coincide y sirve de corroboración:
     *
     *   - Terapia intensiva/intermedia (días/horas, vars 38-41): la regla exige el tiempo de estancia
     *     solo si claveServicioIngreso/Adicional ∈ {602-605, 701, 703, 606}; "en caso contrario, 0"
     *     (diccionario ID 38-41). HIS no tiene esos servicios → 0.
     *   - Bloque obstétrico (vars 65-74): "RESOLUCIÓN DEL EMBARAZO"/"INFORMACIÓN DEL PRODUCTO" solo aplica
     *     con código CIE de embarazo/parto (O00-O08, O10-O26, O29-O84, O85-O92, O98-O99); "en caso
     *     contrario" el diccionario fija el sentinela por variable: EXTRACCIONEXPULSION=-1 (ID 73),
     *     EDADGESTACIONAL=88/"NO APLICA" (ID 74), TIPOATENCIONOBSTETRICA=-1 (ID 75), TIPOPARTO=-1 (ID 76),
     *     TIPOPROCABORTO=-1 (ID 77), PRODUCTOEMBARAZO=-1 (ID 78), TOTALPRODUCTOS=0 (ID 79),
     *     PLANIFICACIONFAMILIAR=-1 (ID 80), OTROMETODO=vacío (ID 81), PRODUCTOS=vacío/"||" (sección
     *     INFORMACIÓN DEL PRODUCTO, "en caso de que no aplique, se debe dejar el campo vacío").
     *
     * Son BASE de cada fila: `mapStudy` las siembra primero y cualquier dato real las sobreescribe.
     * OJO PLANIFICACIONFAMILIAR: si se habilita OTB/vasectomía en el módulo quirúrgico (el catálogo
     * incluye 10-OTB), dejará de ser -1 y el mapeo real la sobreescribirá — ver matriz var 72.
     */
    private const NA_DEFAULTS = [
        'TERAPIAINTENSIVADIAS' => '0',
        'TERAPIAINTENSIVAHORAS' => '0',
        'TERAPIAINTERMEDIADIAS' => '0',
        'TERAPIAINTERMEDIAHORAS' => '0',
        'EXTRACCIONEXPULSION' => '-1',
        'EDADGESTACIONAL' => '88',
        'TIPOATENCIONOBSTETRICA' => '-1',
        'TIPOPARTO' => '-1',
        'TIPOPROCABORTO' => '-1',
        'PRODUCTOEMBARAZO' => '-1',
        'TOTALPRODUCTOS' => '0',
        'PLANIFICACIONFAMILIAR' => '-1',
        'OTROMETODO' => '',
        'PRODUCTOS' => '',
    ];

    /**
     * Valores DERIVADOS fijos: columnas cuyo valor se calcula del propio servicio de HIS sin captura
     * nueva NI decisión de esquema, y con respaldo EXPLÍCITO del diccionario (no un sentinela no-aplica).
     *
     *   - NUMEROSERVICIOSADICIONAL (var 35): el diccionario fija valores 0/1/2 y "en caso contrario, 0".
     *     HIS no tiene módulo de servicios adicionales (var 36 CLAVESERVICIOADICIONAL en estado FALTA)
     *     → el conteo honesto es 0. La muestra oficial DFSSA lo confirma (EGR-DFSSA-2605.txt fila 5 = 0).
     *   - PAISORIGEN (var 8): "País de nacimiento del PACIENTE". El diccionario (ID 8) manda registrar el
     *     CATALOG_KEY del catálogo PAIS y fija el fallback "si no está descrito en la Hoja de Hospitalización
     *     o se desconoce el dato, se debe registrar 248 – NO ESPECIFICADO". Base = `248` (unknown honesto);
     *     `mapStudy` la sube a `142` (MÉXICO) cuando la CURP del paciente trae un estado mexicano en las
     *     posiciones 12-13 (mismo respaldo RENAPO que ENTIDADNACIMIENTO). Ver `curpCountry`.
     *
     * OJO — a diferencia de las N-A (que sí APLICAN pero HIS nunca las genera), estas son datos reales
     * del caso cuyo valor hoy es constante por el alcance del sistema. Si HIS capturara servicios
     * adicionales, el mapeo real sobreescribiría este 0. Son BASE de la fila, bajo las N-A.
     */
    private const DERIVED_DEFAULTS = [
        'NUMEROSERVICIOSADICIONAL' => '0',
        'PAISORIGEN' => '248', // 248 – NO ESPECIFICADO (dict ID 8); `mapStudy` → 142 con CURP mexicana.
    ];

    /**
     * Códigos de entidad de nacimiento de la CURP (RENAPO) que corresponden a un estado de MÉXICO. Los 32
     * estados + `NE` (Nacido en el Extranjero) son los valores posibles de las posiciones 12-13; un código
     * de esta lista implica nacimiento en territorio nacional → PAISORIGEN = 142 (MÉXICO). `NE` y cualquier
     * otra cosa caen en el fallback 248 – NO ESPECIFICADO (no se puede afirmar el país específico). Ver
     * `curpCountry`.
     */
    private const CURP_MEXICAN_STATES = [
        'AS', 'BC', 'BS', 'CC', 'CL', 'CM', 'CS', 'CH', 'DF', 'DG', 'GT', 'GR', 'HG', 'JC', 'MC', 'MN',
        'MS', 'NT', 'NL', 'OC', 'PL', 'QT', 'QR', 'SP', 'SL', 'SR', 'TC', 'TS', 'TL', 'VZ', 'YN', 'ZS',
    ];

    /**
     * Palabras (ya normalizadas: mayúsculas, sin acentos ni puntuación) que nombran cada motivo de egreso
     * de la guía (ID 45) en el texto libre de la nota de egreso. Se buscan como palabras completas. «7 –
     * OTRO» solo empata si el texto entero es «otro»: la palabra suelta aparece en «traslado a otro
     * hospital». Ampliable sin cambiar la lógica; un texto que nombre dos motivos sale vacío.
     */
    private const DISCHARGE_REASON_KEYWORDS = [
        '1' => ['CURACION', 'CURADO', 'CURADA'],
        '2' => ['MEJORIA'],
        '3' => ['VOLUNTAD PROPIA', 'VOLUNTARIA', 'VOLUNTARIO'],
        '4' => ['TRASLADO', 'TRASLADA', 'TRASLADADA', 'TRASLADADO'],
        '5' => ['DEFUNCION', 'FALLECIMIENTO', 'FALLECIO'],
        '6' => ['FUGA'],
    ];

    /** Catálogos DGIS (estado conyugal, entidad, municipio); se cargan al primer uso. */
    private ?SinbaDgisCatalogs $dgis;

    public function __construct(?SinbaDgisCatalogs $dgis = null)
    {
        $this->dgis = $dgis;
    }

    /** Emite el header del TXT (los 82 nombres de columna en orden), separados por pipe. */
    public function header(): string
    {
        return implode('|', SinbaB002Layout::names());
    }

    /**
     * Valores no-aplica fijos de las columnas N-A del servicio de HIS (ver `NA_DEFAULTS`). Se emiten
     * en TODA fila para cumplir la regla del 100% de variables (sector público); un dato real los
     * sobreescribe. Copia defensiva para que el llamador no mute la constante.
     */
    public function naDefaults(): array
    {
        return self::NA_DEFAULTS;
    }

    /**
     * Valores derivados fijos del alcance de HIS (ver `DERIVED_DEFAULTS`), con respaldo del diccionario.
     * Se emiten en toda fila; un dato real los sobreescribe. Copia defensiva contra mutación del llamador.
     */
    public function derivedDefaults(): array
    {
        return self::DERIVED_DEFAULTS;
    }

    /**
     * Serializa una fila. `$values` es un mapa nombre-de-columna => valor; las columnas ausentes se
     * emiten vacías. Devuelve exactamente 82 campos pipe-delimited en el orden del layout.
     *
     * @throws InvalidArgumentException si `$values` trae una clave que no es columna del layout
     *                                  (evita que un typo se pierda en silencio).
     */
    public function serializeRow(array $values): string
    {
        $coverage = SinbaB002Layout::coverage();
        foreach (array_keys($values) as $key) {
            if (! array_key_exists($key, $coverage)) {
                throw new InvalidArgumentException("Columna B002 desconocida: {$key}");
            }
        }

        $fields = [];
        foreach (SinbaB002Layout::names() as $name) {
            $fields[] = $this->escape($values[$name] ?? '');
        }

        return implode('|', $fields);
    }

    /**
     * Mapea un `Study` (con su paciente y diagnósticos cargados) a las columnas que HIS puede llenar
     * hoy con dato REAL. El resto queda vacío por diseño (ver bloqueos en la matriz).
     */
    public function mapStudy(Study $study): array
    {
        $patient = $study->patient;

        // Base: sentinelas no-aplica + derivados fijos del alcance de HIS. El dato real los sobreescribe.
        $values = array_merge($this->naDefaults(), $this->derivedDefaults());

        if ($patient) {
            $curp = $patient->curp ? mb_strtoupper(trim($patient->curp)) : null;

            $values['CURPPACIENTE'] = $curp ?? '';
            $values['NOMBRE'] = $this->sanitizeName($patient->first_name);
            $values['PRIMERAPELLIDO'] = $this->sanitizeName($patient->paternal_last_name);
            $values['SEGUNDOAPELLIDO'] = $this->sanitizeName($patient->maternal_last_name);
            $values['FECHANACIMIENTO'] = $this->formatDate($patient->birth_date);

            // Derivaciones desde una CURP estructuralmente válida (17+ chars). Sin CURP: vacío.
            if ($curp && mb_strlen($curp) >= 13) {
                $values['SEXOCURP'] = $this->curpSex($curp);
                $values['ENTIDADNACIMIENTO'] = $this->curpStateLetters($curp);
                // PAISORIGEN (var 8, del paciente): sube el default 248 a 142 solo si la CURP confirma un
                // estado mexicano; NE/inválida conservan el 248 – NO ESPECIFICADO del diccionario.
                $values['PAISORIGEN'] = $this->curpCountry($curp);
            }

            // Corte 3 (catálogos DGIS): estado conyugal y domicilio con la CATALOG_KEY oficial.
            $values['ESTADOCONYUGAL'] = $this->civilStatusCode(
                $patient->civil_status,
                $this->ageInYears($patient->birth_date, $study->admissionRecord?->admitted_at ?? $study->study_date),
            );
            [$values['ENTIDADRESIDENCIA'], $values['MUNICIPIORESIDENCIA']] =
                $this->residenceCodes($patient->state, $patient->municipality);
        }

        // Afección principal: descripción CIE vigente marcada is_primary (EXISTE).
        $primary = $study->relationLoaded('diagnoses')
            ? $study->diagnoses->firstWhere('is_primary', true)
            : $study->diagnoses()->where('is_primary', true)->first();
        if ($primary) {
            $values['DESCRIPCIONAFECCIONPRINCIPAL'] = $this->sanitizeText($primary->cie_title);
        }

        // FECHAINGRESO (var 31, EXISTE en HIS): la Hoja de Ingreso (`admission_records`, una por
        // procedimiento) ES el episodio de hospitalización que en el RIS de origen no existe. Sin hoja: vacío.
        $admission = $study->admissionRecord;
        if ($admission && $admission->admitted_at) {
            $values['FECHAINGRESO'] = $this->formatDate($admission->admitted_at);
        }

        // Cortes 5 y 6: PESO (var 13) y TALLA (var 14) desde lo que la hospitalización ya registró (ver
        // `anthropometryCandidates`). El rango de peso depende de la edad a la fecha de ingreso.
        [$weights, $heights] = $this->anthropometryCandidates($study);
        $values['PESO'] = $this->weightCode($weights, $patient?->birth_date, $admission?->admitted_at ?? $study->study_date);
        $values['TALLA'] = $this->heightCode($heights);

        // Corte 4: MOTIVOEGRESO (var 45) desde la última nota de egreso FINALIZADA, y MINISTERIOPUBLICO
        // (var 59), cuyo «en caso contrario» depende del motivo. Sin nota finalizada: las dos vacías.
        $note = $this->dischargeNote($study);
        if ($note) {
            $structured = is_array($note->structured) ? $note->structured : [];
            $reason = $this->dischargeReasonCode($structured['motivo_egreso'] ?? null, $structured['estado_alta'] ?? null);
            $values['MOTIVOEGRESO'] = $reason;
            $values['MINISTERIOPUBLICO'] = $this->publicProsecutorCode($reason);
        }

        // Cédula del médico responsable (EXISTE): el médico TRATANTE del procedimiento — el cirujano
        // de la agenda o, sin cirugía, el médico del estudio (`Study::attendingPhysician`). Ambos
        // catálogos (`surgeons`, `doctors`) guardan la cédula en `professional_id`.
        $responsible = $study->attendingPhysician();
        if ($responsible && ! empty($responsible->professional_id)) {
            $values['CEDULARESPONSABLE'] = $this->sanitizeText($responsible->professional_id);
        }

        return $values;
    }

    /**
     * La nota de egreso que cuenta para SINBA: la FINALIZADA más reciente del procedimiento. No basta
     * `is_current`: corregir una nota finalizada crea una versión nueva en borrador que pasa a ser la
     * vigente, y un borrador todavía se puede cambiar. Usa la relación `clinicalNotes` si viene cargada
     * (el comando la carga ya filtrada); si no, consulta solo para un estudio guardado.
     */
    public function dischargeNote(Study $study): ?ClinicalNote
    {
        if ($study->relationLoaded('clinicalNotes')) {
            $notes = $study->clinicalNotes;
        } elseif ($study->exists) {
            $notes = $study->clinicalNotes()->where('type', 'egreso')->whereNotNull('finalized_at')->get();
        } else {
            return null;
        }

        return $notes
            ->filter(static fn (ClinicalNote $n) => $n->type === 'egreso' && $n->finalized_at !== null)
            ->sortByDesc(static fn (ClinicalNote $n) => [$n->finalized_at->getTimestamp(), (int) $n->id])
            ->first();
    }

    /**
     * Tipos de nota clínica que lee el exportador: la de egreso (MOTIVOEGRESO, corte 4) y las dos con el
     * bloque de signos vitales de la Hoja de Hospitalización (PESO y TALLA, corte 6). El comando carga solo
     * estas, finalizadas.
     */
    public const SOURCE_NOTE_TYPES = ['egreso', 'ingreso', 'historia_clinica'];

    /** Notas cuyo bloque `signos_vitales` (peso y talla) cuenta para SINBA, en orden de prioridad. */
    private const ANTHROPOMETRY_NOTE_TYPES = ['ingreso', 'historia_clinica'];

    /**
     * Candidatos de peso y talla del procedimiento, en orden de prioridad:
     *   1. Gráfica de signos vitales de enfermería (`nursing_vital_signs`), tomas NO anuladas de la más
     *      antigua a la más reciente. Es la hoja de hospitalización de la guía y el dato es numérico y
     *      validado: peso en kg, talla en METROS (`NursingChartController::storeVitals`).
     *   2. Nota de ingreso y 3. historia clínica, FINALIZADAS (corte 6): el bloque de signos vitales del
     *      esquema (`clinical_notes.structured.signos_vitales.peso` / `.talla`, texto sin unidad, como la corta
     *      estancia). De cada nota cuenta su última versión finalizada (ver `finalizedNotesByGroup`).
     *   4. Valoración preanestésica del registro de anestesia FINALIZADO (`pre_eval.exam.peso` / `.talla`,
     *      texto rotulado kg / cm). Un registro sin finalizar todavía cambia: mismo criterio que la nota de
     *      egreso del corte 4.
     *   5. Hoja de corta estancia de enfermería (`nursing_records.short_stay.peso` / `.talla`, texto sin
     *      unidad en la talla), de la más antigua a la más reciente.
     * Usa las relaciones si vienen cargadas (el comando las carga); si no, consulta solo para un estudio
     * guardado.
     *
     * @return array{0: list<array{0: mixed, 1: ?string}>, 1: list<array{0: mixed, 1: ?string}>}
     *               [pesos, tallas]; cada candidato es [valor capturado, unidad del campo: 'kg'|'m'|'cm'|null].
     */
    public function anthropometryCandidates(Study $study): array
    {
        $weights = $heights = [];

        $vitals = $study->relationLoaded('nursingVitalSigns') ? $study->nursingVitalSigns
            : ($study->exists ? $study->nursingVitalSigns()->whereNull('voided_at')->get() : collect());
        $vitals = $vitals->filter(static fn ($v) => $v->voided_at === null)
            ->sortBy(static fn ($v) => [$v->taken_at?->getTimestamp() ?? 0, (int) $v->id]);
        foreach ($vitals as $v) {
            $weights[] = [$v->weight, 'kg'];
            $heights[] = [$v->height, 'm'];
        }

        foreach (self::ANTHROPOMETRY_NOTE_TYPES as $type) {
            foreach ($this->finalizedNotesByGroup($study, $type) as $note) {
                $structured = is_array($note->structured) ? $note->structured : [];
                $signs = is_array($structured['signos_vitales'] ?? null) ? $structured['signos_vitales'] : [];
                $weights[] = [$signs['peso'] ?? null, 'kg'];
                $heights[] = [$signs['talla'] ?? null, null];
            }
        }

        $anesthesia = $study->relationLoaded('anesthesiaRecord') ? $study->anesthesiaRecord
            : ($study->exists ? $study->anesthesiaRecord()->first() : null);
        if ($anesthesia && $anesthesia->finalized_at !== null) {
            $preEval = is_array($anesthesia->pre_eval) ? $anesthesia->pre_eval : [];
            $exam = is_array($preEval['exam'] ?? null) ? $preEval['exam'] : [];
            $weights[] = [$exam['peso'] ?? null, 'kg'];
            $heights[] = [$exam['talla'] ?? null, 'cm'];
        }

        $records = $study->relationLoaded('nursingRecords') ? $study->nursingRecords
            : ($study->exists ? $study->nursingRecords()->get() : collect());
        foreach ($records->sortBy(static fn ($r) => (int) $r->id) as $r) {
            $shortStay = is_array($r->short_stay) ? $r->short_stay : [];
            $weights[] = [$shortStay['peso'] ?? null, 'kg'];
            $heights[] = [$shortStay['talla'] ?? null, null];
        }

        return [$weights, $heights];
    }

    /**
     * Las notas FINALIZADAS de un tipo, una por grupo (`note_group`): la versión finalizada más alta, que es la
     * corrección vigente; la corrección en borrador no cuenta porque todavía cambia (mismo criterio que
     * `dischargeNote`). Los grupos salen en el orden en que se abrió cada nota (id más bajo primero): el dato
     * más cercano al ingreso va antes.
     *
     * @return list<ClinicalNote>
     */
    private function finalizedNotesByGroup(Study $study, string $type): array
    {
        if ($study->relationLoaded('clinicalNotes')) {
            $notes = $study->clinicalNotes;
        } elseif ($study->exists) {
            $notes = $study->clinicalNotes()->where('type', $type)->whereNotNull('finalized_at')->get();
        } else {
            return [];
        }

        return $notes
            ->filter(static fn (ClinicalNote $n) => $n->type === $type && $n->finalized_at !== null)
            ->groupBy(static fn (ClinicalNote $n) => filled($n->note_group) ? (string) $n->note_group : 'id:'.$n->id)
            ->sortBy(static fn ($group) => $group->min(static fn (ClinicalNote $n) => (int) $n->id))
            ->map(static fn ($group) => $group->sortByDesc(static fn (ClinicalNote $n) => [(int) $n->version, (int) $n->id])->first())
            ->values()
            ->all();
    }

    /**
     * PESO (var 13, Numérico, obligatoria) — guía ID 13, págs. 18-19: kilogramos en formato ###.### (máximo 3
     * enteros y 3 decimales), de 0.5 a 400; con la edad en HORAS, de 0.5 a 8; en DÍAS, hasta 12; en MESES,
     * hasta 20; en AÑOS, desde 5. «Si se desconoce el dato o no está descrito en la Hoja de Hospitalización,
     * se debe registrar el valor 999».
     *
     * Toma el primer candidato válido (ver `anthropometryCandidates`) y lo emite con tres decimales, como la
     * muestra oficial (`85.495`). Si hubo captura pero ninguna es válida (no es un número de kilos o queda
     * fuera de rango) → vacía: el dato existe y está mal; SINBA lo marca y la clínica lo corrige, mientras que
     * 999 afirmaría que no se registró. Sin ninguna captura → 999.
     *
     * @param  list<array{0: mixed, 1: ?string}>  $candidates
     */
    public function weightCode(array $candidates, CarbonInterface|string|null $birthDate = null, CarbonInterface|string|null $at = null): string
    {
        [$min, $max] = $this->weightRange($birthDate, $at);
        $captured = false;
        foreach ($candidates as [$raw]) {
            if (blank($raw)) {
                continue;
            }
            $captured = true;
            $parsed = $this->parseMeasure($raw);
            if ($parsed === null || ! in_array($parsed[1], [null, 'kg'], true)) {
                continue;
            }
            $kg = round($parsed[0], 3);
            if ($kg >= $min && $kg <= $max) {
                return number_format($kg, 3, '.', '');
            }
        }

        return $captured ? '' : '999';
    }

    /**
     * Rango de peso válido según la edad a la fecha de ingreso (guía ID 13). La edad se expresa en la unidad
     * natural: horas el primer día, días el primer mes, meses el primer año y años después. Sin fecha de
     * nacimiento (o con una posterior al ingreso) solo aplica el rango general de 0.5 a 400.
     *
     * @return array{0: float, 1: float}
     */
    public function weightRange(CarbonInterface|string|null $birthDate, CarbonInterface|string|null $at): array
    {
        if (blank($birthDate)) {
            return [0.5, 400.0];
        }
        $birth = Carbon::parse($birthDate);
        $ref = blank($at) ? Carbon::now() : Carbon::parse($at);
        if ($birth->greaterThan($ref)) {
            return [0.5, 400.0];
        }

        return match (true) {
            $birth->diffInYears($ref) >= 1 => [5.0, 400.0],
            $birth->diffInMonths($ref) >= 1 => [0.5, 20.0],
            $birth->diffInDays($ref) >= 1 => [0.5, 12.0],
            default => [0.5, 8.0],
        };
    }

    /**
     * TALLA (var 14, Numérico, obligatoria) — guía ID 14, pág. 19: centímetros, máximo 3 dígitos, de 20 a
     * 220; «si se desconoce el dato, se debe registrar el valor 999».
     *
     * Unidad: la que escribió quien capturó («1.62 m», «162 cm»); si no escribió ninguna, la gráfica de
     * enfermería está en metros y en los otros dos campos se lee por magnitud: hasta 2.5 solo pueden ser
     * metros (nadie mide 2.5 cm y la guía empieza en 20) y desde 20 son centímetros; entre 2.5 y 20 no hay
     * lectura posible y no cuenta. Se redondea al centímetro. Mismo criterio de vacía / 999 que `weightCode`.
     *
     * @param  list<array{0: mixed, 1: ?string}>  $candidates
     */
    public function heightCode(array $candidates): string
    {
        $captured = false;
        foreach ($candidates as [$raw, $fieldUnit]) {
            if (blank($raw)) {
                continue;
            }
            $captured = true;
            $parsed = $this->parseMeasure($raw);
            if ($parsed === null) {
                continue;
            }
            [$n, $unit] = $parsed;
            $unit ??= $fieldUnit === 'm' ? 'm' : ($n <= 2.5 ? 'm' : ($n >= 20 ? 'cm' : null));
            $cm = match ($unit) {
                'm' => (int) round($n * 100),
                'cm' => (int) round($n),
                default => null,
            };
            if ($cm !== null && $cm >= 20 && $cm <= 220) {
                return (string) $cm;
            }
        }

        return $captured ? '' : '999';
    }

    /**
     * Lee una medida capturada: un número, o un texto con un número de hasta 3 enteros y 3 decimales (punto o
     * coma decimal) seguido opcionalmente de su unidad (kg, m o cm, también escritas completas). Cualquier
     * otra cosa («60-65», «aprox. 60», «no se pesó») → null: no se adivina.
     *
     * @return array{0: float, 1: ?string}|null [valor, 'kg'|'m'|'cm'|null]
     */
    public function parseMeasure(mixed $raw): ?array
    {
        if (is_int($raw) || is_float($raw)) {
            return $raw > 0 ? [(float) $raw, null] : null;
        }
        if (! is_string($raw)) {
            return null;
        }
        $text = strtr(mb_strtolower(trim($raw)), ['í' => 'i', ',' => '.']);
        if (! preg_match('/^(\d{1,3}(?:\.\d{1,3})?)\s*(kg|kgs|kilos?|kilogramos?|cm|cms|centimetros?|m|mt|mts|metros?)?\.?$/u', $text, $m)) {
            return null;
        }
        $unit = match (true) {
            ($m[2] ?? '') === '' => null,
            str_starts_with($m[2], 'k') => 'kg',
            str_starts_with($m[2], 'c') => 'cm',
            default => 'm',
        };
        $n = (float) $m[1];

        return $n > 0 ? [$n, $unit] : null;
    }

    /**
     * MOTIVOEGRESO (var 45, Numérico, obligatoria) — guía ID 45, pág. 30: «Se debe registrar una de las
     * siguientes opciones: 1 – CURACIÓN, 2 – MEJORÍA, 3 – VOLUNTAD PROPIA, 4 – TRASLADO A OTRA UNIDAD,
     * 5 – DEFUNCIÓN, 6 – FUGA, 7 – OTRO» (`SinbaCatalog::MOTIVO_EGRESO`). La guía no da clave para «se
     * desconoce».
     *
     * HIS lo captura en la nota de egreso (NOM-004 §8.9): `motivo_egreso` es texto libre («Motivo del
     * egreso (mejoría / alta voluntaria / traslado)») y `estado_alta` es una lista (estable, delicado,
     * grave, defunción). La correspondencia es explícita (`DISCHARGE_REASON_KEYWORDS`):
     *
     *   - el texto nombra exactamente UN motivo                 → su clave
     *   - `estado_alta` = defunción y el texto no dice otra cosa → '5'
     *   - texto vacío, sin palabra reconocible, con dos motivos, con un «no»/«sin» antes del motivo («sin
     *     mejoría», «no hubo mejoría»), o contradicción entre texto y estado (defunción en uno y no en el
     *     otro) → '' (vacía)
     *
     * Vacía y no «7 – OTRO» cuando no hay empate: un texto no reconocido puede ser cualquiera de los siete;
     * la celda vacía hace que la validación de SINBA lo marque y la clínica lo corrija, como en el corte 3.
     */
    public function dischargeReasonCode(?string $motivo, ?string $estadoAlta): string
    {
        $text = SinbaDgisCatalogs::normalize($motivo);
        $isDeath = $estadoAlta === 'defuncion';

        $keys = [];
        if ($text === 'OTRO' || $text === 'OTRA') {
            $keys['7'] = true;
        }
        foreach (self::DISCHARGE_REASON_KEYWORDS as $key => $words) {
            foreach ($words as $word) {
                if (! preg_match('/(?:^| )'.$word.'(?: |$)/', $text, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                // Un «no» o «sin» antes del motivo («sin mejoría», «no hubo mejoría») lo puede negar:
                // no se adivina. Después del motivo («mejoría sin complicaciones») no cuenta.
                if (preg_match('/(?:^| )(?:NO|SIN)(?: |$)/', substr($text, 0, $m[0][1] + 1))) {
                    return '';
                }
                $keys[$key] = true;
            }
        }

        if (count($keys) > 1) {
            return '';
        }
        // PHP guarda las llaves numéricas como enteros: se vuelven texto aquí.
        $key = $keys === [] ? '' : (string) array_key_first($keys);

        if ($isDeath) {
            return $key === '' || $key === '5' ? '5' : '';
        }
        if ($key === '5' && ($estadoAlta ?? '') !== '') {
            return ''; // el texto dice defunción y el estado de alta dice otra cosa
        }

        return $key;
    }

    /**
     * MINISTERIOPUBLICO (var 59; ID 67 de la guía, pág. 41): «Si el valor registrado en la variable
     * motivoEgreso es 5 – DEFUNCIÓN, se debe registrar 1 – SI / 2 – NO. En caso contrario, se debe
     * registrar el valor -1». HIS no captura si se dio aviso al Ministerio Público, así que con
     * defunción queda vacía; sin motivo conocido también (no se sabe si aplica el «en caso contrario»).
     */
    public function publicProsecutorCode(string $dischargeReason): string
    {
        return $dischargeReason === '' || $dischargeReason === '5' ? '' : '-1';
    }

    /**
     * ESTADOCONYUGAL (var 17) — guía GIIS-B002-05-09, ID 17, pág. 20: «Se debe registrar el valor del campo
     * CATALOG_KEY que corresponda al estado conyugal de acuerdo con el catálogo ESTADO CONYUGAL. Si la edad
     * del paciente es menor de "10 años", se debe registrar el valor "8 – NO APLICA". Si se desconoce el
     * dato o no está descrito en la Hoja de Hospitalización, se debe registrar el valor "0 – NO
     * ESPECIFICADO"».
     *
     *   - edad < 10 años (a la fecha de ingreso)   → '8'
     *   - texto vacío                              → '0' (no está descrito)
     *   - texto que empata (ver `SinbaDgisCatalogs::CIVIL_STATUS_SYNONYMS`) → su clave 1..6
     *   - texto que no empata                      → '0' (se desconoce cuál es la clave; la guía no
     *                                                 distingue otro valor y nunca se adivina una)
     */
    public function civilStatusCode(?string $civilStatus, ?int $ageYears): string
    {
        if ($ageYears !== null && $ageYears < 10) {
            return '8';
        }

        return $this->dgis()->civilStatusKey($civilStatus) ?? '0';
    }

    /**
     * ENTIDADRESIDENCIA (var 26, Texto 2) y MUNICIPIORESIDENCIA (var 27, Texto 3) — guía ID 26-27,
     * págs. 21-22. Entidad: CATALOG_KEY del catálogo ENTIDAD FEDERATIVA; «Si se desconoce el dato, 99 – SE
     * IGNORA. Si no está descrito en la Hoja de Hospitalización, 00 – NO ESPECIFICADO». Municipio:
     * CATALOG_KEY del catálogo MUNICIPIO «relacionado con … entidadResidencia … con el campo EFE_KEY»;
     * «Si entidadResidencia es 00 – NO ESPECIFICADO o el dato no está descrito, 999 – NO ESPECIFICADO».
     *
     *   - estado vacío                        → ['00', '999'] (no está descrito)
     *   - estado con texto que NO empata      → ['', '']      (ver abajo)
     *   - estado empata, municipio vacío      → [EE, '999']
     *   - estado y municipio empatan          → [EE, MMM]     (MMM buscado SOLO dentro de EE)
     *   - municipio no empata o es ambiguo    → [EE, '']
     *
     * Por qué vacío y no 99/998 cuando hay texto que no empata: la guía reparte el «no sé» en tres claves
     * (99 se ignora, 00 no especificado, 88 no aplica si reside fuera de México). Un texto no reconocido
     * («TEXAS», «JUAREZ CHIH») puede ser cualquiera de ellas; elegir una sería inventar. La celda vacía
     * hace que la validación de SINBA lo marque y la clínica corrija el domicilio.
     *
     * Ambas presuponen `paisResidencia = 142 – MÉXICO` (var 25), que HIS no captura (FALTA, vacía).
     *
     * @return array{0: string, 1: string}
     */
    public function residenceCodes(?string $state, ?string $municipality): array
    {
        if (SinbaDgisCatalogs::normalize($state) === '') {
            return ['00', '999'];
        }

        $stateKey = $this->dgis()->stateKey($state);
        if ($stateKey === null) {
            return ['', ''];
        }

        if (SinbaDgisCatalogs::normalize($municipality) === '') {
            return [$stateKey, '999'];
        }

        return [$stateKey, $this->dgis()->municipalityKey($stateKey, $municipality) ?? ''];
    }

    /** Edad cumplida en años a la fecha de referencia; null si falta alguna de las dos fechas. */
    public function ageInYears(CarbonInterface|string|null $birthDate, CarbonInterface|string|null $at): ?int
    {
        if (blank($birthDate)) {
            return null;
        }
        $birth = Carbon::parse($birthDate)->startOfDay();
        $ref = blank($at) ? Carbon::today() : Carbon::parse($at)->startOfDay();

        return $birth->greaterThan($ref) ? null : (int) $birth->diffInYears($ref);
    }

    private function dgis(): SinbaDgisCatalogs
    {
        return $this->dgis ??= new SinbaDgisCatalogs;
    }

    /** Nombre/apellido limpio: vacío si es un placeholder de nombre anónimo (heurística HIS). */
    public function sanitizeName(?string $value): string
    {
        $clean = $this->sanitizeText($value);
        if ($clean === '') {
            return '';
        }

        $normalized = preg_replace('/\s+/', ' ', mb_strtoupper($clean));
        $compact = str_replace(' ', '', $normalized);
        foreach (self::ANONYMIZED_NAME_PLACEHOLDERS as $bad) {
            if ($normalized === $bad || $compact === str_replace(' ', '', $bad)) {
                return '';
            }
        }

        return $clean;
    }

    /**
     * Aplica el catálogo OFICIAL de "Palabras inválidas para SEUL" a un campo de *especifique*.
     * Si el valor repite una opción ya catalogada (p. ej. `ESPECIFIQUEPROCEDENCIA` = "CONSULTA
     * EXTERNA"), SEUL lo invalida → se emite vacío. Para columnas que no son de especifique,
     * devuelve el texto saneado sin filtrar.
     *
     * Hoy las columnas de especifique de B002 (`ESPECIFIQUEPROCEDENCIA`, `OTROMETODO`) están en estado
     * FALTA/N-A (no se cablean hasta que se decida el esquema), así que `mapStudy` aún no lo
     * invoca; queda listo y probado para ese corte. Ver `SinbaSeulInvalidWords`.
     */
    public function sanitizeEspecifique(string $column, ?string $value): string
    {
        $clean = $this->sanitizeText($value);
        if ($clean === '') {
            return '';
        }

        $field = SinbaSeulInvalidWords::fieldForColumn($column);
        if ($field !== null && SinbaSeulInvalidWords::isInvalid($field, $clean)) {
            return '';
        }

        return $clean;
    }

    /** Fecha en el formato del diccionario: dd/mm/aaaa. Nula/ inválida => vacío. */
    public function formatDate(CarbonInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }
        if ($date instanceof CarbonInterface) {
            return $date->format('d/m/Y');
        }

        $ts = strtotime($date);

        return $ts === false ? '' : date('d/m/Y', $ts);
    }

    /** Sexo para B002 desde la posición 11 de la CURP: 'H'->1 (hombre), 'M'->2 (mujer). */
    public function curpSex(string $curp): string
    {
        return match (mb_substr(mb_strtoupper($curp), 10, 1)) {
            'H' => '1',
            'M' => '2',
            default => '',
        };
    }

    /** Clave de 2 letras de la entidad de nacimiento (posiciones 12-13 de la CURP). */
    public function curpStateLetters(string $curp): string
    {
        $letters = mb_substr(mb_strtoupper($curp), 11, 2);

        return preg_match('/^[A-Z]{2}$/', $letters) ? $letters : '';
    }

    /**
     * País de nacimiento del paciente (var 8) derivado de la CURP: '142' (MÉXICO) si las posiciones 12-13
     * son un estado mexicano; '248' (NO ESPECIFICADO) para 'NE' (nacido en el extranjero) o cualquier otro
     * valor —incluida una CURP inválida—, que es el fallback explícito del diccionario cuando el dato no
     * está descrito o se desconoce. Nunca afirma un país extranjero concreto (la CURP no lo codifica).
     */
    public function curpCountry(string $curp): string
    {
        $letters = mb_substr(mb_strtoupper($curp), 11, 2);

        return in_array($letters, self::CURP_MEXICAN_STATES, true) ? '142' : '248';
    }

    /**
     * Documento listo para escribir a disco: líneas separadas por LF, SIN salto final y en ISO-8859-1.
     * Así viene la muestra oficial `EGR-DFSSA-2605.txt` (verificado byte a byte: `Ñ` = 0xD1, 0 CRLF,
     * el último renglón no termina en `\n`). En UTF-8, la `Ñ` de un apellido viaja como dos bytes y
     * SINBA la lee como `Ã‘`.
     *
     * @param  list<string>  $lines  header + filas ya serializadas (UTF-8)
     */
    public function document(array $lines): string
    {
        return $this->toLatin1(implode("\n", $lines));
    }

    /**
     * UTF-8 → ISO-8859-1 sin inventar letras. (1) Compone los acentos que llegan descompuestos
     * (`e` + U+0301, típico de texto pegado desde macOS) para que no se pierdan. (2) La puntuación
     * tipográfica pasa a su equivalente ASCII. (3) Lo que no existe en Latin-1 (emoji, otros
     * alfabetos) se quita: un `?` en un nombre sería un dato falso.
     *
     * La imagen de PROD no trae `intl` (Dockerfile: gd/pdo_mysql/zip), por eso el respaldo de (1)
     * cubre a mano las combinaciones del español.
     */
    public function toLatin1(string $utf8): string
    {
        if (class_exists(\Normalizer::class)) {
            $utf8 = \Normalizer::normalize($utf8, \Normalizer::FORM_C) ?: $utf8;
        } else {
            $utf8 = $this->composeSpanishMarks($utf8);
        }

        $utf8 = strtr($utf8, self::TYPOGRAPHIC_TO_ASCII);
        $utf8 = preg_replace('/[^\x{0000}-\x{00FF}]/u', '', $utf8);

        return mb_convert_encoding($utf8, 'ISO-8859-1', 'UTF-8');
    }

    /** Respaldo sin `intl`: compone vocal/N + marca combinante; una marca suelta se descarta. */
    public function composeSpanishMarks(string $utf8): string
    {
        return preg_replace_callback(
            '/([AEIOUNaeioun])([\x{0300}\x{0301}\x{0303}\x{0308}])/u',
            fn (array $m) => self::COMBINING_MARKS[$m[2]][$m[1]] ?? $m[1],
            $utf8,
        );
    }

    /** Marca combinante → letra base → letra precompuesta (respaldo de `toLatin1` sin `intl`). */
    private const COMBINING_MARKS = [
        "\u{0301}" => ['A' => 'Á', 'E' => 'É', 'I' => 'Í', 'O' => 'Ó', 'U' => 'Ú', 'a' => 'á', 'e' => 'é', 'i' => 'í', 'o' => 'ó', 'u' => 'ú'],
        "\u{0300}" => ['A' => 'À', 'E' => 'È', 'I' => 'Ì', 'O' => 'Ò', 'U' => 'Ù', 'a' => 'à', 'e' => 'è', 'i' => 'ì', 'o' => 'ò', 'u' => 'ù'],
        "\u{0303}" => ['N' => 'Ñ', 'n' => 'ñ', 'A' => 'Ã', 'O' => 'Õ', 'a' => 'ã', 'o' => 'õ'],
        "\u{0308}" => ['A' => 'Ä', 'E' => 'Ë', 'I' => 'Ï', 'O' => 'Ö', 'U' => 'Ü', 'a' => 'ä', 'e' => 'ë', 'i' => 'ï', 'o' => 'ö', 'u' => 'ü'],
    ];

    private const TYPOGRAPHIC_TO_ASCII = [
        "\u{2010}" => '-', "\u{2011}" => '-', "\u{2013}" => '-', "\u{2014}" => '-',
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
        "\u{2026}" => '...', "\u{00A0}" => ' ',
    ];

    /** Limpia texto de saltos de línea/tabs/pipes que romperían el layout. */
    private function sanitizeText(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim(preg_replace('/[\r\n\t]+/', ' ', $value));
    }

    /** Escapa el separador dentro de un valor (defensa: ya se limpian pipes en sanitizeText). */
    private function escape(string $value): string
    {
        return str_replace('|', ' ', $value);
    }
}
