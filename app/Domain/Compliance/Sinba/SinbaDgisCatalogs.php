<?php

namespace App\Domain\Compliance\Sinba;

use RuntimeException;

/**
 * Catálogos EXTERNOS oficiales de la DGIS que usa GIIS-B002 para el domicilio y el estado conyugal del
 * paciente (corte 3): ESTADO CONYUGAL (var 17), ENTIDAD FEDERATIVA (var 26) y MUNICIPIO (var 27).
 *
 * Origen del dato (nada se transcribe de memoria, regla de `SinbaCatalog::EXTERNAL_CATALOGS`):
 *   - La guía B002 (pág. 59, «Ligas Web») remite a https://gobi.salud.gob.mx/, sección «Catálogos».
 *   - Los tres .xlsx descargados de ahí viven como evidencia en `docs/compliance/catalogos-dgis/`
 *     (URL, fecha, tamaño y sha256 en su README y en `SOURCES`).
 *   - `php artisan sinba:catalogos-dgis` los lee (`SinbaXlsxReader`) y escribe `DATA_FILE`, que es lo
 *     que carga el exportador. La prueba `SinbaDgisCatalogsTest` reconstruye el dato desde los xlsx y
 *     exige que sea idéntico al archivo generado y que los sha256 coincidan.
 *
 * Las búsquedas por nombre normalizan (mayúsculas, sin acentos, sin puntuación, espacios simples) y
 * solo aceptan sinónimos EXPLÍCITOS listados aquí. Nunca adivinan: si un nombre no empata, o empata con
 * más de un municipio, devuelven null. Los valores centinela (no especificado, se ignora, no aplica) no
 * se buscan por nombre: los decide el exportador con las reglas de la guía (`SinbaB002Exporter`).
 */
final class SinbaDgisCatalogs
{
    /** Carpeta (relativa a la raíz del proyecto) con los xlsx oficiales y su README. */
    public const EVIDENCE_DIR = 'docs/compliance/catalogos-dgis';

    /** Dato derivado de los xlsx (generado; no editar a mano). */
    public const DATA_FILE = 'resources/data/sinba/catalogos_dgis.php';

    /**
     * Archivos fuente. `rows` = filas de datos (sin encabezado). Descargados el 2026-11-11 06:49 UTC.
     */
    public const SOURCES = [
        'ESTADO_CONYUGAL' => [
            'file' => 'ESTADO_CONYUGAL_2021.xlsx',
            'url' => 'https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/ESTADO_CONYUGAL_2021.xlsx?v=2.1.1',
            'sha256' => '2ed6f090bdad9e8e3889715399c03d9cf1d91313d3a205a1c6fe863c3c06abdd',
            'bytes' => 10002,
            'header' => ['CATALOG_KEY', 'ESTADO_CONYUGAL'],
            'rows' => 9,
        ],
        'ENTIDAD_FEDERATIVA' => [
            'file' => 'ENTIDAD_FEDERATIVA_201602.xlsx',
            'url' => 'https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/ENTIDAD_FEDERATIVA_201602.xlsx?v=2.1.2',
            'sha256' => '3d2864a9fafaa5c7f2cc9b382eb5d8b3db5276d000d2e488a3af1efb25b60b35',
            'bytes' => 9838,
            'header' => ['CATALOG_KEY', 'ENTIDAD_FEDERATIVA', 'ABREVIATURA'],
            'rows' => 35,
        ],
        'MUNICIPIOS' => [
            'file' => 'MUNICIPIOS_202606.xlsx',
            'url' => 'https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/MUNICIPIOS_202606.xlsx?v=2026.07.22',
            'sha256' => '1e3df4dd7e5d98d777f14df8f58b167bff0cd7a1014a4e14745691988a76535c',
            'bytes' => 103855,
            'header' => ['EFE_KEY', 'CATALOG_KEY', 'MUNICIPIO', 'CVEGEO'],
            'rows' => 2478,
        ],
    ];

    /**
     * Claves centinela de ESTADO CONYUGAL (0 NO ESPECIFICADO, 8 NO APLICA, 9 SE IGNORA): no se asignan por
     * nombre; las aplica el exportador según la guía (ID 17).
     */
    public const CIVIL_STATUS_SENTINELS = ['0', '8', '9'];

    /** Claves centinela de ENTIDAD FEDERATIVA (00 NO ESPECIFICADO, 88 NO APLICA, 99 SE IGNORA). */
    public const STATE_SENTINELS = ['00', '88', '99'];

    /**
     * Correspondencia EXPLÍCITA de los textos que captura HIS → etiqueta oficial del catálogo ESTADO
     * CONYUGAL (comparación ya normalizada: `SOLTERO(A)` y `Soltero/a` quedan como `SOLTERO A`).
     *   - Pacientes (`Patients.vue`): Soltero(a), Casado(a), Divorciado(a), Viudo(a), Unión Libre.
     *   - Portal (`Portal/Inicio.vue`): las mismas, con «Unión libre».
     *   - Agenda (`Worklist.vue`): valor por omisión «Soltero/a».
     * Se aceptan además las formas en masculino/femenino sueltas y SEPARADO(A), que es etiqueta oficial.
     */
    public const CIVIL_STATUS_SYNONYMS = [
        'SOLTERO A' => 'SOLTERO A', 'SOLTERO' => 'SOLTERO A', 'SOLTERA' => 'SOLTERO A',
        'CASADO A' => 'CASADO A', 'CASADO' => 'CASADO A', 'CASADA' => 'CASADO A',
        'DIVORCIADO A' => 'DIVORCIADO A', 'DIVORCIADO' => 'DIVORCIADO A', 'DIVORCIADA' => 'DIVORCIADO A',
        'VIUDO A' => 'VIUDO A', 'VIUDO' => 'VIUDO A', 'VIUDA' => 'VIUDO A',
        'UNION LIBRE' => 'UNION LIBRE',
        'SEPARADO A' => 'SEPARADO A', 'SEPARADO' => 'SEPARADO A', 'SEPARADA' => 'SEPARADO A',
    ];

    /**
     * Sinónimos EXPLÍCITOS de entidad (normalizados) → CATALOG_KEY. Además del nombre oficial, que siempre
     * empata. Cubre los nombres cortos de uso común de las entidades con nombre oficial largo, la Ciudad de
     * México (antes Distrito Federal) y el Estado de México. El prefijo «ESTADO DE»/«EDO DE» se quita antes.
     */
    public const STATE_SYNONYMS = [
        'CDMX' => '09', 'CD MX' => '09', 'CD DE MEXICO' => '09', 'CIUDAD DE MEXICO' => '09',
        'DISTRITO FEDERAL' => '09', 'DF' => '09', 'D F' => '09', 'MEXICO DF' => '09', 'MEXICO D F' => '09',
        'EDOMEX' => '15', 'EDO MEX' => '15', 'EDO MEXICO' => '15',
        'COAHUILA' => '05',
        'MICHOACAN' => '16',
        'VERACRUZ' => '30',
        'CHIH' => '08',
    ];

    /** Prefijos que se quitan del texto de entidad antes de buscar (`ESTADO DE MEXICO` → `MEXICO`). */
    private const STATE_PREFIXES = ['ESTADO DE ', 'EDO DE '];

    /**
     * Sinónimos EXPLÍCITOS de municipio por entidad: [EFE_KEY => [texto normalizado => nombre oficial
     * normalizado]]. Solo los de uso común en la región de la clínica: la cabecera «Ciudad Juárez» es el
     * municipio JUÁREZ (08-037).
     */
    public const MUNICIPALITY_SYNONYMS = [
        '08' => [
            'CIUDAD JUAREZ' => 'JUAREZ',
            'CD JUAREZ' => 'JUAREZ',
        ],
    ];

    /** Prefijos que se quitan del texto de municipio antes de buscar. */
    private const MUNICIPALITY_PREFIXES = ['MUNICIPIO DE ', 'MPIO DE ', 'ALCALDIA ', 'DELEGACION '];

    private static ?array $cached = null;

    /** @var array{estado_conyugal: array<string,string>, entidades: array<string,array{0:string,1:string}>, municipios: array<string,array<string,string>>} */
    private array $data;

    /** @var array<string,string> nombre normalizado → clave (solo 1..6) */
    private array $civilByName = [];

    /** @var array<string,string> nombre normalizado → EFE_KEY (solo 01..32) */
    private array $stateByName = [];

    /** @var array<string,array<string,list<string>>> EFE_KEY → nombre normalizado → claves */
    private array $municipalityByName = [];

    /** @param  array|null  $data  dato con la forma de `build()`; null = el archivo generado. */
    public function __construct(?array $data = null)
    {
        $this->data = $data ?? self::load();

        foreach ($this->data['estado_conyugal'] as $key => $label) {
            if (! in_array((string) $key, self::CIVIL_STATUS_SENTINELS, true)) {
                $this->civilByName[self::normalize($label)] = (string) $key;
            }
        }
        foreach ($this->data['entidades'] as $key => [$name]) {
            if (! in_array((string) $key, self::STATE_SENTINELS, true)) {
                $this->stateByName[self::normalize($name)] = (string) $key;
            }
        }
        foreach ($this->data['municipios'] as $efe => $municipios) {
            foreach ($municipios as $key => $name) {
                $this->municipalityByName[(string) $efe][self::normalize($name)][] = (string) $key;
            }
        }
    }

    /** Dato generado (una sola lectura por proceso). */
    public static function load(): array
    {
        if (self::$cached === null) {
            $path = base_path(self::DATA_FILE);
            if (! is_file($path)) {
                throw new RuntimeException('Falta '.self::DATA_FILE.'; corre `php artisan sinba:catalogos-dgis`.');
            }
            self::$cached = require $path;
        }

        return self::$cached;
    }

    /**
     * Construye el dato desde los tres xlsx oficiales. Valida encabezados, conteo de filas y formato de
     * claves (2 dígitos entidad, 3 dígitos municipio, EFE_KEY existente, CVEGEO = EFE_KEY+CATALOG_KEY).
     * Cualquier desviación lanza excepción: un catálogo nuevo se revisa a mano antes de cargarlo.
     */
    public static function build(string $dir): array
    {
        $rows = [];
        foreach (self::SOURCES as $id => $src) {
            $sheet = SinbaXlsxReader::rows(rtrim($dir, '/').'/'.$src['file']);
            $header = array_shift($sheet);
            if ($header !== $src['header']) {
                throw new RuntimeException("{$src['file']}: encabezado inesperado ".json_encode($header, JSON_UNESCAPED_UNICODE));
            }
            if (count($sheet) !== $src['rows']) {
                throw new RuntimeException("{$src['file']}: se esperaban {$src['rows']} filas, hay ".count($sheet));
            }
            $rows[$id] = $sheet;
        }

        $civil = [];
        foreach ($rows['ESTADO_CONYUGAL'] as [$key, $label]) {
            self::expect(preg_match('/^\d$/', $key) === 1, "ESTADO_CONYUGAL clave inválida «{$key}»");
            $civil[$key] = $label;
        }

        $states = [];
        foreach ($rows['ENTIDAD_FEDERATIVA'] as [$key, $name, $abbr]) {
            self::expect(preg_match('/^\d{2}$/', $key) === 1, "ENTIDAD_FEDERATIVA clave inválida «{$key}»");
            $states[$key] = [$name, $abbr];
        }

        $municipalities = [];
        foreach ($rows['MUNICIPIOS'] as [$efe, $key, $name, $cvegeo]) {
            self::expect(preg_match('/^\d{2}$/', $efe) === 1 && isset($states[$efe]), "MUNICIPIOS EFE_KEY inválida «{$efe}»");
            self::expect(preg_match('/^\d{3}$/', $key) === 1, "MUNICIPIOS CATALOG_KEY inválida «{$key}»");
            self::expect($cvegeo === $efe.$key, "MUNICIPIOS CVEGEO «{$cvegeo}» no es {$efe}{$key}");
            self::expect(! isset($municipalities[$efe][$key]), "MUNICIPIOS clave repetida {$efe}-{$key}");
            $municipalities[$efe][$key] = $name;
        }

        return [
            'estado_conyugal' => $civil,
            'entidades' => $states,
            'municipios' => $municipalities,
        ];
    }

    /** Contenido PHP del archivo generado (determinista: mismo xlsx → mismo archivo). */
    public static function export(array $data): string
    {
        $sources = [];
        foreach (self::SOURCES as $id => $src) {
            $sources[] = " *   {$src['file']}  sha256 {$src['sha256']}  ({$src['rows']} filas)";
        }

        return "<?php\n\n/**\n * GENERADO por `php artisan sinba:catalogos-dgis` desde los xlsx oficiales de la DGIS en\n * `".self::EVIDENCE_DIR."/`. No editar a mano (ver SinbaDgisCatalogs).\n *\n"
            .implode("\n", $sources)
            ."\n */\n\nreturn ".var_export($data, true).";\n";
    }

    /** Mayúsculas, sin acentos ni puntuación, espacios simples. `Soltero(a)` → `SOLTERO A`. */
    public static function normalize(?string $text): string
    {
        $text = mb_strtoupper(trim((string) $text), 'UTF-8');
        $text = strtr($text, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U', 'Ä' => 'A', 'Ë' => 'E', 'Ï' => 'I', 'Ö' => 'O',
        ]);
        // Marcas combinantes sueltas (texto pegado desde macOS en forma NFD).
        $text = preg_replace('/\p{Mn}+/u', '', $text);
        $text = preg_replace('/[^A-Z0-9]+/', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /** CATALOG_KEY de ESTADO CONYUGAL (1..6) para el texto de HIS, o null si no empata. */
    public function civilStatusKey(?string $text): ?string
    {
        $norm = self::normalize($text);
        $label = self::CIVIL_STATUS_SYNONYMS[$norm] ?? $norm;

        return $this->civilByName[$label] ?? null;
    }

    /** CATALOG_KEY (2 dígitos) de ENTIDAD FEDERATIVA (01..32) para el texto de HIS, o null. */
    public function stateKey(?string $text): ?string
    {
        $norm = self::stripPrefix(self::normalize($text), self::STATE_PREFIXES);
        if ($norm === '') {
            return null;
        }

        return self::STATE_SYNONYMS[$norm] ?? $this->stateByName[$norm] ?? null;
    }

    /**
     * CATALOG_KEY (3 dígitos) del MUNICIPIO dentro de la entidad `$stateKey` (relación EFE_KEY de la
     * guía, ID 27). Null si no empata o si el nombre corresponde a más de un municipio de esa entidad.
     */
    public function municipalityKey(string $stateKey, ?string $text): ?string
    {
        $norm = self::stripPrefix(self::normalize($text), self::MUNICIPALITY_PREFIXES);
        if ($norm === '') {
            return null;
        }
        $norm = self::MUNICIPALITY_SYNONYMS[$stateKey][$norm] ?? $norm;
        $keys = $this->municipalityByName[$stateKey][$norm] ?? [];

        return count($keys) === 1 ? $keys[0] : null;
    }

    /** Etiqueta oficial de ESTADO CONYUGAL por clave (para pruebas y trazabilidad). */
    public function civilStatusLabel(string $key): ?string
    {
        return $this->data['estado_conyugal'][$key] ?? null;
    }

    /** Nombre oficial de la entidad por clave. */
    public function stateName(string $key): ?string
    {
        return $this->data['entidades'][$key][0] ?? null;
    }

    /** Nombre oficial del municipio por entidad y clave. */
    public function municipalityName(string $stateKey, string $key): ?string
    {
        return $this->data['municipios'][$stateKey][$key] ?? null;
    }

    private static function stripPrefix(string $norm, array $prefixes): string
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($norm, $prefix) && strlen($norm) > strlen($prefix)) {
                return substr($norm, strlen($prefix));
            }
        }

        return $norm;
    }

    private static function expect(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new RuntimeException($message);
        }
    }
}
