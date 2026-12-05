<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\StudyType;
use App\Models\PriceList;
use App\Models\User;
use App\Enums\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. Seed Branches (Sucursales)
        $centro = Branch::create([
            'name' => 'Sucursal Centro',
            'address' => 'Av. Principal 100, Centro',
        ]);

        $norte = Branch::create([
            'name' => 'Sucursal Norte',
            'address' => 'Calle Norte 200, Col. Industrial',
        ]);

        // 2. Seed Modalities (Modalidades)
        $tomografia = Modality::create(['name' => 'Tomografía', 'code' => 'TAC']);
        $rayosX = Modality::create(['name' => 'Rayos X', 'code' => 'RX']);
        $resonancia = Modality::create(['name' => 'Resonancia', 'code' => 'RM']);
        $ultranodido = Modality::create(['name' => 'Ultrasonido', 'code' => 'USG']);

        // 2.5 Equipos/Salas (recurso de la agenda) — seeder idempotente y reutilizable
        // en prod (SEED_CATALOGS=true). Usa los catálogos base recién creados.
        $this->call(EquipmentSeeder::class);

        // 3. Seed Payers (Dependencias)
        $publicoGeneral = Payer::create(['name' => 'Público en General']);
        $imss = Payer::create(['name' => 'IMSS']);
        $issste = Payer::create(['name' => 'ISSSTE']);
        $pensiones = Payer::create(['name' => 'Pensiones']);

        // 4. Seed Study Types (Tipos de Estudio)
        $studiesData = [
            [
                'modality_id' => $tomografia->id,
                'name' => 'TAC de Cráneo Simple',
                'price' => 2500.00,
            ],
            [
                'modality_id' => $tomografia->id,
                'name' => 'TAC de Abdomen',
                'price' => 3200.00,
            ],
            [
                'modality_id' => $rayosX->id,
                'name' => 'Radiografía de Tórax AP y Lateral',
                'price' => 450.00,
            ],
            [
                'modality_id' => $rayosX->id,
                'name' => 'Radiografía de Mano Comparativa',
                'price' => 400.00,
            ],
            [
                'modality_id' => $resonancia->id,
                'name' => 'Resonancia Magnética de Cerebro',
                'price' => 5500.00,
            ],
            [
                'modality_id' => $resonancia->id,
                'name' => 'Resonancia Magnética de Columna Lumbar',
                'price' => 5800.00,
            ],
            [
                'modality_id' => $ultranodido->id,
                'name' => 'Ultrasonido Abdominal Completo',
                'price' => 800.00,
            ],
            [
                'modality_id' => $ultranodido->id,
                'name' => 'Ultrasonido Obstétrico',
                'price' => 750.00,
            ],
        ];

        foreach ($studiesData as $data) {
            $studyType = StudyType::create([
                'modality_id' => $data['modality_id'],
                'name' => $data['name'],
                'is_interpretable' => true,
                'active' => true,
            ]);

            // Seed Price List for "Público en General"
            PriceList::create([
                'study_type_id' => $studyType->id,
                'payer_id' => $publicoGeneral->id,
                'price' => $data['price'],
            ]);
        }

        // 5. Seed Users (1 Admin, 1 Recepcionista, 1 Radiólogo, 1 Capturista)
        User::create([
            'name' => 'Andrés Administrador (Admin)',
            'email' => 'direccion@dental.test',
            'password' => Hash::make('password'),
            'role' => UserRole::ADMIN,
            'branch_id' => $centro->id,
            'pin' => '1111',
            'show_kpis' => true,
            'active' => true,
        ]);

        User::create([
            'name' => 'María Recepcionista',
            'email' => 'recep@dental.test',
            'password' => Hash::make('password'),
            'role' => UserRole::ADMINISTRATIVO,
            'branch_id' => $centro->id,
            'pin' => '2222',
            'show_kpis' => false,
            'active' => true,
        ]);

        User::create([
            'name' => 'Dr. Pedro Radiólogo',
            'email' => 'radiologo@dental.test',
            'password' => Hash::make('password'),
            'role' => UserRole::MEDICO,
            'branch_id' => $centro->id,
            'pin' => '3333',
            'show_kpis' => false,
            'active' => true,
        ]);

        User::create([
            'name' => 'Ana Capturista',
            'email' => 'capturista@dental.test',
            'password' => Hash::make('password'),
            'role' => UserRole::CAPTURISTA,
            'branch_id' => $centro->id,
            'pin' => '4444',
            'show_kpis' => false,
            'active' => true,
        ]);

        // Catálogo de modelos de IA con tarifas + paquetes de recarga (idempotentes).
        $this->call(AiModelsSeeder::class);
        $this->call(AiRechargePackagesSeeder::class);

        // Datos demo ricos (pacientes/estudios/cobros) para que dashboard y reportes se vean vivos.
        $this->call(DemoDataSeeder::class);

        // Usuarios de prueba por rol (Recepción, Técnico) — idempotente, sin PHI.
        $this->call(DemoUsersSeeder::class);

        // Catálogo quirúrgico multimodal (modalidad QX + servicios + BOM) — idempotente.
        $this->call(SurgicalCatalogSeeder::class);

        // Almacenes por sucursal (General + CEYE) — idempotente.
        $this->call(WarehouseSeeder::class);

        // Camas, carro rojo y catálogo CIE inicial — idempotente.
        $this->call(WardSeeder::class);

        // Catálogo CIE-10 + CIE-11 completo (medical_catalogs, bulk insert; skip si ya cargado).
        $this->call(MedicalCatalogsSeeder::class);

        // Catálogo dental base del odontograma (condiciones/procedimientos) — genérico, idempotente.
        $this->call(DentalCatalogSeeder::class);

        // Procedimiento quirúrgico DEMO con todos los documentos clínicos llenos
        // (para ver los impresos con el membrete de la clínica). Sin PHI, idempotente.
        $this->call(DemoSurgicalDocsSeeder::class);
    }
}
