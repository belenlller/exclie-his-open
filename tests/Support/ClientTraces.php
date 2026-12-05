<?php

namespace Tests\Support;

/**
 * Detector de rastros de clientes por HUELLAS (sin la lista en claro).
 *
 * La prueba de rastros necesita saber qué nombres buscar, pero escribirlos aquí revelaría justo lo
 * que se quiere ocultar. Por eso el repositorio solo guarda la huella SHA-256 de cada término ya
 * normalizado (minúsculas, sin acentos, sin espacios ni signos), con una sal fija. La lista en claro
 * vive fuera del repositorio, con quien mantiene el producto.
 *
 * Cómo busca:
 *  - Parte el texto en palabras (letras y dígitos), separando también camelCase y el paso de letra a
 *    dígito: «ClinicaNorte», «clínica-norte» y «Clínica Norte» dan la misma secuencia.
 *  - COMPLETOS: una o varias palabras seguidas cuya unión normalizada es exactamente el término.
 *  - PREFIJOS_FRASE: el inicio de una o varias palabras seguidas («Clínica del Nor…»).
 *  - PREFIJOS_PALABRA: el inicio de una sola palabra escrita sin separadores («Ejemplom…»).
 *
 * Límite conocido: una huella no resiste un ataque de diccionario. Quien pruebe candidatos puede
 * confirmar un término corto o adivinable. Sirve para no publicar la lista, no para hacerla secreta.
 *
 * Para agregar un término: `php tools/rastros/huella.php completo "Nombre"` imprime su huella y su
 * longitud; se pegan aquí sin el texto.
 */
final class ClientTraces
{
    /** Sal fija: cambia todas las huellas si se cambia (hay que regenerarlas con tools/rastros/huella.php). */
    public const SAL = 'exclie-his-rastros-v1|';

    /** Palabras seguidas que se unen como máximo para comparar. */
    private const MAX_PALABRAS = 8;

    /** @var array<string, true> huella => true */
    private const COMPLETOS = [
        'af332ed2a4ee8b41649570cbce42a47e8461bdf93a7689abac7096856012007d' => true,
        '63a531f784dd351de1198586fd85e0e6e0eaa7027542227a0c0e9519384b4e77' => true,
        'c8c85c75f7ae939403eefeb8d8cd3028823f260dd31fe22596d9bc5c23e70772' => true,
        'f31715b9b662de7a6d8c8997700686604eb5a2173941113440b4fff1ebf77393' => true,
        'd9ebb147c2b1dbecddc8628151b32f2ecc5d63f43bd908fa2df8b20d7b47352a' => true,
        '6f103c6e4b7032d6ab83b03c74c6fc2167426d6b696436bb841d3cbf8244997c' => true,
        'b42ce9faeb2da017ee9a963177dc22793602091b19cd4c8246d2c400faf06424' => true,
        '57a5a64b4da5dbd1b10bc52dffaa3a05b87607bd5852d5b4c49a9fd41243f843' => true,
        'bbc1f67ac773d3d560ba2560172bab398bb67bedc62ab36992724b3415fd1ad9' => true,
        '9401f2138b44522904560bc9b75fe5de28f0ce0ba4bbce2ee628f7f26500d5bb' => true,
        '2a6a1ef5f89044af7de2cc616b76da3a807234504ebdb3334fd69e06192d4bfe' => true,
        'b96c7776c43256e309a53403ad46e6d9e973c2c4510df7c5ba971242e09889cf' => true,
        '027b87664b4fde9359670d69031541702b7a8164ce43ae0e167a61fcb02a2a73' => true,
        'fdc729394ef1be900ca988ee61b80cb328156ebe74f3b49d5bdb382e37c8b3de' => true,
        '80add527ef55abef9f71ab5342c75d2e18dd8055ab1bf49984f193d986f6549d' => true,
        '017c8df046bff6a872d90dca6a011b57d08f8f0c95657e8ebdc0623e8aab50df' => true,
        '736a640b29cadf365a1dc554aec3dc41b1c71b9485f3fc827fe65d30036d0501' => true,
        'd30b9e35b43a744c22753a68085dab00659ebbbc683fa0c7b5f642432bb22928' => true,
        '5f3a3c89ba4b483dc219884f8bfc2783e2c309b9ae5610fbb21f368fa4a20129' => true,
        '6dec0e6dc1d57851db0269b09da324a70a877ca9ac508b8bfffd17fc60e8d8e9' => true,
        '01df972d384218ad2b5b726c249d9d5b0033744e1edffbfb2105b8fe06a260b0' => true,
        '44955d140b970f9e233f29bcb7b0113c6eabae991dc0a847499f1adcf0b62368' => true,
        '7e8c4d2e751d998a1684fd57b2721eecf312f10d4d38668c774440e1f570fff9' => true,
        '0947d2bbcb07901a1825a44a4fb4bc8ecfaf8f3e8b648c85de97b217f0acccf6' => true,
        '0bfdd83cef4f7e56dd4f816c4456a5b0d4f689d1e6de4b338f6952e3ac639690' => true,
        '6d330bd3385297e5c42dae2206e7ed855eb1f7dac3950c6b74f8ac0941279281' => true,
        'fbe1ee77a991e29f0da3fe46dc5776f721ce64d8f5457825a7c6ad76af35f543' => true,
        '015bed3816e3f0773601cbb5cbfa196e863178fb036a54c5cd11add3ff55d615' => true,
        '93358224562cb277ce2a94c2a0dd1fdd1aa90deac83a056c3e4bbfabc5436104' => true,
        '60f13fb81442af57535e4b06bb3c75e4ba43364b37d1ecc93641f3fe55d88f2d' => true,
        '472605cf9696ce686ae7abf4e1c4c30f0f50329001e38b9d9867030dce6116d1' => true,
        '4739056e12156b3c9957b4553b95b8994c761dca952093be2fe6fa72691ecadd' => true,
        'b22abfd4ce254f7e45ac24a0994220a9ccd48a65585f83a57c2a9922e28ee562' => true,
        '33c21495104d0a30a35d201f2353e604ec959ecf25345d97113209c02d0ffbd9' => true,
        '93d996bb5719ffbbad2cfc2505f03f3004184b1906c20b6ca873f8cbd1d5ca55' => true,
        '3165572d1cd06cf7dcde6f5d48d62c524534d0172d2d3a25a51a447171daea36' => true,
        '2a06e9eeb075ae76182776fb8393db81a37c7ead9c0a43e8b0784ee72dd3a5e9' => true,
        '61867583b792b16ab4a0b7c576244259084bbab27cbdad10b9a61c5fc2bc8734' => true,
        'ebac0c6c54d9d1b4a842492b990f8958ba15b937e26a5b681626c3deb6d47498' => true,
        '74389cf643c01e0d791d8e6db1711f79a89de40bff2ebdf70014c036713eba55' => true,
        'c9b57b01a653c226ae11ebc8ab05f1f6a7ea0461b864498a25c190c1919099e9' => true,
        '393f8b9cc9d820bea5961e2ad53638336184ce69a46fcb7c9cddeba2b51abfe3' => true,
        '41cfbc724e3dc07831a06e0b39e40c4bd1b5a3af26b9375c0be4c21f04c40ee0' => true,
        '0d6288d2e887b14607461cf2eb6c3fabf39a30263c25cb56a1899a512240f2f4' => true,
        '4e551ad86453bb64a13584b3da99bc0a456963facef3b75da889dad67bad9476' => true,
        'a6eb8f3eb810f71365fd688f536b4a31831bbbaaef9350c6579a80620807fd94' => true,
        'e281e2d07b007e9cc08ff162c50345c1a127c1215c6479b5d8cc31f84b7c1afb' => true,
        'd17365c8b49249951a323f1fafc3ff40185adcccd896ba57c5ae0803e39a9b27' => true,
        'e5bdc92d75b342c36d148725cf78a92ea4d73dc3f8926c0ec9d867d024cac0b5' => true,
        'a9c98490948da91ac9bbb1cc49c386090cb9642d2bd6fe74bc4159a18d3b5836' => true,
        'df13fe9c03d195a6e1d6628c9e67b73ff5799ef40ae17075cc28738ce47e8dcf' => true,
        'ae42cfdc48e5bda711e97bffc571ed5edf1841e39741bb264ed450be44236e60' => true,
        '023381a8ad5806c5036aef566b23ae643c2dd20e1eb639e2f0628a400b130061' => true,
        '5e3b88e7b41717d1f9b90b10857c8d8139f1500b1abbdb0884c3f38ca6a80dfa' => true,
        'd39f08035e5b592f8a7820afa442648086675a66e26e59d41ac6172dccfc4bd1' => true,
        '87a489285203daeeb43f38826ccbc65cf34df915336954693c9e716bde6c418b' => true,
        '5396add60c28268ad493fafced908c684b6f2548e7393a773c4092919d8c0b8a' => true,
        'd4059d509ced7ab803c98ef2b3c435ebd07efbecf08f5158230724e332926c1f' => true,
        'dbfa58fd453fe15d5d10ee70676ae57260a04c3eaa131c756704d28d0c17f5ec' => true,
        '5527ae589064479d813d432190fa4ccb7074730d24f3a8e1ab606a994f6a1a42' => true,
        'f655d9f33e9aaa081ebb785c107f8772227a8e13a56b969d7c23ce1e4b8b6b94' => true,
        '63f625b0814651778f7b33c21e20629ec64d5bb1c8ac777651f507599386a410' => true,
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_FRASE = [
        18 => ['ca3eed89f285ae5a873d25c23403001c9c9ae38d18eb77eea5ba9bad44c72de3' => true],
        26 => ['9a2330f2a954fb67dc3bc3e36da50cdeb0b2fbb0eb1814a224c47be5af4c472e' => true],
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_PALABRA = [
        9 => ['d274735eb9d3b1373117c98d63770c9659ca36064ca4de251d5c808fd904e6e5' => true],
    ];

    /** @var array<int, true> longitudes (caracteres normalizados) de los términos completos; filtra antes de calcular huellas */
    private const LONGITUDES = [
        3 => true, 4 => true, 5 => true, 6 => true, 7 => true, 8 => true, 9 => true, 10 => true, 12 => true, 13 => true, 14 => true, 15 => true, 17 => true, 18 => true, 21 => true, 22 => true,
    ];

    /** Minúsculas y sin acentos (á → a, ñ → n, ü → u). */
    public static function fold(string $text): string
    {
        $text = mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_D);

            return (string) preg_replace('/\p{Mn}+/u', '', $text);
        }

        return strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c',
        ]);
    }

    /** Forma normalizada de un término: sin acentos, minúsculas y solo [a-z0-9]. */
    public static function normalize(string $term): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', self::fold($term));
    }

    /** Huella de un término ya escrito como se escribe («Clínica Norte»). */
    public static function fingerprint(string $term): string
    {
        return self::hash(self::normalize($term));
    }

    private static function hash(string $normalized): string
    {
        return hash('sha256', self::SAL.$normalized);
    }

    /**
     * Rastros en un texto. Devuelve «línea N: «texto»» por cada coincidencia (el texto es la forma
     * normalizada de lo que se encontró, para poder corregirlo); lista vacía si no hay.
     *
     * @return list<string>
     */
    public static function find(string $text): array
    {
        $hallazgos = [];
        $palabras = [];   // palabras normalizadas, en orden
        $lineas = [];     // línea de cada palabra
        $prefijos = self::PREFIJOS_PALABRA !== [];

        // Línea por línea para no cargar en memoria un arreglo por palabra (los archivos de bloqueo pesan).
        foreach (preg_split('/\n/', mb_scrub($text, 'UTF-8')) ?: [] as $numero => $linea) {
            if ($linea === '' || ! preg_match('/[\p{L}\p{N}]/u', $linea)) {
                continue;
            }
            // Separa camelCase y letra/dígito antes de normalizar: «ClinicaNorte» y «Clínica Norte» quedan iguales.
            $partida = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', ' ', $linea);
            preg_match_all('/[a-z0-9]+/', self::fold($partida), $m);
            foreach ($m[0] as $palabra) {
                $palabras[] = $palabra;
                $lineas[] = $numero + 1;
            }

            // Prefijos dentro de una sola palabra escrita sin separadores (sin partir camelCase).
            if ($prefijos) {
                preg_match_all('/[a-z0-9]+/', self::fold($linea), $m2);
                foreach ($m2[0] as $palabra) {
                    foreach (self::PREFIJOS_PALABRA as $l => $huellas) {
                        if (strlen($palabra) >= $l && isset($huellas[self::hash(substr($palabra, 0, $l))])) {
                            $hallazgos[] = self::donde($numero + 1, substr($palabra, 0, $l).'…');
                        }
                    }
                }
            }
        }

        // Una o varias palabras seguidas (pueden cruzar el salto de línea, como un nombre partido).
        $maxLongitud = max(array_merge(array_keys(self::LONGITUDES), array_keys(self::PREFIJOS_FRASE), [0]));
        $n = count($palabras);
        for ($i = 0; $i < $n; $i++) {
            $union = '';
            for ($j = $i; $j < $n && $j < $i + self::MAX_PALABRAS; $j++) {
                $antes = strlen($union);
                $union .= $palabras[$j];
                $largo = strlen($union);

                if (isset(self::LONGITUDES[$largo]) && isset(self::COMPLETOS[self::hash($union)])) {
                    $hallazgos[] = self::donde($lineas[$i], $union);
                }
                foreach (self::PREFIJOS_FRASE as $l => $huellas) {
                    if ($antes < $l && $l <= $largo && isset($huellas[self::hash(substr($union, 0, $l))])) {
                        $hallazgos[] = self::donde($lineas[$i], substr($union, 0, $l).'…');
                    }
                }
                if ($largo >= $maxLongitud) {
                    break;
                }
            }
        }

        return $hallazgos;
    }

    private static function donde(int $linea, string $encontrado): string
    {
        return 'línea '.$linea.': «'.$encontrado.'»';
    }
}
