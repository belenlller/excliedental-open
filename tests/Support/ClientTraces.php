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
    public const SAL = 'exclie-dental-rastros-v1|';

    /** Palabras seguidas que se unen como máximo para comparar. */
    private const MAX_PALABRAS = 8;

    /** @var array<string, true> huella => true */
    private const COMPLETOS = [
        '953d37ae8381fc23abe8519fdd08e091b72c93b748518b85adda64fd801a5abc' => true,
        '343b8e1d2e3ce283a4cdce7acf005fc7d367002d3abbc28b84689a948b619d5c' => true,
        '70ca704cfc0491c8128aee7fa6da465223fd8236dc44c4e9988757be9ac19865' => true,
        '1536b2300eee87a0d67104c2e25120d79a018d443f94daa42c29c963a1acdb67' => true,
        '952f32b9a92b7051b9d61242984c8320423f4658b9c8abb6b21f6e9a46940d0e' => true,
        '3fd4f2cc863c9adb60765d0ef1d87ac2e964a12eb6b31c6a0a0ad13f8cf12b0a' => true,
        '047a7934d81beb47746da37dad2720b91222de02fd617e3357e7e76453341647' => true,
        'f18159463bba401de53841e70d5edc503f76a56d2e5392d6129481d985699fda' => true,
        'eec4738d0b7832644218b2816acef9156ccaf05bbdae16698f128bc2f571d72b' => true,
        'b0c22c0d725938d6be0bc52f82f836f7b30d880a69461d0caeba33fac8170a8f' => true,
        'a240c178ca312cb1c13adbc3fe76cdcda1561f1fe7d1709cb6164ac32bdeb429' => true,
        '70949b7bff2c6bd5057f8441eae466afff90583467e9198179bf639e322bbb2a' => true,
        '16a98ab4721feb1f05c59592299287114684f169343ff4c3fac372aacd9e57ea' => true,
        'f2ac07c68d48ae2acfcfa68b7c2dd1994664def80fb4737c2a09b176a4d9b061' => true,
        'da758cc0a11e60a985d3f4f8409f045821917e4dbad6499f8fe656ef6201febe' => true,
        '6f59ce279190e1c8fe3db272ab43a47a7a91f423da33f33cc94ae3b8a4ed2efb' => true,
        '0714f7c16e3b937f89b6b3b45a5c2b954b991bc46ca9384957a9f66a1d35cba4' => true,
        '3083445f024cc8e84a509cbed743cc6de69bcc0f6ba25f140b128f2b086937ed' => true,
        '6f3a2fe639e69c25961cf83a500c646641c8bbcc3e7ebb7774b10b6dfb4d3779' => true,
        '0d9b09aa12b6dc02b12cb0debf6edb75758807149c278fb8d9c8d3cc1ea160a4' => true,
        '72036be375ebb5b0be1e6cac275c23af9f12f778684296dbd527f978847bfaa5' => true,
        '84ee147f1b50a3e63a0b82b37a83d777e891494b589c668de924ceef68a67bb8' => true,
        '4ebf0b4b06bc7020aedeb8cae4a921ab1ac70283b6d76d07c27fdebde2af9abf' => true,
        'aa1993c1e724d673f683f23d98c2c053bd8fb81a0b18ed1ad91c6dc280b62325' => true,
        'c8e026c33846d380a60393b3171d8a5e54f5a0af868620713d70c8318cfde0c7' => true,
        '9d4b61722c140b8577df69887069aff39d60ddcffeb652b7e2753b5eacb1c336' => true,
        '86b566ca0b359b5c4e5701ab05bb09e8a8143f8e7b01f3a1f402264a74fba852' => true,
        '21de7a01070e3a3aae48ae6bd0c97dc2657e3d24aa5d29a89c0340e37d5012c6' => true,
        '3ad14cbca07b816e0ab19670cf2be01d8df8ed7c9a10f26abacc8c571f1b8d2c' => true,
        'bd53072d8fd8e3578c3ce425e1f467546179f4b09d742ccf6b577ccafe410724' => true,
        'd49c4fe564d3a3664b983247345b40ed1ea896040463a8c0dd63feb54f9e1162' => true,
        '48ac33bacee5280437827d2a0cc90cfba7b3aae93c95458c3144a31458a567cc' => true,
        'ae39dcbde6afef1b2133a9330c76ae16c2bf21f239b861c11f20b782509b569c' => true,
        'c2130f10bd775c8e535c877a3b7559acaf6358bd92275b7b0fe5ea1980b74e2a' => true,
        '1f6cfe7b36c460bbc251a5054b4b4746a393f64dafd4c98aabd0f608eff3e4f2' => true,
        '273a965a19c7876185cd8779593a9bf24ca25ed0b36eb67d8bb95d3536c85aa0' => true,
        'acce868569d27c42ac05be979d4ce01e3552103d064562a94995354c79396ce8' => true,
        'cc9abb1a87c9b24c0d34461b5d2f32ccf5abe5e6d1c4c1f4de63d10f988121bc' => true,
        '572582551f93e1b5f68828af394b2fcc3efce41b414359ba2cc03288cc420678' => true,
        'e444467c47e097e6e04c950a9d4aa312a43e36d5ee2814ee0a6c52db6ffbdffd' => true,
        'c91fdf76a5703aa223e9c9f559d3a561c26e580a826889bca3291ce04a0ba4ed' => true,
        '8be5ea753f6049320795d5c939b54baed4a2e31e574d07fcdd0594e4a257b44b' => true,
        'f53c362bf39051db2d52fce8713eeb358b0388dfdb4ff1d34f64b75cd072f660' => true,
        '11f864da1e31bd49a171aad87965b6972175c258dc4f3a0be8ba89ec7860fbfc' => true,
        'a93dd0206a34c050984889ccd578e0ac17e379b944e59efed7893f2776464d7b' => true,
        'fde5551445805c759f4aa0fbd3b29b438f96aa11d18b099d3dd8c9b3d2e9a21e' => true,
        '1a3a8fe70ce18bd515fe903a2243084fb3c7e4ff737c3c22eb630c8b6f4f728a' => true,
        '29bf1e550797a4106b82bd1a801be064d7088e21692f559c40ed355a63c46e09' => true,
        'c5399031f13f80d32936b5d979e92f63c5f381482b4878e79412ad0e50ef159b' => true,
        '6a650846cf846a219090e361691091f76b8d3ab9d171e8927cbf14d7625e9b74' => true,
        'c3182bb0af14d4b16d45ea434aca84cd241062fa838cccf0c8cc9d75740a23cb' => true,
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_FRASE = [
        18 => ['29c9499ca4355397128401d6e80247669104565c23158ccab38048dc56e692e6' => true],
        26 => ['17511104d7739e3ec2aa7b4e3ce5debd40a09b6815e307a979e2d3febbb3428d' => true],
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_PALABRA = [
        9 => ['6f2b58adb166b317b8577b8697942f3ca187196428bb9bbcafb11b4277137515' => true],
    ];

    /** @var array<int, true> longitudes (caracteres normalizados) de los términos completos; filtra antes de calcular huellas */
    private const LONGITUDES = [
        3 => true, 4 => true, 5 => true, 6 => true, 7 => true, 8 => true, 9 => true, 10 => true, 12 => true, 13 => true, 14 => true, 15 => true, 17 => true, 18 => true, 20 => true, 44 => true,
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
