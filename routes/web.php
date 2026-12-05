<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PatientsController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\WorklistController;
use Illuminate\Support\Facades\Route;

// Authentication Routes
Route::get('/', [AuthController::class, 'showLoginForm'])->name('login');
Route::get('/login', [AuthController::class, 'showLoginForm']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// Recuperación de contraseña (password broker nativo). POSTs con throttle:6,1
// contra enumeración/abuso; la respuesta de solicitud es siempre neutra.
Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:6,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:6,1')->name('password.update');
});

// Portal público de resultados. Magic-link opaco, SIN sesión:
// consume los `result_tokens` emitidos por el staff (QR del PDF, correo, WhatsApp).
// throttle contra abuso/enumeración (mismo patrón que password.email); la respuesta
// del controlador es neutra ante token inexistente/expirado/usado. Ver ResultPortalController.
// Landing fija que el PDF imprime en su pie (route('results.portal')). Informativa: sin
// formulario de token (el autoservicio es la sub-meta 3, pendiente de diseño explícito).
Route::view('/resultados', 'results.portal')->name('results.portal');

Route::get('/resultados/{token}', [\App\Http\Controllers\ResultPortalController::class, 'show'])
    ->middleware('throttle:10,1')
    ->where('token', '[A-Za-z0-9]+')
    ->name('results.token');

// Portal público de verificación de integridad. SIN sesión.
// Comprueba que el "Folio de integridad" impreso en un documento clínico corresponde a un sello
// real y no alterado (NOM-004). PHI-safe: nunca revela paciente ni contenido. throttle anti-abuso.
// El folio no expira ni es de un solo uso (un impreso debe verificarse siempre): no consume tokens.
Route::get('/verificar/{folio?}', [\App\Http\Controllers\DocumentVerificationController::class, 'show'])
    ->middleware('throttle:20,1')
    ->where('folio', '[A-Za-z0-9]+')
    ->name('results.verify');

// Protected Routes (Required Auth middleware)
Route::middleware(['auth'])->group(function () {
    // Autocompletes (compartidos: agenda, agenda-qx, captura de procedimientos)
    Route::get('/patients/autocomplete', [PatientsController::class, 'autocomplete'])->name('patients.autocomplete');
    Route::get('/doctors/autocomplete', [PatientsController::class, 'autocompleteDoctors'])->name('doctors.autocomplete');

    // ── Catálogo dental ───────────────────────────────────────
    // Paleta de ítems chartables del odontograma. NO es PHI (nomenclatura genérica white-label), así
    // que no lleva policy de objeto; se gatea con la MISMA capacidad de escritura clínica que el alta
    // de eventos (least privilege: solo quien chartea necesita la paleta de códigos válidos).
    Route::get('/dental-catalog', [\App\Http\Controllers\DentalCatalogController::class, 'index'])->middleware('can:escribir-nota-clinica')->name('dental-catalog.index');
    // Mapa de dentición (piezas FDI válidas + región + superficies permitidas) para que la rejilla
    // del odontograma y su selector de superficie NO re-implementen assertValidFdi/isAnteriorFdi en
    // JS. NO es PHI (notación FDI universal); mismo gate de escritura clínica que la paleta.
    Route::get('/dental-catalog/teeth', [\App\Http\Controllers\OdontogramReferenceController::class, 'teeth'])->middleware('can:escribir-nota-clinica')->name('dental-catalog.teeth');

    // ── Odontograma ───────────────────────────────────────────
    // Log append-only por pieza; el estado vigente se DERIVA (nunca se cachea). Autorización a
    // nivel de OBJETO en el controlador (ToothEventPolicy) para cerrar el IDOR de PHI. La escritura
    // lleva además el gate de escritura clínica (defensa en profundidad).
    Route::get('/patients/{patient}/odontogram', [\App\Http\Controllers\OdontogramController::class, 'show'])->name('odontogram.show');
    Route::post('/patients/{patient}/odontogram/events', [\App\Http\Controllers\OdontogramController::class, 'store'])->middleware('can:escribir-nota-clinica')->name('odontogram.events.store');
    // Plan de tratamiento: procedimientos planificados + presupuesto server-side.
    Route::get('/patients/{patient}/odontogram/treatment-plan', [\App\Http\Controllers\OdontogramController::class, 'treatmentPlan'])->name('odontogram.treatment-plan');

    // ── Lista de Trabajo (Worklist) — pantalla operativa principal ──────────────
    // Recuperada del RIS de origen (se había quitado al separar el RIS).
    // Gate ver-worklist (sigue definido en AppServiceProvider). Vista menu.worklist.
    Route::middleware('can:ver-worklist')->group(function () {
        Route::get('/main', [WorklistController::class, 'index'])->name('worklist')->middleware('view:menu.worklist');
        Route::post('/studies', [WorklistController::class, 'store'])->name('studies.store')->middleware('cap:menu.worklist,crear');
        Route::put('/studies/{id}', [WorklistController::class, 'update'])->middleware(['can:editar', 'cap:menu.worklist,editar'])->name('studies.update');
        Route::post('/studies/{id}/deliver', [WorklistController::class, 'deliver'])->middleware('can:entregar-resultados')->name('studies.deliver');
        Route::get('/studies/{id}/result-link', [WorklistController::class, 'resultLink'])->name('studies.result-link');
    });

    // POS Checkout — solo quien cobra (admin/administrativo/capturista)
    Route::post('/payments', [PaymentController::class, 'store'])->middleware('can:cobrar')->name('payments.store');

    // Nota de venta / recibo imprimible de un pago
    Route::get('/payments/{id}/receipt', [PaymentController::class, 'receipt'])->name('payments.receipt');

    // Facturación CFDI — Recepción/Administración facturan.
    Route::middleware('can:facturar')->group(function () {
        Route::get('/facturas', [\App\Http\Controllers\InvoiceController::class, 'index'])->name('invoices.index')->middleware('view:menu.facturacion');
        Route::get('/clients', [\App\Http\Controllers\ClientController::class, 'index'])->name('clients.index');
        Route::post('/clients', [\App\Http\Controllers\ClientController::class, 'store'])->name('clients.store');
        Route::put('/clients/{client}', [\App\Http\Controllers\ClientController::class, 'update'])->middleware('can:editar')->name('clients.update');
        Route::post('/facturas/normal', [\App\Http\Controllers\InvoiceController::class, 'storeNormal'])->name('invoices.normal')->middleware('cap:menu.facturacion,crear');
        Route::get('/facturas/concentradora/pendientes', [\App\Http\Controllers\InvoiceController::class, 'pendingByPayer'])->name('invoices.pending');
        Route::post('/facturas/concentradora', [\App\Http\Controllers\InvoiceController::class, 'storeConcentradora'])->name('invoices.concentradora')->middleware('cap:menu.facturacion,crear');
        // Factura global de Público en General (cobros pagados sin factura, del día).
        Route::get('/facturas/global/pendientes', [\App\Http\Controllers\InvoiceController::class, 'globalPending'])->name('invoices.global.pending');
        Route::post('/facturas/global', [\App\Http\Controllers\InvoiceController::class, 'storeGlobal'])->name('invoices.global');
        Route::post('/facturas/{invoice}/cancelar', [\App\Http\Controllers\InvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::get('/facturas/{invoice}/pdf', [\App\Http\Controllers\InvoiceController::class, 'downloadPdf'])->name('invoices.pdf');
        Route::get('/facturas/{invoice}/xml', [\App\Http\Controllers\InvoiceController::class, 'downloadXml'])->name('invoices.xml');
        Route::post('/facturas/{invoice}/email', [\App\Http\Controllers\InvoiceController::class, 'email'])->name('invoices.email');
    });

    // Configuración de facturación (emisores/CSD autoservicio, motivos de descuento) — Admin/Administrativo.
    Route::middleware('can:gestionar-facturacion')->group(function () {
        Route::get('/emisores', [\App\Http\Controllers\EmisorController::class, 'index'])->name('emisores.index')->middleware('view:menu.config_facturacion');
        Route::put('/emisores/{emisor}', [\App\Http\Controllers\EmisorController::class, 'update'])->middleware(['can:editar','cap:menu.config_facturacion,editar'])->name('emisores.update');
        Route::post('/emisores/{emisor}/csd', [\App\Http\Controllers\EmisorController::class, 'uploadCsd'])->name('emisores.csd')->middleware('cap:menu.config_facturacion,editar');
        Route::get('/discount-reasons', [\App\Http\Controllers\DiscountReasonController::class, 'index'])->name('discount-reasons.index');
        Route::post('/discount-reasons', [\App\Http\Controllers\DiscountReasonController::class, 'store'])->name('discount-reasons.store');
        Route::put('/discount-reasons/{discountReason}', [\App\Http\Controllers\DiscountReasonController::class, 'update'])->middleware('can:editar')->name('discount-reasons.update');
        Route::delete('/discount-reasons/{discountReason}', [\App\Http\Controllers\DiscountReasonController::class, 'destroy'])->middleware('can:eliminar')->name('discount-reasons.destroy');
    });

    // Dashboard & KPIs
    Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');
    // Tablero modular: preferencia del usuario + defaults por rol (admin).
    Route::post('/dashboard/widgets', [\App\Http\Controllers\DashboardController::class, 'saveWidgets'])->name('dashboard.widgets');
    Route::post('/dashboard/widgets/reset', [\App\Http\Controllers\DashboardController::class, 'resetWidgets'])->name('dashboard.widgets.reset');
    Route::post('/configuracion/dashboard-defaults', [\App\Http\Controllers\DashboardController::class, 'saveRoleDefaults'])->name('dashboard.role-defaults');

    // Configuración: zona de usuario (correo/contraseña/rol), región y ajustes del sistema.
    // La página es visible para todo autenticado; región y sistema solo los edita el admin.
    Route::get('/configuracion', [\App\Http\Controllers\SettingsController::class, 'index'])->name('settings.index');
    Route::put('/configuracion/perfil', [\App\Http\Controllers\SettingsController::class, 'updateProfile'])->name('settings.profile');
    Route::put('/configuracion/contrasena', [\App\Http\Controllers\SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::put('/configuracion/region', [\App\Http\Controllers\SettingsController::class, 'updateRegion'])->name('settings.region');
    Route::put('/configuracion/sistema', [\App\Http\Controllers\SettingsController::class, 'updateSystem'])->name('settings.system');
    Route::put('/configuracion/procedimientos', [\App\Http\Controllers\SettingsController::class, 'updateProcedures'])->name('settings.procedures');
    // Empresa + Usuarios y permisos (solo admin; el controlador valida).
    Route::post('/configuracion/empresa', [\App\Http\Controllers\SettingsController::class, 'updateCompany'])->name('settings.company');
    Route::post('/configuracion/usuarios', [\App\Http\Controllers\SettingsController::class, 'storeUser'])->name('settings.users.store');
    Route::put('/configuracion/usuarios/{id}/permisos', [\App\Http\Controllers\SettingsController::class, 'saveUserPermissions'])->name('settings.users.permissions');
    Route::put('/configuracion/roles/permisos', [\App\Http\Controllers\SettingsController::class, 'saveRolePermissions'])->name('settings.roles.permissions');

    // Procedimientos (ex-Interpretaciones — multimodal: la interpretación radiológica
    // es un tipo de procedimiento; cirugía es otro) — matriz de pantalla
    Route::get('/procedimientos', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware('can:ver-interpretaciones')->name('procedures.index');
    Route::get('/interpretations', [\App\Http\Controllers\InterpretationController::class, 'index'])->middleware('can:ver-interpretaciones')->name('interpretations.index')->middleware('view:menu.interpretaciones');
    // Hospital Escuela: catálogo CIE + plantillas de reporte.
    // Autocomplete de pacientes (Meilisearch) para la bandeja médica — reusa el de recepción.
    Route::get('/interpretations/patients/search', [PatientsController::class, 'autocomplete'])->middleware('can:ver-interpretaciones')->name('interpretations.patients-search');
    Route::get('/medical-catalogs/search', [\App\Http\Controllers\MedicalCatalogController::class, 'search'])->middleware('can:ver-interpretaciones')->name('medical-catalogs.search');
    Route::post('/medical-catalogs', [\App\Http\Controllers\MedicalCatalogController::class, 'store'])->middleware('can:escribir-interpretacion')->name('medical-catalogs.store');
    Route::get('/report-templates', [\App\Http\Controllers\ReportTemplateController::class, 'index'])->middleware('can:ver-interpretaciones')->name('report-templates.index');
    Route::post('/report-templates', [\App\Http\Controllers\ReportTemplateController::class, 'store'])->middleware('can:escribir-interpretacion')->name('report-templates.store');
    Route::delete('/report-templates/{id}', [\App\Http\Controllers\ReportTemplateController::class, 'destroy'])->middleware('can:escribir-interpretacion')->name('report-templates.destroy');
    Route::post('/interpretations', [\App\Http\Controllers\InterpretationController::class, 'store'])->middleware('can:escribir-interpretacion')->name('interpretations.store');
    // Dictado inteligente: audio → Gemini transcribe + estructura en un solo paso (preview, no persiste).
    Route::post('/interpretations/dictate', [\App\Http\Controllers\InterpretationController::class, 'dictate'])->middleware(['can:escribir-interpretacion', 'ai.balance'])->name('interpretations.dictate');
    // El Residente: chat sobre el histórico completo del paciente.
    Route::post('/interpretations/resident-chat', [\App\Http\Controllers\InterpretationController::class, 'residentChat'])->middleware(['can:ver-interpretaciones', 'ai.balance'])->name('interpretations.resident-chat');

    // Informes médicos para aseguradoras: pantalla dividida (PDF oficial + dictado) por procedimiento.
    Route::middleware('can:ver-interpretaciones')->group(function () {
        Route::get('/interpretations/{study}/aseguradoras', [\App\Http\Controllers\InsuranceReportController::class, 'index'])->name('insurance-reports.index');
        Route::get('/insurance-templates/{aseguradoraKey}/pdf', [\App\Http\Controllers\InsuranceReportController::class, 'templatePdf'])->name('insurance-reports.template-pdf');
        Route::get('/insurance-reports/{report}/download', [\App\Http\Controllers\InsuranceReportController::class, 'download'])->name('insurance-reports.download');
    });
    Route::post('/interpretations/{study}/aseguradoras/dictate', [\App\Http\Controllers\InsuranceReportController::class, 'dictate'])->middleware(['can:escribir-interpretacion', 'ai.balance'])->name('insurance-reports.dictate');
    Route::post('/interpretations/{study}/aseguradoras/generate', [\App\Http\Controllers\InsuranceReportController::class, 'generate'])->middleware('can:escribir-interpretacion')->name('insurance-reports.generate');
    Route::post('/interpretations/{id}/approve', [\App\Http\Controllers\InterpretationController::class, 'approve'])->middleware('can:aprobar-interpretacion')->name('interpretations.approve');
    // Máquina de estados: el médico abre el estudio → AGENDADO→EN_PROCESO (silencioso, 204).
    Route::post('/studies/{study}/open', [\App\Http\Controllers\InterpretationController::class, 'open'])->middleware('can:ver-interpretaciones')->name('studies.open');
    // Cancelar estudio con motivo (admin/administrativo/recepción/técnico).
    Route::post('/studies/{study}/cancel', [\App\Http\Controllers\InterpretationController::class, 'cancel'])->middleware('can:cancelar-estudio')->name('studies.cancel');
    // Hospital Escuela: el maestro califica (0-100) la práctica del residente (doble interpretación).
    Route::post('/interpretations/{id}/grade', [\App\Http\Controllers\InterpretationController::class, 'grade'])->middleware('can:gestionar-docencia')->name('interpretations.grade');
    Route::get('/interpretations/{id}/pdf', [\App\Http\Controllers\InterpretationController::class, 'showPdf'])->middleware('can:ver-interpretaciones')->name('interpretations.pdf');
    // Envío del PDF de resultados al correo del paciente (solo reportes aprobados; queda en audit_log)
    Route::post('/interpretations/{id}/email', [\App\Http\Controllers\InterpretationController::class, 'sendEmail'])->middleware('can:ver-interpretaciones')->name('interpretations.email');

    // Impresión de documentos del procedimiento sobre el membrete de la clínica (PDF dompdf).
    Route::middleware('can:ver-interpretaciones')->prefix('studies/{id}/print')->name('proc.print.')->group(function () {
        $c = \App\Http\Controllers\ProcedureDocumentController::class;
        Route::get('anestesia', [$c, 'anesthesia'])->name('anestesia');
        Route::get('hoja-ingreso', [$c, 'admission'])->name('hoja-ingreso');
        Route::get('nota-egreso', [$c, 'discharge'])->name('nota-egreso');
        Route::get('cirugia-segura', [$c, 'checklist'])->name('cirugia-segura');
        Route::get('consentimiento', [$c, 'consent'])->name('consentimiento');
        Route::get('nota-quirurgica', [$c, 'surgicalNote'])->name('nota-quirurgica');
        Route::get('notas-clinicas', [$c, 'clinicalNotes'])->name('notas-clinicas');
        Route::get('kardex', [$c, 'kardex'])->name('kardex');
        Route::get('enfermeria', [$c, 'nursing'])->name('enfermeria');
        Route::get('receta', [$c, 'prescription'])->name('receta');
        Route::get('insumos', [$c, 'materials'])->name('insumos');
        Route::get('implantes', [$c, 'implants'])->name('implantes');
        Route::get('histopatologia/{pathologyStudy}', [$c, 'pathology'])->name('histopatologia');
        Route::get('histopatologia/{pathologyStudy}/etiqueta', [$c, 'pathologyLabel'])->name('histopatologia.etiqueta');
    });

    // Solicitud de Estudio Histopatológico + etiqueta de muestra — auditado (PHI).
    Route::middleware('can:ver-interpretaciones')->group(function () {
        $patc = \App\Http\Controllers\PathologyController::class;
        Route::post('/studies/{study}/pathology', [$patc, 'store'])->middleware('can:editar')->name('proc.pathology.store');
        Route::post('/pathology/{pathologyStudy}/status', [$patc, 'updateStatus'])->middleware('can:editar')->name('proc.pathology.status');
        Route::delete('/pathology/{pathologyStudy}', [$patc, 'destroy'])->middleware('can:eliminar')->name('proc.pathology.destroy');
    });

    // Trazabilidad de implantes/prótesis (serie/lote/caducidad) — auditado.
    Route::middleware('can:ver-interpretaciones')->group(function () {
        $ic = \App\Http\Controllers\ImplantController::class;
        Route::get('/studies/{study}/implants', [$ic, 'index'])->name('proc.implants.index');
        Route::post('/studies/{study}/implants', [$ic, 'store'])->middleware('can:editar')->name('proc.implants.store');
        Route::delete('/implants/{implant}', [$ic, 'destroy'])->middleware('can:eliminar')->name('proc.implants.destroy');
    });

    // Fotografías clínicas (Pre-QX / Post-QX inmediato / Seguimiento) — dato sensible, servidas
    // por controlador (privado, GCS-ready) con bitácora de acceso PHI. Requiere consentimiento.
    Route::middleware('can:ver-interpretaciones')->group(function () {
        $pc = \App\Http\Controllers\ClinicalPhotoController::class;
        Route::get('/studies/{study}/photos', [$pc, 'index'])->name('proc.photos.index');
        Route::post('/studies/{study}/photos', [$pc, 'store'])->middleware('can:editar')->name('proc.photos.store');
        Route::get('/photos/{photo}/file', [$pc, 'file'])->name('photos.file');
        Route::delete('/photos/{photo}', [$pc, 'destroy'])->middleware('can:eliminar')->name('photos.destroy');
    });

    // Documentación clínica del procedimiento (anestesia, checklist, consentimientos, enfermería)
    Route::middleware('can:ver-interpretaciones')->group(function () {
        Route::put('/studies/{id}/anesthesia', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertAnesthesia'])->middleware('can:editar')->name('procedures.anesthesia');
        // Hoja de Ingreso/Admisión (NOM-004 + NOM-026): la captura recepción/admisión.
        Route::put('/studies/{id}/admission', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertAdmission'])->middleware('can:editar')->name('procedures.admission');
        Route::put('/studies/{id}/checklist', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertChecklist'])->middleware('can:editar')->name('procedures.checklist');
        Route::post('/studies/{id}/consents', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeConsent'])->middleware('can:editar')->name('procedures.consents.store');
        Route::post('/consents/{id}/sign', [\App\Http\Controllers\ProcedureClinicalController::class, 'signConsent'])->middleware('can:editar')->name('procedures.consents.sign');
        Route::post('/studies/{id}/nursing', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeNursing'])->middleware('can:editar')->name('procedures.nursing');
        Route::put('/studies/{id}/materials', [\App\Http\Controllers\ProcedureClinicalController::class, 'syncMaterials'])->middleware('can:editar')->name('procedures.materials');
        Route::put('/studies/{id}/surgical-note', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertSurgicalNote'])->middleware('can:escribir-nota-clinica')->name('procedures.surgical-note');
        // Diagnósticos CIE + cama del paciente
        Route::post('/studies/{id}/diagnoses', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeDiagnosis'])->middleware('can:editar')->name('procedures.diagnoses.store');
        Route::delete('/diagnoses/{id}', [\App\Http\Controllers\ProcedureClinicalController::class, 'destroyDiagnosis'])->middleware('can:eliminar')->name('procedures.diagnoses.destroy');
        Route::post('/studies/{id}/bed', [\App\Http\Controllers\ProcedureClinicalController::class, 'assignBed'])->middleware('can:editar')->name('procedures.bed.assign');
        Route::delete('/studies/{id}/bed', [\App\Http\Controllers\ProcedureClinicalController::class, 'releaseBed'])->middleware('can:editar')->name('procedures.bed.release');
        // Expediente Quirúrgico (flag propio): notas NOM-004 por estudio + recetas médicas.
        Route::post('/studies/{id}/clinical-note', [\App\Http\Controllers\ProcedureClinicalController::class, 'storeClinicalNote'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica'])->name('procedures.clinical-note');
        Route::put('/studies/{id}/prescription', [\App\Http\Controllers\ProcedureClinicalController::class, 'upsertPrescription'])->middleware(['feature.expediente_qx', 'can:escribir-nota-clinica'])->name('procedures.prescription');
        // Kárdex de Enfermería (MAR)
        Route::middleware(['feature.expediente_qx', 'can:editar'])->group(function () {
            Route::put('/studies/{id}/kardex', [\App\Http\Controllers\ProcedureClinicalController::class, 'saveKardex'])->name('procedures.kardex.save');
            Route::post('/studies/{id}/kardex/med', [\App\Http\Controllers\ProcedureClinicalController::class, 'addKardexMed'])->name('procedures.kardex.med');
            Route::post('/kardex-meds/{id}/toggle', [\App\Http\Controllers\ProcedureClinicalController::class, 'toggleKardexMed'])->name('procedures.kardex.toggle');
            Route::delete('/kardex-meds/{id}', [\App\Http\Controllers\ProcedureClinicalController::class, 'destroyKardexMed'])->name('procedures.kardex.destroy');
        });
        Route::get('/cie/search', [\App\Http\Controllers\WardController::class, 'searchCie'])->name('cie.search');
        // Laboratorios / estudios preoperatorios (NOM-026): solicitud + resultados externos.
        Route::post('/studies/{id}/lab-orders', [\App\Http\Controllers\LabOrderController::class, 'store'])->middleware('can:editar')->name('labs.store');
        Route::post('/lab-items/{item}/result', [\App\Http\Controllers\LabOrderController::class, 'result'])->middleware('can:editar')->name('labs.result');
        Route::delete('/lab-orders/{labOrder}', [\App\Http\Controllers\LabOrderController::class, 'destroy'])->middleware('can:eliminar')->name('labs.destroy');
        Route::get('/lab-orders/{labOrder}/print', [\App\Http\Controllers\LabOrderController::class, 'print'])->name('labs.print');
    });

    // Catalogs (Services, Payers, Users) — solo gestión administrativa
    Route::middleware('can:gestionar-catalogos')->group(function () {
        Route::get('/catalogs', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.index')->middleware('view:menu.catalogos');
        Route::get('/servicios', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.services');
        Route::get('/dependencias', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.payers');
        Route::get('/u', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalogs.users');
        Route::post('/catalogs/services', [\App\Http\Controllers\CatalogController::class, 'storeService'])->name('catalogs.services.store');
        Route::post('/catalogs/payers', [\App\Http\Controllers\CatalogController::class, 'storePayer'])->name('catalogs.payers.store');
        Route::post('/catalogs/equipment', [\App\Http\Controllers\CatalogController::class, 'storeEquipment'])->name('catalogs.equipment.store');
        Route::post('/catalogs/branches', [\App\Http\Controllers\CatalogController::class, 'storeBranch'])->name('catalogs.branches.store');
        Route::delete('/catalogs/branches/{branch}', [\App\Http\Controllers\CatalogController::class, 'destroyBranch'])->middleware('can:eliminar')->name('catalogs.branches.destroy');
        // Alta/edición de usuarios y PINs: SOLO admin (cierre de auditoría: con solo
        // 'gestionar-catalogos', Administrativo/Capturista podían crear usuarios con rol
        // Admin o re-asignar PINs de cobro → escalada de privilegios).
        Route::post('/catalogs/users', [\App\Http\Controllers\CatalogController::class, 'storeUser'])->middleware('can:es-admin')->name('catalogs.users.store');
        Route::post('/catalogs/users/{id}/pin', [\App\Http\Controllers\CatalogController::class, 'updatePin'])->middleware('can:es-admin')->name('catalogs.users.pin');
        // Catálogo de Quirófanos (recurso AgendaQX) — solo si el módulo de quirófanos está activo.
        Route::post('/catalogs/operating-rooms', [\App\Http\Controllers\CatalogController::class, 'storeOperatingRoom'])
            ->middleware('feature.quirofano')->name('catalogs.operating-rooms.store');
        // Catálogos SEPARADOS de personal quirúrgico (cirujanos/anestesiólogos/enfermeras).
        Route::post('/catalogs/staff', [\App\Http\Controllers\CatalogController::class, 'storeStaff'])
            ->middleware('feature.quirofano')->name('catalogs.staff.store');
        // Médicos tratantes (catálogo Doctor) con firma autógrafa.
        Route::post('/catalogs/doctors', [\App\Http\Controllers\CatalogController::class, 'storeDoctor'])->name('catalogs.doctors.store');
        Route::get('/catalogs/doctors/{id}/signature', [\App\Http\Controllers\CatalogController::class, 'doctorSignature'])->name('catalogs.doctors.signature');
        // Preview de la firma autógrafa del personal quirúrgico.
        Route::get('/catalogs/staff/{type}/{id}/signature', [\App\Http\Controllers\CatalogController::class, 'staffSignature'])
            ->name('catalogs.staff.signature');
    });

    // Finances — solo gestión administrativa
    Route::middleware('can:ver-finanzas')->group(function () {
        Route::get('/finances', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.index')->middleware('view:menu.finanzas');
        Route::post('/finances/accounts', [\App\Http\Controllers\FinanceController::class, 'storeBankAccount'])->name('finances.accounts.store');
        Route::post('/finances/entries', [\App\Http\Controllers\FinanceController::class, 'storeEntry'])->name('finances.entries.store');
    });

    // Corte de caja por cajero (cada quien imprime el suyo; admin/recepción ven todos + maestro).
    Route::middleware('can:ver-corte')->group(function () {
        Route::get('/corte', [\App\Http\Controllers\CorteController::class, 'index'])->name('corte.index')->middleware('view:menu.corte');
    });

    // Reports (Directivo, Modalidades, Corte de Caja, Sabana)
    Route::middleware('can:ver-reportes')->group(function () {
        Route::get('/reports', [\App\Http\Controllers\ReportController::class, 'index'])->name('reports.index')->middleware('view:menu.reportes');
        Route::get('/reports/export', [\App\Http\Controllers\ReportController::class, 'export'])->name('reports.export');
    });

    // Captura asistida por IA: foto de identificación → borrador de datos del paciente. Solo quien da de
    // alta pacientes (Gate `capturar-identificacion`), antes de revisar saldo o llamar al proveedor.
    Route::post('/patients/scan-id', [\App\Http\Controllers\AiCaptureController::class, 'scanPatientId'])
        ->middleware(['can:capturar-identificacion', 'ai.balance'])->name('patients.scan-id');

    // Dictado inteligente GENÉRICO: audio + esquema de campos de cualquier sección → valores por campo.
    // Disponible en todo el sistema (cualquier autenticado con saldo); el front declara los campos.
    Route::post('/ai/dictate-form', [\App\Http\Controllers\AiDictationController::class, 'dictateForm'])
        ->middleware('ai.balance')->name('ai.dictate-form');

    // Créditos de IA (panel: saldo, resumen de uso, recarga). Vista → Admin + Capturista
    // (antes la ruta quedaba abierta a cualquier autenticado). Las recargas (dinero) → solo Admin.
    Route::middleware('can:ver-creditos')->group(function () {
        Route::get('/ai-credits', [\App\Http\Controllers\AiCreditController::class, 'index'])->name('ai-credits.index')->middleware('view:menu.creditos');
    });
    Route::post('/ai-credits/recharge', [\App\Http\Controllers\AiCreditController::class, 'rechargeManual'])->middleware('can:es-admin')->name('ai-credits.recharge');
    Route::post('/ai-credits/stripe-intent', [\App\Http\Controllers\AiCreditController::class, 'createStripeIntent'])->middleware('can:es-admin')->name('ai-credits.stripe-intent');

    // Patients & Clinical History — matriz de pantalla
    Route::middleware('can:ver-pacientes')->group(function () {
        Route::get('/patients', [\App\Http\Controllers\PatientsController::class, 'index'])->name('patients.index')->middleware('view:menu.pacientes');
        Route::post('/patients', [\App\Http\Controllers\PatientsController::class, 'store'])->name('patients.store')->middleware('cap:menu.pacientes,crear');
        Route::get('/patients/history', [\App\Http\Controllers\PatientsController::class, 'history'])->name('patients.history');

        // Estado de cuenta por paciente (read-only, impreso).
        Route::get('/patients/{patient}/statement', [\App\Http\Controllers\PatientStatementController::class, 'print'])->name('patients.statement');

        // Export de portabilidad de datos (ARCO / LFPDPPP) — JSON consolidado, auditado.
        Route::get('/patients/{patient}/export', [\App\Http\Controllers\ArcoController::class, 'exportPatient'])->name('patients.export');

        // "Seguimientos Activos": pines por-usuario servidos al atajo global del header.
        // Ownership por user_id en el controlador (sin IDOR); `store` autoriza PatientPolicy::view.
        Route::get('/pinned-patients', [\App\Http\Controllers\PinnedPatientsController::class, 'index'])->name('pinned.index');
        Route::post('/pinned-patients/{patient}', [\App\Http\Controllers\PinnedPatientsController::class, 'store'])->name('pinned.store');
        Route::patch('/pinned-patients/{pinnedPatient}', [\App\Http\Controllers\PinnedPatientsController::class, 'update'])->name('pinned.update');
        Route::delete('/pinned-patients/{pinnedPatient}', [\App\Http\Controllers\PinnedPatientsController::class, 'destroy'])->name('pinned.destroy');

        // Expediente clínico (multimodal): resumen, antecedentes, notas, adjuntos
        Route::get('/patients/{id}/expediente', [\App\Http\Controllers\ExpedienteController::class, 'show'])->name('expediente.show');
        Route::post('/patients/{id}/allergies', [\App\Http\Controllers\ExpedienteController::class, 'storeAllergy'])->name('expediente.allergies.store');
        Route::delete('/allergies/{id}', [\App\Http\Controllers\ExpedienteController::class, 'destroyAllergy'])->middleware('can:eliminar')->name('expediente.allergies.destroy');
        Route::post('/patients/{id}/antecedents', [\App\Http\Controllers\ExpedienteController::class, 'storeAntecedent'])->name('expediente.antecedents.store');
        Route::delete('/antecedents/{id}', [\App\Http\Controllers\ExpedienteController::class, 'destroyAntecedent'])->middleware('can:eliminar')->name('expediente.antecedents.destroy');
        Route::post('/patients/{id}/files', [\App\Http\Controllers\ExpedienteController::class, 'storeFile'])->name('expediente.files.store');
        Route::get('/clinical-files/{id}', [\App\Http\Controllers\ExpedienteController::class, 'downloadFile'])->name('expediente.files.download');
    });

    // Notas clínicas: solo médicos/admin (NOM-004). FUERA del grupo ver-pacientes:
    // el médico escribe notas quirúrgicas desde Procedimientos aunque no vea Pacientes.
    Route::post('/patients/{id}/notes', [\App\Http\Controllers\ExpedienteController::class, 'storeNote'])->middleware('can:escribir-nota-clinica')->name('expediente.notes.store');
    // Impreso de una nota del expediente (historia clínica, referencia/traslado…) — PHI auditado.
    Route::get('/clinical-notes/{id}/print', [\App\Http\Controllers\ExpedienteController::class, 'printNote'])->name('expediente.notes.print');
    Route::post('/clinical-notes/{id}/finalize', [\App\Http\Controllers\ExpedienteController::class, 'finalizeNote'])->middleware('can:escribir-nota-clinica')->name('expediente.notes.finalize');

    // Alta rápida de paciente (usada por AgendaQX y otros formularios de alta).
    Route::post('/patients/quick', [\App\Http\Controllers\PatientsController::class, 'quickStore'])->name('patients.quick');

    // AgendaQX — agenda exclusiva de QUIRÓFANOS (módulo quirúrgico). Gateada por el feature flag
    // `quirofano_enabled` + can:ver-agenda-qx (recepción/admin + médicos cirujanos).
    Route::middleware(['feature.quirofano', 'can:ver-agenda-qx'])->group(function () {
        Route::get('/agenda-qx', [\App\Http\Controllers\AgendaQxController::class, 'index'])->name('agendaqx.index')->middleware('view:menu.agenda_qx');
        Route::get('/agenda-qx/events', [\App\Http\Controllers\AgendaQxController::class, 'events'])->name('agendaqx.events');
        Route::get('/agenda-qx/reportes', [\App\Http\Controllers\AgendaQxController::class, 'reports'])->name('agendaqx.reports');
        // Bitácora/Libro de quirófano imprimible (verificación COFEPRIS) — PHI auditado.
        Route::get('/agenda-qx/bitacora', [\App\Http\Controllers\AgendaQxController::class, 'printLog'])->name('agendaqx.bitacora');
        Route::post('/agenda-qx/surgeries', [\App\Http\Controllers\AgendaQxController::class, 'store'])->name('agendaqx.store')->middleware('cap:menu.agenda_qx,crear');
        Route::post('/agenda-qx/surgeries/{surgery}/confirm', [\App\Http\Controllers\AgendaQxController::class, 'confirm'])->middleware('can:editar')->name('agendaqx.confirm');
        Route::post('/agenda-qx/surgeries/{surgery}/times', [\App\Http\Controllers\AgendaQxController::class, 'times'])->middleware('can:editar')->name('agendaqx.times');
        Route::post('/agenda-qx/surgeries/{surgery}/status', [\App\Http\Controllers\AgendaQxController::class, 'updateStatus'])->middleware('can:editar')->name('agendaqx.status');
    });

    // Motor de alertas: campana de la topbar (JSON) + alertas manuales entre usuarios.
    Route::get('/alerts', [\App\Http\Controllers\AlertController::class, 'index'])->name('alerts.index');
    Route::post('/alerts', [\App\Http\Controllers\AlertController::class, 'store'])->name('alerts.store');
    Route::post('/alerts/read', [\App\Http\Controllers\AlertController::class, 'markRead'])->name('alerts.read');

    // API FHIR R4 de LECTURA (interoperabilidad NOM-024) — autenticada, PHI auditado.
    Route::middleware('can:ver-pacientes')->prefix('fhir')->name('fhir.')->group(function () {
        $f = \App\Http\Controllers\FhirController::class;
        Route::get('Patient/{patient}', [$f, 'patient'])->name('patient');
        Route::get('Encounter', [$f, 'encounters'])->name('encounters');
        Route::get('Procedure', [$f, 'procedures'])->name('procedures');
        Route::get('Observation', [$f, 'observations'])->name('observations');
        Route::get('DiagnosticReport', [$f, 'diagnosticReports'])->name('diagnostic-reports');
        Route::get('AllergyIntolerance', [$f, 'allergies'])->name('allergies');
        Route::get('Condition', [$f, 'conditions'])->name('conditions');
        Route::get('MedicationRequest', [$f, 'medicationRequests'])->name('medication-requests');
        Route::get('DocumentReference', [$f, 'documentReferences'])->name('document-references');
        Route::get('metadata', [$f, 'metadata'])->name('metadata');
    });

    // Autoguardado transversal de formularios (form_drafts)
    Route::get('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'show'])->name('drafts.show');
    Route::put('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'store'])->name('drafts.store');
    Route::delete('/drafts/{formKey}', [\App\Http\Controllers\FormDraftController::class, 'destroy'])->name('drafts.destroy');

    // Inventory — admin/administrativo + técnico
    Route::middleware('can:gestionar-inventario')->group(function () {
        Route::get('/inventory', [\App\Http\Controllers\InventoryController::class, 'index'])->name('inventory.index')->middleware('view:menu.inventarios');
        // CEYE: cargas de esterilización + trazabilidad carga→procedimiento
        Route::post('/ceye/loads', [\App\Http\Controllers\CeyeController::class, 'storeLoad'])->name('ceye.loads.store');
        Route::post('/ceye/loads/{id}/status', [\App\Http\Controllers\CeyeController::class, 'setStatus'])->name('ceye.loads.status');
        Route::post('/ceye/loads/{id}/link-study', [\App\Http\Controllers\CeyeController::class, 'linkStudy'])->name('ceye.loads.link');
        // Camas y carro rojo (gestión)
        Route::post('/ward/beds', [\App\Http\Controllers\WardController::class, 'storeBed'])->name('ward.beds.store');
        Route::post('/ward/beds/{id}/status', [\App\Http\Controllers\WardController::class, 'setBedStatus'])->name('ward.beds.status');
        Route::post('/ward/crash-carts', [\App\Http\Controllers\WardController::class, 'storeCart'])->name('ward.carts.store');
        Route::post('/ward/crash-carts/{id}/check', [\App\Http\Controllers\WardController::class, 'storeCartCheck'])->name('ward.carts.check');
        Route::post('/inventory/materials', [\App\Http\Controllers\InventoryController::class, 'storeMaterial'])->name('inventory.materials.store')->middleware('cap:menu.inventarios,crear');
        Route::post('/inventory/stock', [\App\Http\Controllers\InventoryController::class, 'addStock'])->name('inventory.stock.add')->middleware('cap:menu.inventarios,crear');
        Route::post('/inventory/transfer', [\App\Http\Controllers\InventoryController::class, 'transfer'])->name('inventory.transfer');
        // Inventario avanzado (flag propio): proveedores, almacenes y órdenes de compra.
        Route::middleware('feature.inventario_avanzado')->group(function () {
            Route::post('/inventory/suppliers', [\App\Http\Controllers\InventoryController::class, 'storeSupplier'])->name('inventory.suppliers.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/warehouses', [\App\Http\Controllers\InventoryController::class, 'storeWarehouse'])->name('inventory.warehouses.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/purchase-orders', [\App\Http\Controllers\InventoryController::class, 'storePurchaseOrder'])->name('inventory.po.store')->middleware('cap:menu.inventarios,crear');
            Route::post('/inventory/purchase-orders/{id}/status', [\App\Http\Controllers\InventoryController::class, 'updatePurchaseOrderStatus'])->name('inventory.po.status');
        });
    });

    // Legal Documents
    Route::middleware('can:gestionar-legales')->group(function () {
        Route::get('/documentoslegales', [\App\Http\Controllers\LegalDocumentController::class, 'index'])->name('legals.index')->middleware('view:menu.legales');
        Route::post('/documentoslegales/{id}', [\App\Http\Controllers\LegalDocumentController::class, 'update'])->middleware(['can:editar','cap:menu.legales,editar'])->name('legals.update');
    });

    // Cotizaciones / presupuestos (comercial, previo al cobro).
    Route::middleware('can:facturar')->group(function () {
        $qc = \App\Http\Controllers\QuoteController::class;
        Route::get('/cotizaciones', [$qc, 'index'])->name('quotes.index')->middleware('view:menu.cotizaciones');
        Route::post('/cotizaciones', [$qc, 'store'])->name('quotes.store')->middleware('cap:menu.cotizaciones,crear');
        Route::post('/cotizaciones/{quote}/status', [$qc, 'updateStatus'])->middleware('can:editar')->name('quotes.status');
        Route::delete('/cotizaciones/{quote}', [$qc, 'destroy'])->middleware('can:eliminar')->name('quotes.destroy');
        Route::get('/cotizaciones/{quote}/print', [$qc, 'print'])->name('quotes.print');
    });

    // Derechos ARCO (LFPDPPP): registro de solicitudes (área de privacidad/legales).
    Route::middleware('can:gestionar-legales')->group(function () {
        $ac = \App\Http\Controllers\ArcoController::class;
        Route::get('/arco', [$ac, 'index'])->name('arco.index')->middleware('view:menu.arco');
        Route::post('/arco', [$ac, 'store'])->middleware('cap:menu.arco,crear')->name('arco.store');
        Route::post('/arco/{arco}/status', [$ac, 'updateStatus'])->middleware('can:editar')->name('arco.status');
    });

    // Marketing (Admin Panel)
    Route::middleware('can:gestionar-marketing')->group(function () {
        Route::get('/marketing', [\App\Http\Controllers\MarketingPageController::class, 'index'])->name('marketing.index')->middleware('view:menu.marketing');
        Route::post('/marketing', [\App\Http\Controllers\MarketingPageController::class, 'store'])->name('marketing.store')->middleware('cap:menu.marketing,crear');
        Route::post('/marketing/{id}', [\App\Http\Controllers\MarketingPageController::class, 'update'])->middleware('can:editar')->name('marketing.update');
        Route::delete('/marketing/{id}', [\App\Http\Controllers\MarketingPageController::class, 'destroy'])->middleware('can:eliminar')->name('marketing.destroy');
    });

});

// Webhook de Stripe para recargas de créditos de IA (público; firma verificada en el controlador, CSRF exento).
Route::post('/stripe/webhook', [\App\Http\Controllers\AiCreditController::class, 'stripeWebhook'])->name('stripe.webhook');

// Public Marketing Campaign Views
Route::get('/mk/ver/{slug}', [\App\Http\Controllers\MarketingPageController::class, 'showPublic'])->name('marketing.public');
