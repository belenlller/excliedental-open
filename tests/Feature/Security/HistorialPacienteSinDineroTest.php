<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL HISTORIAL DEL PACIENTE NO LLEVA DINERO NI LA FICHA COMPLETA.
 *
 * `GET /patients/history` alimenta la ventana «Historial de Estudios» de Pacientes, que muestra de cada
 * estudio la fecha, la unidad, los servicios, el costo y el estado. Antes devolvía además el modelo
 * completo del paciente (CURP, domicilio, teléfonos, correo) y los pagos de cada estudio (últimos
 * dígitos de tarjeta, banco, referencia) a cualquiera con la pantalla Pacientes, incluido personal
 * quirúrgico que no cobra. Datos ficticios, sin PHI.
 */
class HistorialPacienteSinDineroTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Patient, 1: Study} */
    private function pacienteConEstudioPagado(): array
    {
        $branch = Branch::create(['name' => 'Sucursal Demo']);
        $patient = Patient::create([
            'first_name' => 'Demo', 'paternal_last_name' => 'Ficticio', 'maternal_last_name' => 'Prueba',
            'curp' => 'FIPD900101MCHCRM05', 'address' => 'Calle Falsa 123',
            'birth_date' => '1990-01-01', 'gender' => 'F',
            'municipality' => 'MUNICIPIO DEMO', 'state' => 'ESTADO DEMO',
            'phone_primary' => '5550009999', 'email' => 'demo.ficticio@correo.invalid',
        ]);
        $type = StudyType::create(['modality_id' => Modality::create(['name' => 'Dental'])->id, 'name' => 'Profilaxis']);
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $branch->id,
            'payer_id' => Payer::create(['name' => 'Particular Demo'])->id,
            'study_date' => now(),
        ]);
        $study->studyTypes()->attach($type->id);
        $payment = Payment::create([
            'branch_id' => $branch->id,
            'collected_by' => User::factory()->create(['role' => UserRole::ADMINISTRATIVO, 'active' => true])->id,
            'payment_method' => 'credito',
            'card_last4' => '4242', 'card_bank' => 'Banco Demo', 'reference' => 'REF-DEMO-77',
            'subtotal' => 1000.00, 'tax' => 160.00, 'discount_amount' => 0.00, 'discount_type' => 'pesos',
            'total' => 1160.00,
        ]);
        $payment->studies()->attach($study->id);

        return [$patient, $study];
    }

    public function test_el_historial_no_devuelve_pagos_ni_la_ficha_completa(): void
    {
        [$patient, $study] = $this->pacienteConEstudioPagado();
        $recepcion = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true]);

        $response = $this->actingAs($recepcion)->getJson("/patients/history?id={$patient->id}")->assertOk();

        $json = $response->getContent();
        foreach (['4242', 'Banco Demo', 'REF-DEMO-77', 'card_last4', 'payments', 'FIPD900101MCHCRM05',
            'Calle Falsa', '5550009999', 'demo.ficticio@correo.invalid'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $json, "El historial devuelve «{$prohibido}».");
        }
    }

    public function test_el_historial_trae_lo_que_muestra_la_ventana(): void
    {
        [$patient, $study] = $this->pacienteConEstudioPagado();
        $recepcion = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true]);

        $this->actingAs($recepcion)->getJson("/patients/history?id={$patient->id}")
            ->assertOk()
            ->assertJsonPath('patient.id', $patient->id)
            ->assertJsonPath('patient.first_name', 'Demo')
            ->assertJsonPath('patient.paternal_last_name', 'Ficticio')
            ->assertJsonPath('studies.0.id', $study->id)
            ->assertJsonPath('studies.0.branch.name', 'Sucursal Demo')
            ->assertJsonPath('studies.0.study_types.0.name', 'Profilaxis')
            ->assertJsonStructure(['studies' => [['id', 'study_date', 'status', 'branch', 'study_types', 'total_price']]]);
    }

    public function test_sin_la_pantalla_pacientes_no_hay_historial(): void
    {
        [$patient] = $this->pacienteConEstudioPagado();
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);

        $this->actingAs($medico)->getJson("/patients/history?id={$patient->id}")->assertForbidden();
    }
}
