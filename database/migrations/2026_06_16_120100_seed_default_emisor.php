<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deja PREPARADO un emisor con el nombre de la clínica (config/branding.php), para que la pantalla
 * de Configuración de facturación tenga uno que editar. Datos fiscales, domicilio y CSD se capturan
 * después en /emisores. Idempotente: no hace nada si ya hay algún emisor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('emisores')->exists()) {
            return;
        }

        DB::table('emisores')->insert([
            'name' => (string) config('branding.name', 'Clínica dental'),
            'pais' => 'MEX',
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Sin reversa: el emisor pudo haberse editado con datos fiscales reales.
    }
};
