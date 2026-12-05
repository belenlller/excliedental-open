<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Usuarios de prueba por rol, uno por cada acceso rápido de la pantalla de inicio
 * (visibles solo con DEMO_QUICK_LOGIN=true). **Idempotente** (firstOrCreate por email).
 * Sin PHI. Contraseña conocida ('password'): una instalación con datos reales no debe
 * tener estas cuentas.
 */
class DemoUsersSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::first();
        if (! $branch) {
            return; // sin catálogo base no se siembra nada
        }

        // Un usuario por cada acceso rápido de la pantalla de login (Login.vue).
        // Emails y contraseña ('password') DEBEN coincidir con los botones de quickLogin.
        $users = [
            ['email' => 'admin@dental.test', 'name' => 'Admin del Sistema', 'role' => UserRole::ADMIN, 'pin' => '1010'],
            ['email' => 'medico@dental.test', 'name' => 'Dr. Médico Tratante', 'role' => UserRole::MEDICO, 'pin' => '3030'],
            ['email' => 'recepcion@dental.test', 'name' => 'Laura Recepción', 'role' => UserRole::RECEPCION, 'pin' => '5555'],
            ['email' => 'admin.caja@dental.test', 'name' => 'Ana Administrativo', 'role' => UserRole::ADMINISTRATIVO, 'pin' => '2020'],
            ['email' => 'tecnico@dental.test', 'name' => 'Tec. Carlos', 'role' => UserRole::TECNICO, 'pin' => '6666'],
            ['email' => 'captura@dental.test', 'name' => 'Capturista de Datos', 'role' => UserRole::CAPTURISTA, 'pin' => '7777'],
        ];

        foreach ($users as $u) {
            User::firstOrCreate(
                ['email' => $u['email']],
                [
                    'name' => $u['name'],
                    'password' => Hash::make('password'),
                    'role' => $u['role'],
                    'branch_id' => $branch->id,
                    'pin' => $u['pin'],
                    'show_kpis' => false,
                    'active' => true,
                ],
            );
        }
    }
}
