<?php

namespace Database\Seeders;

use App\Models\MedicalCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Siembra los catálogos oficiales de diagnósticos que la instalación haya dejado en database/data/:
 * el CIE-10 (cie10.csv) y el CIE-11 (cie11.csv). Ninguno viene en el repositorio, por derechos de
 * terceros (ver THIRD-PARTY-NOTICES.md y el README, «Catálogos de diagnósticos»). Sin el archivo, el
 * seeder dice de dónde obtenerlo y sigue: la instalación funciona con los diagnósticos personales de
 * cada médico y con el catálogo CIE inicial de WardSeeder.
 *
 * Formato: CSV de dos columnas (código, título), UTF-8; un primer renglón de encabezado se ignora.
 * Idempotente: se salta si los dos catálogos ya están cargados (no toca diagnósticos PERSONAL).
 * Inserción por lotes.
 */
class MedicalCatalogsSeeder extends Seeder
{
    public const FILES = ['CIE10' => 'cie10.csv', 'CIE11' => 'cie11.csv'];

    /** Lo que se avisa cuando falta el archivo: por qué no viene y de dónde obtenerlo. */
    public const MISSING = [
        'CIE10' => 'MedicalCatalogsSeeder: el CIE-10 no viene en el repositorio (derechos de terceros); no se carga. '
            .'Obténgalo de la fuente oficial de su autoridad sanitaria o de la OMS/OPS, según su licencia, y déjelo '
            .'en database/data/cie10.csv (ver README, «Catálogos de diagnósticos»).',
        'CIE11' => 'MedicalCatalogsSeeder: el CIE-11 no viene en el repositorio (OMS, licencia CC BY-ND 3.0 IGO); no se carga. '
            .'Descárguelo de https://icd.who.int (archivo «SimpleTabulation-ICD-11-MMS-es»), conviértalo a CSV de dos '
            .'columnas (código, título) y déjelo en database/data/cie11.csv (ver README, «Catálogos de diagnósticos»).',
    ];

    /** Encabezados que se reconocen en el primer renglón y no se cargan como código. */
    private const HEADERS = ['code', 'codigo', 'código'];

    public function run(): void
    {
        foreach (self::FILES as $type => $file) {
            $path = database_path('data/'.$file);
            if (! is_file($path)) {
                $this->command?->warn(self::MISSING[$type]);

                continue;
            }

            if (MedicalCatalog::ofType($type)->whereNull('user_id')->exists()) {
                $this->command?->warn("MedicalCatalogsSeeder: {$type} ya cargado; no se repite.");

                continue;
            }

            $fh = fopen($path, 'r');
            $batch = [];
            $n = 0;
            $first = true;
            $now = now();
            while (($row = fgetcsv($fh)) !== false) {
                if (! isset($row[0], $row[1]) || $row[0] === '' || $row[1] === '') {
                    continue;
                }
                if ($first) {
                    $first = false;
                    if (in_array(mb_strtolower(trim($row[0], "\u{FEFF} ")), self::HEADERS, true)) {
                        continue;
                    }
                }
                $batch[] = [
                    'code' => mb_substr($row[0], 0, 50),
                    'description' => $row[1],
                    'type' => $type,
                    'user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 1000) {
                    DB::table('medical_catalogs')->insert($batch);
                    $n += count($batch);
                    $batch = [];
                }
            }
            if ($batch) {
                DB::table('medical_catalogs')->insert($batch);
                $n += count($batch);
            }
            fclose($fh);
            $this->command?->info("MedicalCatalogsSeeder: {$type} → {$n} códigos.");
        }
    }
}
