<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\LegalDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LegalDocumentController extends Controller
{
    /**
     * Display the legal documents editor.
     */
    public function index(): Response
    {
        // Marca blanca: la identidad del responsable NUNCA se escribe en código ni en semillas; sale
        // de la marca configurable (config/branding.php), así la plantilla legal sembrada se instala
        // con el nombre de CADA clínica sin tocar código. El nombre legal se refiere después como
        // "el Responsable", neutro de marca y de contexto.
        //
        // Los textos sembrados son EJEMPLOS: cada instalación los sustituye por los suyos, revisados
        // por su asesor legal (el aviso de privacidad debe reflejar la ley vigente y, si la clínica usa
        // las funciones de IA, el tratamiento de datos por terceros que eso implica).
        $brand = \App\Support\Branding::name();

        // Default documents to ensure database has the required files
        $defaults = [
            [
                'code' => 'privacy_notice',
                'title' => 'Aviso de Privacidad',
                'content' => "Texto de ejemplo: cada instalación debe sustituirlo por su propio aviso de privacidad, revisado por su asesor legal y conforme a la ley vigente.\n\n".
                    "AVISO DE PRIVACIDAD INTEGRAL — {$brand}\n\n".
                    "RESPONSABLE. {$brand} (el \"Responsable\"), con domicilio en su unidad de atención, es responsable del tratamiento y protección de sus datos personales.\n\n".
                    "DATOS QUE RECABAMOS. Datos de identificación y contacto, y datos personales SENSIBLES de salud (antecedentes, diagnósticos, estudios, imágenes/fotografías clínicas, tratamientos y datos de facturación) necesarios para la atención médico-quirúrgica.\n\n".
                    "FINALIDADES PRIMARIAS. Prestación de servicios médicos y quirúrgicos, integración y conservación del expediente clínico (NOM-004, conservación mínima de 5 años), facturación y cobro, y cumplimiento de obligaciones legales y sanitarias.\n\n".
                    "FINALIDADES SECUNDARIAS (opcionales). Recordatorios de cita y comunicación institucional. Usted puede oponerse a éstas sin afectar la atención.\n\n".
                    "DATOS SENSIBLES. Por tratarse de datos de salud, su tratamiento requiere su CONSENTIMIENTO EXPRESO Y POR ESCRITO, que se recaba mediante el consentimiento informado correspondiente.\n\n".
                    "DERECHOS ARCO. Usted puede ejercer sus derechos de Acceso, Rectificación, Cancelación y Oposición (ARCO), así como revocar su consentimiento o limitar el uso/divulgación de sus datos, presentando su solicitud ante el área de Privacidad del Responsable. La cancelación procede salvo la información que deba conservarse por obligación legal (p. ej. el expediente clínico).\n\n".
                    "TRATAMIENTO CON INTELIGENCIA ARTIFICIAL. Si el Responsable usa servicios de inteligencia artificial de terceros como apoyo (por ejemplo, dictado de notas o lectura de una identificación), este aviso debe indicar qué datos se envían, a quién y para qué.\n\n".
                    "TRANSFERENCIAS. No transferimos sus datos a terceros sin su consentimiento, salvo las excepciones que prevé la ley (autoridades sanitarias, fiscales o judiciales).\n\n".
                    "Este aviso puede actualizarse; la versión vigente está disponible con el Responsable.",
            ],
            [
                'code' => 'terms_conditions',
                'title' => 'Términos y Condiciones',
                'content' => "Los servicios médicos y quirúrgicos brindados en {$brand} están sujetos a las políticas vigentes de cobro y de programación. Las cirugías y consultas programadas deben respetarse con puntualidad; las cancelaciones deben realizarse con la anticipación que indique el Responsable. La documentación clínica se entrega exclusivamente al paciente o a su representante legal debidamente acreditado, conforme a la NOM-004-SSA3 y la LFPDPPP.",
            ],
            [
                'code' => 'liability_release',
                'title' => 'Liberación de Responsabilidad',
                'content' => 'El paciente o su representante legal declara estar informado de la naturaleza, beneficios y riesgos del procedimiento quirúrgico y anestésico seleccionado, aceptando los riesgos inherentes e informando de manera veraz al personal médico y de enfermería sobre antecedentes, alergias y padecimientos relevantes, y asume el consentimiento informado debidamente firmado antes de la ejecución del procedimiento.',
            ],
            [
                'code' => 'patient_rights',
                'title' => 'Carta de los Derechos Generales de las y los Pacientes',
                'content' => "CARTA DE LOS DERECHOS GENERALES DE LAS Y LOS PACIENTES (CONAMED)\n\n".
                    "1. Recibir atención médica adecuada, con oportunidad y con personal calificado.\n".
                    "2. Recibir trato digno y respetuoso por parte del personal de salud.\n".
                    "3. Recibir información suficiente, clara, oportuna y veraz sobre su diagnóstico, pronóstico y tratamiento.\n".
                    "4. Decidir libremente sobre su atención.\n".
                    "5. Otorgar o no su consentimiento válidamente informado para procedimientos con riesgo (NOM-004-SSA3 §10).\n".
                    "6. Ser tratado con confidencialidad: la información de su estado de salud es confidencial y está protegida (LFPDPPP).\n".
                    "7. Contar con facilidades para obtener una segunda opinión.\n".
                    "8. Recibir atención médica en caso de urgencia.\n".
                    "9. Contar con un expediente clínico íntegro y veraz (NOM-004-SSA3), y acceder a un resumen clínico cuando lo solicite.\n".
                    "10. Ser atendido cuando se inconforme por la atención médica recibida (CONAMED / autoridades sanitarias).\n\n".
                    'Esta carta se entrega y explica al paciente en el momento de su admisión; su entrega queda registrada en la Hoja de Ingreso.',
            ]
        ];

        foreach ($defaults as $def) {
            LegalDocument::firstOrCreate(
                ['code' => $def['code']],
                [
                    'title' => $def['title'],
                    'content' => $def['content'],
                    'version' => 1,
                    'active' => true,
                ]
            );
        }

        $documents = LegalDocument::orderBy('title')->get();

        return Inertia::render('LegalDocuments', [
            'documents' => $documents,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Update an existing legal document.
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'content' => 'required|string',
            'title' => 'required|string|max:255',
            'active' => 'boolean',
        ]);

        $doc = LegalDocument::findOrFail($id);

        // Track changes and versioning
        $oldContent = $doc->content;
        $doc->title = $validated['title'];
        $doc->content = $validated['content'];
        $doc->active = $validated['active'] ?? true;

        if ($oldContent !== $doc->content) {
            $doc->version += 1; // Auto-increment clinical version auditing
        }

        $doc->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LEGAL_DOCUMENT_UPDATE',
            'description' => "Se actualizó el documento legal: {$doc->title} a la versión v{$doc->version}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Documento legal guardado correctamente.');
    }
}
