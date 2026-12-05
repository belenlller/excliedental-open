<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Models\Anesthesiologist;
use App\Models\AnesthesiaRecord;
use App\Models\Branch;
use App\Models\ClinicalPhoto;
use App\Models\Implant;
use App\Models\Material;
use App\Models\StudyMaterialConsumption;
use Illuminate\Support\Facades\Storage;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\Doctor;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\NursingRecord;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Prescription;
use App\Models\Quote;
use App\Models\Study;
use App\Models\StudyDiagnosis;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\SurgicalChecklist;
use App\Models\SurgicalNote;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Datos demo de un PROCEDIMIENTO QUIRÚRGICO con todos los documentos clínicos llenos,
 * para ver los impresos (membrete de la clínica) reales. SIN PHI: paciente ficticio.
 * Idempotente por el nombre del paciente demo.
 */
class DemoSurgicalDocsSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::first();
        if (! $branch) {
            return;
        }
        $payer = Payer::first();
        $doctor = Doctor::first();
        $user = User::where('email', 'medico@dental.test')->first() ?? User::first();
        // Tipo quirúrgico (catálogo QX): Rinoplastia funcional si existe.
        $type = StudyType::where('name', 'like', '%inoplastia%')->first() ?? StudyType::first();

        $patient = Patient::firstOrCreate(
            ['first_name' => 'Mariana', 'paternal_last_name' => 'Demo', 'maternal_last_name' => 'Quirúrgico'],
            [
                'gender' => 'F',
                'birth_date' => '1986-03-14',
                'state' => 'Chihuahua',
                'municipality' => 'Chihuahua',
                'phone_primary' => '5551000000',
                'civil_status' => 'Casada',
                'occupation' => 'Docente',
            ],
        );

        // Un solo procedimiento demo (idempotente: si ya tiene estudio, no duplica).
        $study = Study::where('patient_id', $patient->id)->first();
        if (! $study) {
            $study = Study::create([
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'payer_id' => $payer?->id,
                'doctor_id' => $doctor?->id,
                'study_date' => now()->subDay(),
                'status' => StudyStatus::PARA_ENTREGA,
                'notes' => 'Procedimiento DEMO para impresos (sin PHI).',
            ]);
            if ($type) {
                $study->studyTypes()->syncWithoutDetaching([$type->id]);
            }
        }

        $now = now()->subDay();

        // Equipo quirúrgico + quirófano (catálogos demo, idempotentes por nombre).
        $room = OperatingRoom::firstOrCreate(['name' => 'Quirófano 1'], ['branch_id' => $branch->id, 'code' => 'Q1', 'active' => true]);
        $surgeon = Surgeon::firstOrCreate(['name' => 'Dr. Aurelio Cirujano'], ['branch_id' => $branch->id, 'specialty' => 'Cirugía plástica y reconstructiva', 'active' => true]);
        $assistant = Surgeon::firstOrCreate(['name' => 'Dra. Helena Ayudante'], ['branch_id' => $branch->id, 'specialty' => 'Cirugía general', 'active' => true]);
        $anesth = Anesthesiologist::firstOrCreate(['name' => 'Dra. Paola Anestesia'], ['branch_id' => $branch->id, 'specialty' => 'Anestesiología', 'active' => true]);
        $instrumentista = Nurse::firstOrCreate(['name' => 'Enf. Mario Instrumentista'], ['branch_id' => $branch->id, 'specialty' => 'Instrumentación quirúrgica', 'active' => true]);
        $circulante = Nurse::firstOrCreate(['name' => 'Enf. Lucía Circulante'], ['branch_id' => $branch->id, 'specialty' => 'Enfermería quirúrgica', 'active' => true]);

        // Firmas autógrafas demo (PNG transparente con rúbrica) para empalmar en los impresos.
        if (function_exists('imagecreatetruecolor')) {
            $disk = config('filesystems.uploads_disk');
            $mkSig = function (string $name) {
                $im = imagecreatetruecolor(420, 130);
                imagealphablending($im, false);
                imagesavealpha($im, true);
                imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
                imagealphablending($im, true);
                $ink = imagecolorallocate($im, 27, 33, 59);
                imagestring($im, 5, 30, 48, $name, $ink);
                imagesetthickness($im, 2);
                imageline($im, 24, 86, 396, 82, $ink);
                ob_start(); imagepng($im); $d = ob_get_clean(); imagedestroy($im);
                return $d;
            };
            foreach ([[$surgeon, 'A. Cirujano'], [$anesth, 'P. Anestesia']] as [$staff, $sig]) {
                if (! $staff->signature_path) {
                    $sp = "signatures/demo-{$staff->getTable()}-{$staff->id}.png";
                    Storage::disk($disk)->put($sp, $mkSig($sig));
                    $staff->update(['signature_path' => $sp]);
                }
            }
        }

        // Cirugía DEMO (como la que crea AgendaQX) — habilita el panel quirúrgico de Lista de Trabajo.
        Surgery::firstOrCreate(['study_id' => $study->id], [
            'branch_id' => $branch->id,
            'patient_id' => $patient->id,
            'operating_room_id' => $room->id,
            'surgeon_id' => $surgeon->id,
            'assistant_surgeon_id' => $assistant->id,
            'anesthesiologist_id' => $anesth->id,
            'instrumentista_id' => $instrumentista->id,
            'circulante_id' => $circulante->id,
            'payer_id' => $payer?->id,
            'scheduled_start' => $now,
            'scheduled_end' => (clone $now)->addMinutes(90),
            'estimated_minutes' => 90,
            'status' => 'programada',
            'priority' => 'electiva',
            'asa' => 'II',
            'diagnosis_pre' => 'Desviación septal con obstrucción nasal',
            'procedure_planned' => 'Rinoplastia funcional con septoplastia',
            'anesthesia_type' => 'General balanceada',
            'created_by' => $user?->id,
        ]);

        // Fotografías clínicas demo (placeholders generados por GD) Pre-QX / Post-QX inmediato.
        if (function_exists('imagecreatetruecolor')) {
            $disk = config('filesystems.uploads_disk');
            $mkPng = function (string $label, array $rgb) {
                $im = imagecreatetruecolor(600, 600);
                imagefill($im, 0, 0, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
                imagestring($im, 5, 235, 290, $label, imagecolorallocate($im, 255, 255, 255));
                ob_start(); imagepng($im); $d = ob_get_clean(); imagedestroy($im);
                return $d;
            };
            foreach ([['pre_qx', 'PRE-QX', [19, 132, 115]], ['post_qx_inmediato', 'POST-QX', [27, 33, 59]]] as [$cat, $lbl, $rgb]) {
                if (! ClinicalPhoto::where('study_id', $study->id)->where('category', $cat)->exists()) {
                    $path = "photos/{$study->id}/demo-{$cat}.png";
                    Storage::disk($disk)->put($path, $mkPng($lbl, $rgb));
                    ClinicalPhoto::create([
                        'study_id' => $study->id, 'patient_id' => $patient->id, 'category' => $cat,
                        'path' => $path, 'original_name' => "{$cat}.png", 'mime' => 'image/png',
                        'captured_at' => $now, 'notes' => "Demo {$lbl}", 'uploaded_by' => $user?->id,
                    ]);
                }
            }
        }

        // Insumos consumidos demo (con costo) — para la Hoja de insumos / gasto quirúrgico.
        foreach ([
            ['Guantes estériles par', 'Par', 18.00, 6],
            ['Gasas estériles 10x10', 'Paquete', 12.50, 4],
            ['Sutura nylon 4-0', 'Pieza', 45.00, 3],
            ['Lidocaína 2% 50 ml', 'Frasco', 32.00, 1],
        ] as [$mname, $unit, $cost, $qty]) {
            $mat = Material::firstOrCreate(['name' => $mname], ['measure_unit' => $unit, 'cost' => $cost, 'active' => true]);
            StudyMaterialConsumption::firstOrCreate(
                ['study_id' => $study->id, 'material_id' => $mat->id],
                ['quantity' => $qty, 'recorded_by' => $user?->id],
            );
        }

        // Cotización demo (presupuesto previo al cobro). IVA 16% recalculado.
        if (! Quote::where('patient_id', $patient->id)->exists()) {
            $qItems = [
                ['description' => 'Rinoplastia funcional con septoplastia', 'quantity' => 1, 'unit_price' => 35000],
                ['description' => 'Valoración preanestésica', 'quantity' => 1, 'unit_price' => 1800],
            ];
            $qSub = collect($qItems)->sum(fn ($i) => $i['quantity'] * $i['unit_price']);
            $quote = Quote::create([
                'branch_id' => $branch->id,
                'patient_id' => $patient->id,
                'client_name' => trim(($patient->first_name ?? 'Mariana') . ' ' . ($patient->paternal_last_name ?? 'Demo')),
                'status' => 'enviada',
                'valid_until' => now()->addDays(30),
                'subtotal' => $qSub,
                'tax' => round($qSub * 0.16, 2),
                'total' => round($qSub * 1.16, 2),
                'notes' => 'Incluye honorarios médicos y derechos de quirófano. No incluye estudios de laboratorio.',
                'created_by' => $user?->id,
            ]);
            foreach ($qItems as $qi) {
                $quote->items()->create($qi + ['line_total' => $qi['quantity'] * $qi['unit_price']]);
            }
        }

        // Diagnósticos CIE del procedimiento (se imprimen en nota Qx / notas clínicas / receta).
        StudyDiagnosis::firstOrCreate(
            ['study_id' => $study->id, 'cie_code' => 'J34.2'],
            ['cie_title' => 'Desviación del tabique nasal', 'kind' => 'preop', 'is_primary' => true, 'created_by' => $user?->id],
        );
        StudyDiagnosis::firstOrCreate(
            ['study_id' => $study->id, 'cie_code' => 'CA0J.0'],
            ['cie_title' => 'Obstrucción nasal (CIE-11)', 'kind' => 'postop', 'is_primary' => false, 'created_by' => $user?->id],
        );

        // Costo del procedimiento (para estado de cuenta y reportes de utilidad/margen).
        StudyCost::firstOrCreate(
            ['study_id' => $study->id, 'study_type_id' => $type->id],
            ['price' => 35000, 'doctor_fee' => 12000, 'technician_fee' => 3000, 'material_cost' => 5000],
        );

        // Implantes/prótesis demo (trazabilidad serie/lote/caducidad).
        Implant::firstOrCreate(
            ['study_id' => $study->id, 'serial_number' => 'SN-DEMO-00123'],
            [
                'patient_id' => $patient->id,
                'description' => 'Implante mamario de silicón',
                'brand' => 'Mentor',
                'model' => 'MemoryGel 350cc',
                'lot_number' => 'L-2026-08',
                'expiry_date' => now()->addYears(4),
                'laterality' => 'bilateral',
                'quantity' => 2,
                'notes' => 'Colocación subglandular. Etiqueta en expediente físico.',
                'registered_by' => $user?->id,
            ],
        );

        // Hoja de anestesia
        AnesthesiaRecord::firstOrCreate(['study_id' => $study->id], [
            'anesthesiologist_id' => $anesth->id,
            'asa' => 'II',
            'mallampati' => 'I',
            'fasting_hours' => 8,
            'pre_assessment' => 'Paciente ASA II, vía aérea Mallampati I, ayuno de 8 h. Sin alergias conocidas. Apta para anestesia general balanceada.',
            'trans_events' => [
                ['time' => '08:10', 'event' => 'Inducción con propofol/fentanilo, sin incidentes'],
                ['time' => '08:25', 'event' => 'Intubación orotraqueal al primer intento'],
                ['time' => '09:40', 'event' => 'Emersión y extubación sin complicaciones'],
            ],
            'aldrete' => ['actividad' => 2, 'respiracion' => 2, 'circulacion' => 2, 'conciencia' => 2, 'saturacion' => 2],
            'aldrete_total' => 10,
            'discharge_fit' => true,
            'post_notes' => 'Recuperación sin eventos. Aldrete 10/10. Apta para alta a piso.',
            'finalized_at' => $now,
        ]);

        // Cirugía segura (checklist OMS)
        SurgicalChecklist::firstOrCreate(['study_id' => $study->id], [
            'sign_in' => ['identidad_confirmada' => true, 'sitio_marcado' => true, 'alergias' => false, 'via_aerea_dificil' => false],
            'time_out' => ['equipo_presentado' => true, 'profilaxis_antibiotica' => true, 'imagenes_disponibles' => true],
            'sign_out' => ['conteo_correcto' => true, 'etiquetado_muestras' => true, 'problemas_equipo' => false],
            'completed_at' => $now,
        ]);

        // Consentimiento informado
        ConsentForm::firstOrCreate(['study_id' => $study->id, 'type' => 'procedimiento'], [
            'patient_id' => $patient->id,
            'created_by' => $user?->id,
            'content' => "Yo, la paciente, declaro que se me ha explicado en lenguaje claro el procedimiento de rinoplastia funcional, sus objetivos, los beneficios esperados, los riesgos y posibles complicaciones (sangrado, infección, resultado estético no deseado), así como las alternativas de tratamiento. He tenido oportunidad de preguntar y mis dudas fueron resueltas. Autorizo libremente la realización del procedimiento y la administración de anestesia.",
            'witness' => 'Lic. Testigo Demo',
            'signed_at' => $now,
        ]);

        // Nota quirúrgica (postoperatoria)
        SurgicalNote::firstOrCreate(['study_id' => $study->id], [
            'created_by' => $user?->id,
            // Equipo alineado con el catálogo (mismos que la cirugía de AgendaQX).
            'surgeon_id' => $surgeon->id,
            'assistant_surgeon_id' => $assistant->id,
            'anesthesiologist_id' => $anesth->id,
            'instrumentista_id' => $instrumentista->id,
            'circulante_id' => $circulante->id,
            'surgeon' => $surgeon->name,
            'anesthesiologist' => $anesth->name,
            'assistants' => $assistant->name,
            'diagnosis_pre_op' => 'Desviación septal con obstrucción nasal',
            'diagnosis_post_op' => 'Desviación septal corregida',
            'operacion_planeada' => 'Rinoplastia funcional con septoplastia',
            'operacion_realizada' => 'Rinoplastia funcional con septoplastia',
            'surgery_time' => 90,
            'findings' => 'Desviación septal posterior derecha. Cornetes inferiores hipertróficos.',
            'procedure_description' => 'Bajo anestesia general, asepsia y antisepsia. Abordaje abierto. Resección de espolón septal, reposicionamiento del cartílago, turbinoplastia inferior bilateral. Hemostasia cuidadosa. Cierre por planos. Ferulización nasal.',
            'gauze_count' => 20,
            'bleeding_ml' => 50,
            'plan_postoperatorio' => 'Analgesia, antibiótico profiláctico, cabecera elevada, retiro de férula en 7 días.',
            'pronostico' => 'Bueno para la función y la vida.',
            'finalized_at' => $now,
        ]);

        // Notas clínicas: ingreso + evolución
        ClinicalNote::firstOrCreate(['study_id' => $study->id, 'type' => 'ingreso'], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 1, 'is_current' => true, 'version' => 1,
            'content' => 'Paciente femenina de 40 años que ingresa de forma programada para rinoplastia funcional. Niega comorbilidades. Signos vitales estables. Se realiza valoración preanestésica. Pendiente procedimiento quirúrgico.',
            'finalized_at' => $now,
        ]);
        ClinicalNote::firstOrCreate(['study_id' => $study->id, 'type' => 'evolucion'], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 2, 'is_current' => true, 'version' => 1,
            'content' => 'Postoperatorio inmediato sin complicaciones. Dolor controlado con analgesia. Tolera vía oral. Deambula sin dificultad. Se egresa con indicaciones por escrito.',
            'finalized_at' => $now,
        ]);
        // Nota de egreso estructurada (NOM-004 §8.9 + NOM-026)
        $egresoStructured = [
            'motivo_egreso' => 'Mejoría — alta a domicilio',
            'diagnosticos_finales' => 'Postoperada de rinoplastia funcional sin complicaciones.',
            'resumen_evolucion' => 'Evolución satisfactoria; recuperación anestésica completa (Aldrete 10/10), sin sangrado activo, tolera vía oral, deambula y micción espontánea.',
            'manejo_estancia' => 'Anestesia general balanceada, rinoseptumplastia funcional, analgesia y antibiótico IV, vigilancia en recuperación.',
            'problemas_pendientes' => 'Ninguno.',
            'plan_tratamiento' => 'Analgesia y antibiótico VO por 7 días según receta; cabecera elevada; no esfuerzos.',
            'recomendaciones' => 'Datos de alarma: sangrado abundante, fiebre >38.5°C, dificultad respiratoria — acudir de inmediato. Cita de retiro de férula en 7 días.',
            'acompanante' => 'Luis Pérez Gómez (esposo)',
            'pronostico' => 'Bueno para la vida y la función.',
        ];
        ClinicalNote::firstOrCreate(['study_id' => $study->id, 'type' => 'egreso'], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 3, 'is_current' => true, 'version' => 1,
            'structured' => $egresoStructured,
            'content' => collect($egresoStructured)->map(fn ($v, $k) => ucfirst(str_replace('_', ' ', $k)) . ': ' . $v)->implode("\n"),
            'finalized_at' => $now,
        ]);
        // Hoja de Ingreso/Admisión (NOM-004 + NOM-026)
        \App\Models\AdmissionRecord::firstOrCreate(['study_id' => $study->id], [
            'patient_id' => $patient->id,
            'admitted_at' => $now->copy()->subHours(6),
            'admission_type' => 'programada',
            'service' => 'Cirugía ambulatoria',
            'responsible_name' => 'Luis Pérez Gómez',
            'responsible_relationship' => 'Esposo',
            'responsible_phone' => '614 555 0134',
            'companion_name' => 'Luis Pérez Gómez',
            'companion_phone' => '614 555 0134',
            'emergency_contact_name' => 'María Gómez de Pérez',
            'emergency_contact_phone' => '614 555 0198',
            'belongings' => 'Teléfono celular y anillo entregados al esposo.',
            'rights_card_given' => true,
            'privacy_notice_given' => true,
            'admitted_by' => $user?->id,
            'finalized_at' => $now,
        ]);

        // Laboratorios preoperatorios (NOM-026): solicitud con resultados demo (uno anormal).
        if (! \App\Models\LabOrder::where('study_id', $study->id)->exists()) {
            $labOrder = \App\Models\LabOrder::create([
                'study_id' => $study->id, 'patient_id' => $patient->id,
                'ordered_by' => $user?->id, 'status' => 'parcial',
                'notes' => 'Estudios preoperatorios. Presentar resultados en admisión.',
            ]);
            $labOrder->items()->createMany([
                [
                    'test_key' => 'bh', 'test_name' => \App\Models\LabOrder::TESTS['bh']['name'], 'loinc' => '58410-2',
                    'status' => 'cargado', 'resulted_at' => $now->copy()->subDays(2), 'has_abnormal' => true,
                    'values' => [
                        ['label' => 'Hemoglobina', 'value' => '10.9', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16, 'abnormal' => true],
                        ['label' => 'Leucocitos', 'value' => '6.8', 'unit' => 'x10³/µL', 'ref_low' => 4.5, 'ref_high' => 11, 'abnormal' => false],
                        ['label' => 'Plaquetas', 'value' => '250', 'unit' => 'x10³/µL', 'ref_low' => 150, 'ref_high' => 450, 'abnormal' => false],
                    ],
                ],
                [
                    'test_key' => 'qs', 'test_name' => \App\Models\LabOrder::TESTS['qs']['name'], 'loinc' => '24323-8',
                    'status' => 'cargado', 'resulted_at' => $now->copy()->subDays(2),
                    'values' => [
                        ['label' => 'Glucosa', 'value' => '92', 'unit' => 'mg/dL', 'ref_low' => 70, 'ref_high' => 100, 'abnormal' => false],
                        ['label' => 'Creatinina', 'value' => '0.8', 'unit' => 'mg/dL', 'ref_low' => 0.6, 'ref_high' => 1.2, 'abnormal' => false],
                    ],
                ],
                ['test_key' => 'tiempos', 'test_name' => \App\Models\LabOrder::TESTS['tiempos']['name'], 'loinc' => '34528-0'],
                ['test_key' => 'ego', 'test_name' => \App\Models\LabOrder::TESTS['ego']['name'], 'loinc' => '24356-8'],
            ]);
        }

        // Alerta demo del motor de alertas (campana).
        \App\Models\Alert::firstOrCreate(['title' => 'Bienvenida al motor de alertas'], [
            'created_by' => $user?->id, 'severity' => 'info', 'kind' => 'sistema',
            'message' => 'Desde la campana puedes crear alertas manuales para un usuario o para todo el equipo.',
        ]);

        // Kárdex de enfermería + medicamentos
        $kardex = NursingKardex::firstOrCreate(['study_id' => $study->id], [
            'patient_id' => $patient->id,
            'diet' => 'Blanda, tolerancia progresiva',
            'notes' => 'Vigilar sangrado nasal. Cabecera a 30°.',
            'updated_by' => $user?->id,
        ]);
        if ($kardex->meds()->count() === 0) {
            foreach ([
                ['medication' => 'Ceftriaxona', 'dose' => '1 g', 'frequency' => 'c/12 h', 'route' => 'IV', 'schedule' => '08:00, 20:00'],
                ['medication' => 'Ketorolaco', 'dose' => '30 mg', 'frequency' => 'c/8 h', 'route' => 'IV', 'schedule' => '08:00, 16:00, 00:00'],
                ['medication' => 'Paracetamol', 'dose' => '1 g', 'frequency' => 'c/8 h', 'route' => 'VO', 'schedule' => '10:00, 18:00, 02:00'],
            ] as $m) {
                NursingKardexMed::create($m + [
                    'nursing_kardex_id' => $kardex->id,
                    'shift_morning' => true, 'shift_evening' => true, 'shift_night' => true,
                    'created_by' => $user?->id,
                ]);
            }
        }

        // Nota de enfermería (turno)
        NursingRecord::firstOrCreate(['study_id' => $study->id, 'shift' => 'matutino'], [
            'nurse_id' => $user?->id,
            'vitals' => ['ta' => '120/80', 'fc' => 76, 'fr' => 16, 'temp' => 36.5, 'spo2' => 98],
            'meds_administered' => [
                ['hora' => '08:00', 'medicamento' => 'Ceftriaxona 1 g IV'],
                ['hora' => '08:00', 'medicamento' => 'Ketorolaco 30 mg IV'],
            ],
            'liquids' => ['ingeridos' => 500, 'eliminados' => 400],
            'observations' => 'Paciente tranquila, sin sangrado activo. Apósito nasal limpio y seco.',
        ]);

        // Receta médica
        Prescription::firstOrCreate(['study_id' => $study->id, 'is_current' => true], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 1, 'version' => 1,
            'diagnosis' => 'Postoperatorio de rinoplastia funcional',
            'items' => [
                ['medicamento' => 'Amoxicilina/Clavulánico 875/125 mg', 'dosis' => '1 tableta', 'via' => 'VO', 'frecuencia' => 'cada 12 h', 'duracion' => '7 días'],
                ['medicamento' => 'Paracetamol 500 mg', 'dosis' => '1 tableta', 'via' => 'VO', 'frecuencia' => 'cada 8 h', 'duracion' => '5 días'],
                ['medicamento' => 'Naproxeno 250 mg', 'dosis' => '1 tableta', 'via' => 'VO', 'frecuencia' => 'cada 12 h', 'duracion' => '5 días'],
            ],
            'indications' => 'Reposo relativo 7 días. No sonarse la nariz. Cabecera elevada al dormir. Acudir a urgencias si hay sangrado abundante o fiebre. Cita de control en 7 días para retiro de férula.',
            'finalized_at' => $now,
        ]);
    }
}
