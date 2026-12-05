<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;
use Illuminate\Database\Seeder;

/**
 * Catálogo de equipos/salas (recurso de la agenda). **Idempotente**
 * (`firstOrCreate` por sucursal+nombre): seguro de correr en producción en cada
 * deploy (`SEED_CATALOGS=true`) sin duplicar. No inserta PHI.
 */
class EquipmentSeeder extends Seeder
{
    public function run(): void
    {
        // Códigos de modalidad de un catálogo de imagen: TOM=Tomografía, RES=Resonancia,
        // RAY=Rayos X, SON=Sonografía. (Los datos de demostración usan TAC/RM/RX/USG.)
        $rows = [
            // Sucursal Centro: parque completo
            ['branch' => 'Sucursal Centro', 'modality' => 'TOM', 'name' => 'TAC-1', 'sort' => 10],
            ['branch' => 'Sucursal Centro', 'modality' => 'RES', 'name' => 'RM-1',  'sort' => 20],
            ['branch' => 'Sucursal Centro', 'modality' => 'RAY', 'name' => 'RX-1',  'sort' => 30],
            ['branch' => 'Sucursal Centro', 'modality' => 'SON', 'name' => 'USG-1', 'sort' => 40],
            ['branch' => 'Sucursal Centro', 'modality' => 'SON', 'name' => 'USG-2', 'sort' => 50],
            // Sucursal Norte: parque reducido
            ['branch' => 'Sucursal Norte',  'modality' => 'RAY', 'name' => 'RX-1',  'sort' => 10],
            ['branch' => 'Sucursal Norte',  'modality' => 'SON', 'name' => 'USG-1', 'sort' => 20],
        ];

        // Match de sucursal tolerante a acentos/mayúsculas (un nombre capturado a mano puede
        // venir sin acentos o con otras mayúsculas).
        $branches = Branch::all();
        $norm = fn ($s) => strtolower(strtr(
            (string) $s,
            ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u'],
        ));

        foreach ($rows as $r) {
            $branch = $branches->first(fn ($b) => $norm($b->name) === $norm($r['branch']));
            $modality = Modality::where('code', $r['modality'])->first();

            // Si falta el catálogo base (sucursal/modalidad), no forzar nada.
            if (! $branch || ! $modality) {
                continue;
            }

            Equipment::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => $r['name']],
                [
                    'modality_id' => $modality->id,
                    'code' => $r['name'],
                    'capacity' => 1,
                    'sort_order' => $r['sort'],
                    'active' => true,
                ],
            );
        }
    }
}
