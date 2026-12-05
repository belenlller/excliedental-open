<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * Tipos de reporte soportados por el motor.
     * El cliente envía la clave; el servidor decide qué calcular.
     */
    private const TYPES = ['directivo', 'modalidad', 'productividad', 'sabana', 'corte', 'pacientes_clientes', 'residentes', 'rentabilidad'];

    /**
     * Renderiza la página de reportes con los datos ya calculados server-side.
     */
    public function index(Request $request): Response
    {
        [$tipo, $startDate, $endDate, $branchId] = $this->resolveFilters($request);

        $report = $this->buildReport($tipo, $startDate, $endDate, $branchId);

        return Inertia::render('Reports', [
            'tipo' => $tipo,
            'report' => $report,
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'filters' => [
                'tipo' => $tipo,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'branch_id' => $branchId !== null ? (int) $branchId : null,
            ],
            // Bloquea el selector de sucursal para roles no-admin con sucursal fija.
            'branchLocked' => $this->branchIsLocked(),
        ]);
    }

    /**
     * Exporta el reporte vigente (mismos filtros) a CSV con descarga forzada.
     */
    public function export(Request $request): StreamedResponse
    {
        [$tipo, $startDate, $endDate, $branchId] = $this->resolveFilters($request);

        $report = $this->buildReport($tipo, $startDate, $endDate, $branchId);

        $filename = "reporte_{$tipo}_{$startDate}_{$endDate}.csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ];

        $callback = function () use ($tipo, $report) {
            $file = fopen('php://output', 'w');

            // BOM para que Excel reconozca UTF-8 (acentos correctos).
            fwrite($file, "\xEF\xBB\xBF");

            foreach ($this->csvRows($tipo, $report) as $row) {
                fputcsv($file, $row);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Normaliza y autoriza los filtros de entrada.
     * Para roles no-admin con sucursal asignada se fuerza su sucursal
     * (mismo criterio que WorklistController / DashboardController).
     *
     * @return array{0:string,1:string,2:string,3:?int}
     */
    private function resolveFilters(Request $request): array
    {
        $tipo = (string) $request->input('tipo', 'directivo');
        if (! in_array($tipo, self::TYPES, true)) {
            $tipo = 'directivo';
        }

        $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->endOfMonth()->toDateString());

        $branchId = $request->input('branch_id');
        $branchId = ($branchId === null || $branchId === '') ? null : (int) $branchId;

        $user = Auth::user();
        if ($this->branchIsLocked()) {
            $branchId = $user->branch_id;
        }

        return [$tipo, (string) $startDate, (string) $endDate, $branchId];
    }

    private function branchIsLocked(): bool
    {
        // Casado a su unidad si no tiene el permiso "Ver todas las unidades".
        return ! Auth::user()->seesAllBranches() && Auth::user()->branch_id !== null;
    }

    /**
     * Despacha el cálculo del reporte según el tipo.
     */
    private function buildReport(string $tipo, string $startDate, string $endDate, ?int $branchId): array
    {
        return match ($tipo) {
            'modalidad' => $this->modalityReport($startDate, $endDate, $branchId),
            'productividad' => $this->productivityReport($startDate, $endDate, $branchId),
            'sabana' => $this->sabanaReport($startDate, $endDate, $branchId),
            'corte' => $this->corteReport($startDate, $endDate, $branchId),
            'pacientes_clientes' => $this->patientClientReport($startDate, $endDate, $branchId),
            'residentes' => $this->residentReport($startDate, $endDate),
            'rentabilidad' => $this->profitabilityReport($startDate, $endDate, $branchId),
            default => $this->executiveReport($startDate, $endDate, $branchId),
        };
    }

    /**
     * REPORTE DE RESIDENTES (Hospital Escuela). KPIs educativos por residente en el periodo:
     * volumen de prácticas, # calificadas, promedio y mediana, distribución por banda, tasa de
     * corrección (prácticas que el maestro convirtió en oficial), tiempo medio de redacción y ranking.
     */
    private function residentReport(string $startDate, string $endDate): array
    {
        $from = $startDate.' 00:00:00';
        $to = $endDate.' 23:59:59';

        $profiles = \App\Models\ResidentProfile::with('user:id,name')->where('active', true)->get();

        $rows = $profiles->map(function ($p) use ($from, $to) {
            $practices = \App\Models\Interpretation::where('user_id', $p->user_id)
                ->where('kind', 'practica')
                ->whereBetween('created_at', [$from, $to])
                ->get(['id', 'grade', 'draft_seconds']);

            $grades = $practices->whereNotNull('grade')->pluck('grade')->sort()->values();
            $median = null;
            if ($grades->count()) {
                $mid = intdiv($grades->count(), 2);
                $median = $grades->count() % 2 ? $grades[$mid] : round(($grades[$mid - 1] + $grades[$mid]) / 2, 1);
            }
            $corrections = \App\Models\Interpretation::where('kind', 'oficial')
                ->whereIn('practice_source_id', $practices->pluck('id'))->count();
            $secs = $practices->whereNotNull('draft_seconds')->pluck('draft_seconds');

            return [
                'name' => $p->user?->name,
                'grade_level' => $p->grade,
                'program' => $p->program,
                'volume' => $practices->count(),
                'graded' => $grades->count(),
                'avg' => $grades->count() ? round($grades->avg(), 1) : null,
                'median' => $median,
                'min' => $grades->min(),
                'max' => $grades->max(),
                'excelente' => $grades->where('grade', '>=', 90)->count() ?? $grades->filter(fn ($g) => $g >= 90)->count(),
                'aprobado' => $grades->filter(fn ($g) => $g >= 60 && $g < 90)->count(),
                'reprobado' => $grades->filter(fn ($g) => $g < 60)->count(),
                'correction_rate' => $practices->count() ? round($corrections / $practices->count() * 100, 1) : 0,
                'avg_minutes' => $secs->count() ? round($secs->avg() / 60, 1) : null,
            ];
        })->filter(fn ($r) => $r['volume'] > 0 || $r['graded'] > 0)
          ->sortByDesc('volume')->values();

        return [
            'title' => 'Reporte de Residentes — Hospital Escuela',
            'period' => "{$startDate} a {$endDate}",
            'rows' => $rows,
            'totals' => [
                'residentes' => $rows->count(),
                'practicas' => $rows->sum('volume'),
                'calificadas' => $rows->sum('graded'),
                'promedio_global' => $rows->where('avg', '!=', null)->avg('avg') ? round($rows->whereNotNull('avg')->avg('avg'), 1) : null,
            ],
        ];
    }

    /**
     * REPORTE DE RENTABILIDAD (utilidad / margen). Deriva de study_costs: ingreso (price) vs
     * costo directo (doctor_fee + technician_fee + material_cost) de estudios NO cancelados en
     * el rango. Resumen global + desglose por médico y por procedimiento. Margen = utilidad/ingreso.
     */
    private function profitabilityReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $base = fn () => DB::table('study_costs')
            ->join('studies', 'study_costs.study_id', '=', 'studies.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereDate('studies.study_date', '>=', $startDate)
            ->whereDate('studies.study_date', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId));

        $sum = $base()->selectRaw('
            COALESCE(SUM(study_costs.price),0) as ingreso,
            COALESCE(SUM(study_costs.doctor_fee),0) as honorarios,
            COALESCE(SUM(study_costs.technician_fee),0) as tecnico,
            COALESCE(SUM(study_costs.material_cost),0) as material
        ')->first();
        $ingreso = (float) $sum->ingreso;
        $costo = (float) $sum->honorarios + (float) $sum->tecnico + (float) $sum->material;
        $utilidad = $ingreso - $costo;

        $shape = fn ($r) => [
            'name' => $r->name,
            'studies_count' => (int) $r->studies_count,
            'ingreso' => round((float) $r->ingreso, 2),
            'costo' => round((float) $r->costo, 2),
            'utilidad' => round((float) $r->ingreso - (float) $r->costo, 2),
            'margen' => (float) $r->ingreso > 0 ? round(((float) $r->ingreso - (float) $r->costo) / (float) $r->ingreso * 100, 1) : 0,
        ];

        $byDoctor = $base()
            ->leftJoin('doctors', 'studies.doctor_id', '=', 'doctors.id')
            ->groupBy('doctors.id', 'doctors.name')
            ->selectRaw("COALESCE(doctors.name,'Sin médico asignado') as name,
                COUNT(DISTINCT studies.id) as studies_count,
                COALESCE(SUM(study_costs.price),0) as ingreso,
                COALESCE(SUM(study_costs.doctor_fee + study_costs.technician_fee + study_costs.material_cost),0) as costo")
            ->get()->map($shape)->sortByDesc('utilidad')->values()->all();

        $byProcedure = $base()
            ->leftJoin('study_types', 'study_costs.study_type_id', '=', 'study_types.id')
            ->groupBy('study_types.id', 'study_types.name')
            ->selectRaw("COALESCE(study_types.name,'Sin clasificar') as name,
                COUNT(*) as studies_count,
                COALESCE(SUM(study_costs.price),0) as ingreso,
                COALESCE(SUM(study_costs.doctor_fee + study_costs.technician_fee + study_costs.material_cost),0) as costo")
            ->get()->map($shape)->sortByDesc('utilidad')->values()->all();

        return [
            'summary' => [
                'ingreso' => round($ingreso, 2),
                'costo' => round($costo, 2),
                'utilidad' => round($utilidad, 2),
                'margen' => $ingreso > 0 ? round($utilidad / $ingreso * 100, 1) : 0,
                'honorarios' => round((float) $sum->honorarios, 2),
                'tecnico' => round((float) $sum->tecnico, 2),
                'material' => round((float) $sum->material, 2),
            ],
            'byDoctor' => $byDoctor,
            'byProcedure' => $byProcedure,
        ];
    }

    /**
     * REPORTE PACIENTES vs CLIENTES (facturación). Universo de pacientes con estudios en el periodo
     * vs clientes fiscales a los que se les timbró. Por cliente: # facturas, # estudios y total facturado.
     */
    private function patientClientReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $patientsTotal = \App\Models\Study::query()
            ->when($branchId, fn ($q, $b) => $q->where('branch_id', $b))
            ->whereBetween('study_date', [$startDate, $endDate])
            ->distinct('patient_id')->count('patient_id');

        $invoices = \App\Models\Invoice::query()
            ->where('status', 'stamped')
            ->when($branchId, fn ($q, $b) => $q->where('branch_id', $b))
            ->whereBetween('stamped_at', [$startDate.' 00:00:00', $endDate.' 23:59:59'])
            ->with('client:id,legal_name,tax_id')
            ->withCount('studies')
            ->get();

        $rows = $invoices->groupBy('client_id')->map(function ($group) {
            $client = $group->first()->client;

            return [
                'client' => $client?->legal_name ?? '—',
                'tax_id' => $client?->tax_id ?? '',
                'invoices_count' => $group->count(),
                'studies_count' => (int) $group->sum('studies_count'),
                'total_invoiced' => round((float) $group->sum('total'), 2),
            ];
        })->sortByDesc('total_invoiced')->values();

        return [
            'summary' => [
                'patients_total' => $patientsTotal,
                'clients_total' => $rows->count(),
                'invoices_total' => $invoices->count(),
                'amount_invoiced' => round((float) $invoices->sum('total'), 2),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * REPORTE DIRECTIVO
     * - studyTypeCounts: conteo de estudios por tipo de estudio (servicio).
     * - payerSummary: por dependencia/convenio (payer): # pacientes y # estudios distintos,
     *   y total cobrado real derivado de `payments` (verdad del cobro, no flags).
     *
     * El conteo de estudios deriva de la tabla pivote study_study_type
     * (un estudio puede llevar varios tipos). El total cobrado se obtiene
     * uniendo payments → payment_study → studies para atribuir el cobro al payer.
     */
    private function executiveReport(string $startDate, string $endDate, ?int $branchId): array
    {
        // 1) Conteo de estudios por tipo de estudio.
        $studyTypeCounts = DB::table('study_study_type')
            ->join('studies', 'study_study_type.study_id', '=', 'studies.id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereDate('studies.study_date', '>=', $startDate)
            ->whereDate('studies.study_date', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('study_types.id', 'study_types.name')
            ->select(
                'study_types.name as study_type',
                DB::raw('COUNT(*) as studies_count')
            )
            ->orderByDesc('studies_count')
            ->get()
            ->map(fn ($r) => [
                'study_type' => $r->study_type,
                'studies_count' => (int) $r->studies_count,
            ])
            ->all();

        // 2) Pacientes y estudios distintos por dependencia/convenio (payer).
        $patientsAndStudies = DB::table('studies')
            ->join('payers', 'studies.payer_id', '=', 'payers.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereDate('studies.study_date', '>=', $startDate)
            ->whereDate('studies.study_date', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('payers.id', 'payers.name')
            ->select(
                'payers.id as payer_id',
                'payers.name as payer',
                DB::raw('COUNT(DISTINCT studies.patient_id) as patients_count'),
                DB::raw('COUNT(DISTINCT studies.id) as studies_count')
            )
            ->get()
            ->keyBy('payer_id');

        // 3) Total realmente cobrado por payer, derivado de payments.
        //    Se divide payments.total entre el número de estudios ligados a cada pago
        //    para no inflar el cobro cuando un pago cubre varios estudios (de payers distintos).
        $collectedByPayer = DB::table('payment_study')
            ->join('payments', 'payment_study.payment_id', '=', 'payments.id')
            ->join('studies', 'payment_study.study_id', '=', 'studies.id')
            ->joinSub(
                DB::table('payment_study')
                    ->select('payment_id', DB::raw('COUNT(*) as studies_in_payment'))
                    ->groupBy('payment_id'),
                'pc',
                'pc.payment_id',
                '=',
                'payments.id'
            )
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereDate('payments.created_at', '>=', $startDate)
            ->whereDate('payments.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('studies.payer_id')
            ->select(
                'studies.payer_id',
                DB::raw('SUM(payments.total / pc.studies_in_payment) as total_collected')
            )
            ->pluck('total_collected', 'payer_id');

        $payerSummary = $patientsAndStudies->map(fn ($r) => [
            'payer' => $r->payer,
            'patients_count' => (int) $r->patients_count,
            'studies_count' => (int) $r->studies_count,
            'total_collected' => round((float) ($collectedByPayer[$r->payer_id] ?? 0), 2),
        ])->values()->all();

        return [
            'studyTypeCounts' => $studyTypeCounts,
            'payerSummary' => $payerSummary,
        ];
    }

    /**
     * REPORTE POR MODALIDAD
     * Por cada modalidad: # estudios distintos y monto cobrado.
     * El monto deriva de payment_categories (amount s/IVA) × 1.16 = total c/IVA,
     * que es la verdad del cobro (no se inventan montos ni IVA).
     */
    private function modalityReport(string $startDate, string $endDate, ?int $branchId): array
    {
        // Conteo de estudios distintos por modalidad.
        $counts = DB::table('study_study_type')
            ->join('studies', 'study_study_type.study_id', '=', 'studies.id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->join('modalities', 'study_types.modality_id', '=', 'modalities.id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereDate('studies.study_date', '>=', $startDate)
            ->whereDate('studies.study_date', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->groupBy('modalities.id', 'modalities.name')
            ->select(
                'modalities.id as modality_id',
                'modalities.name as modality',
                DB::raw('COUNT(DISTINCT studies.id) as studies_count')
            )
            ->get()
            ->keyBy('modality_id');

        // Monto cobrado por modalidad: payment_categories.amount (s/IVA) → ×1.16 c/IVA.
        $amounts = DB::table('payment_categories')
            ->join('payments', 'payment_categories.payment_id', '=', 'payments.id')
            ->join('study_types', 'payment_categories.study_type_id', '=', 'study_types.id')
            ->join('modalities', 'study_types.modality_id', '=', 'modalities.id')
            ->whereDate('payments.created_at', '>=', $startDate)
            ->whereDate('payments.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('payments.branch_id', $branchId))
            ->groupBy('modalities.id')
            ->select(
                'modalities.id as modality_id',
                DB::raw('SUM(payment_categories.amount) as amount_subtotal')
            )
            ->pluck('amount_subtotal', 'modality_id');

        $rows = $counts->map(function ($r) use ($amounts) {
            $subtotal = (float) ($amounts[$r->modality_id] ?? 0);

            return [
                'modality' => $r->modality,
                'studies_count' => (int) $r->studies_count,
                'amount' => round($subtotal * 1.16, 2), // c/IVA al 16%
            ];
        })->sortByDesc('studies_count')->values()->all();

        return ['rows' => $rows];
    }

    /**
     * REPORTE DE PRODUCTIVIDAD
     * # estudios atendidos por técnico y por radiólogo.
     * Deriva de studies.technician_id / studies.radiologist_id.
     */
    private function productivityReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $byColumn = function (string $column) use ($startDate, $endDate, $branchId) {
            return DB::table('studies')
                ->join('users', "studies.{$column}", '=', 'users.id')
                ->whereNotNull("studies.{$column}")
                ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
                ->whereDate('studies.study_date', '>=', $startDate)
                ->whereDate('studies.study_date', '<=', $endDate)
                ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
                ->groupBy('users.id', 'users.name')
                ->select(
                    'users.name as name',
                    DB::raw('COUNT(studies.id) as studies_count')
                )
                ->orderByDesc('studies_count')
                ->get()
                ->map(fn ($r) => [
                    'name' => $r->name,
                    'studies_count' => (int) $r->studies_count,
                ])
                ->all();
        };

        return [
            'technicians' => $byColumn('technician_id'),
            'radiologists' => $byColumn('radiologist_id'),
        ];
    }

    /**
     * SÁBANA — reporte financiero línea por línea (modelo auditable, ver docs sabana-historial).
     *
     * - Universo: estudios NO cancelados en el rango (espejo de /main): pagados Y pendientes.
     * - Una línea por servicio asignado (pivote study_study_type, fuente de verdad de los servicios).
     * - Monto por estudio:
     *     · PAGADO  → monto real del comprobante (SUM payments.total, ya con descuento), prorrateado
     *       entre sus servicios en proporción al precio de catálogo. Cuadra con caja.
     *     · PENDIENTE → catálogo (study_costs.price s/IVA) como cuenta por cobrar.
     * - IVA = 16%; nunca se toman montos del cliente.
     */
    private function sabanaReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $rows = DB::table('study_study_type')
            ->join('studies', 'study_study_type.study_id', '=', 'studies.id')
            ->join('study_types', 'study_study_type.study_type_id', '=', 'study_types.id')
            ->join('patients', 'studies.patient_id', '=', 'patients.id')
            ->join('branches', 'studies.branch_id', '=', 'branches.id')
            ->leftJoin('payers', 'studies.payer_id', '=', 'payers.id')
            ->leftJoin('study_costs', function ($j) {
                $j->on('study_costs.study_id', '=', 'study_study_type.study_id')
                  ->on('study_costs.study_type_id', '=', 'study_study_type.study_type_id');
            })
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereDate('studies.study_date', '>=', $startDate)
            ->whereDate('studies.study_date', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('studies.branch_id', $branchId))
            ->select(
                'studies.id as study_id',
                'studies.study_date',
                'study_types.name as service',
                'branches.name as branch',
                'payers.name as payer',
                DB::raw("TRIM(CONCAT(patients.paternal_last_name, ' ', COALESCE(patients.maternal_last_name, ''), ', ', patients.first_name)) as patient"),
                DB::raw('COALESCE(study_costs.price, 0) as catalog_price') // s/IVA
            )
            ->orderByDesc('studies.study_date')
            ->orderByDesc('studies.id')
            ->get();

        if ($rows->isEmpty()) {
            return ['lines' => [], 'totals' => ['lines' => 0, 'studies' => 0, 'total' => 0, 'paid' => 0, 'pending' => 0]];
        }

        $studyIds = $rows->pluck('study_id')->unique()->values()->all();

        // Pagado real por estudio (c/IVA, con descuentos), prorrateado si un pago cubre varios estudios.
        $paidByStudy = DB::table('payment_study as ps')
            ->join('payments as p', 'ps.payment_id', '=', 'p.id')
            ->joinSub(
                DB::table('payment_study')->select('payment_id', DB::raw('COUNT(*) as n'))->groupBy('payment_id'),
                'cnt',
                'cnt.payment_id',
                '=',
                'p.id'
            )
            ->whereIn('ps.study_id', $studyIds)
            ->groupBy('ps.study_id')
            ->select('ps.study_id', DB::raw('SUM(p.total / cnt.n) as paid'))
            ->pluck('paid', 'study_id');

        // Suma de catálogo y nº de líneas por estudio (para el reparto proporcional).
        $catalogSum = [];
        $lineCount = [];
        foreach ($rows as $r) {
            $catalogSum[$r->study_id] = ($catalogSum[$r->study_id] ?? 0) + (float) $r->catalog_price;
            $lineCount[$r->study_id] = ($lineCount[$r->study_id] ?? 0) + 1;
        }

        $distributed = [];
        $seenLine = [];
        $lines = [];
        $totalCIva = 0.0;
        $totalPagado = 0.0;
        $totalPendiente = 0.0;

        foreach ($rows as $r) {
            $sid = $r->study_id;
            $catalogPrice = (float) $r->catalog_price;
            $seenLine[$sid] = ($seenLine[$sid] ?? 0) + 1;
            $isLast = $seenLine[$sid] === $lineCount[$sid];
            $isPaid = isset($paidByStudy[$sid]) && (float) $paidByStudy[$sid] > 0;

            if ($isPaid) {
                $target = round((float) $paidByStudy[$sid], 2);
                $cIva = $catalogSum[$sid] > 0
                    ? round($target * ($catalogPrice / $catalogSum[$sid]), 2)
                    : round($target / $lineCount[$sid], 2);
                $distributed[$sid] = ($distributed[$sid] ?? 0) + $cIva;
                if ($isLast) {
                    // Ajuste de redondeo en la última línea para cuadrar exacto con el comprobante.
                    $cIva = round($cIva + ($target - $distributed[$sid]), 2);
                }
                $status = 'Pagado';
                $mark = '';
                $totalPagado += $cIva;
            } else {
                $cIva = round($catalogPrice * 1.16, 2);
                $status = 'Pendiente';
                $mark = $catalogPrice <= 0 ? 'SIN PRECIO EN CATÁLOGO' : '';
                $totalPendiente += $cIva;
            }

            $sIva = round($cIva / 1.16, 2);
            $iva = round($cIva - $sIva, 2);
            $totalCIva += $cIva;

            $lines[] = [
                'study_id' => (int) $sid,
                'date' => Carbon::parse($r->study_date)->toDateString(),
                'patient' => $r->patient,
                'service' => $r->service,
                'branch' => $r->branch,
                'payer' => $r->payer ?? '—',
                'price_subtotal' => $sIva,
                'iva' => $iva,
                'price_total' => $cIva,
                'status' => $status,
                'mark' => $mark,
            ];
        }

        return [
            'lines' => $lines,
            'totals' => [
                'lines' => count($lines),
                'studies' => count($studyIds),
                'total' => round($totalCIva, 2),
                'paid' => round($totalPagado, 2),
                'pending' => round($totalPendiente, 2),
            ],
        ];
    }

    /**
     * CORTE DE CAJA — lo cobrado en el periodo, para cuadrar el cajón.
     * Deriva de `payments` (verdad del cobro). Desglose por cajero y por forma de pago.
     */
    private function corteReport(string $startDate, string $endDate, ?int $branchId): array
    {
        $base = fn () => DB::table('payments')
            ->whereDate('payments.created_at', '>=', $startDate)
            ->whereDate('payments.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('payments.branch_id', $branchId));

        $byCashier = $base()
            ->join('users', 'payments.collected_by', '=', 'users.id')
            ->groupBy('users.id', 'users.name')
            ->select('users.name as cashier', DB::raw('COUNT(*) as count'), DB::raw('SUM(payments.total) as total'))
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['cashier' => $r->cashier, 'count' => (int) $r->count, 'total' => round((float) $r->total, 2)])
            ->all();

        // Etiquetas desde App\Enums\PaymentMethod (fuente única; 7 métodos).
        $byMethod = $base()
            ->groupBy('payments.payment_method')
            ->select('payments.payment_method as method', DB::raw('COUNT(*) as count'), DB::raw('SUM(payments.total) as total'))
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['method' => \App\Enums\PaymentMethod::labelFor($r->method), 'count' => (int) $r->count, 'total' => round((float) $r->total, 2)])
            ->all();

        $grand = $base()->selectRaw('COUNT(*) as count, COALESCE(SUM(payments.total), 0) as total')->first();

        return [
            'byCashier' => $byCashier,
            'byMethod' => $byMethod,
            'totals' => ['count' => (int) $grand->count, 'total' => round((float) $grand->total, 2)],
        ];
    }

    /**
     * Aplana el reporte a filas CSV (encabezados + datos) según el tipo.
     *
     * @return iterable<array<int,string|int|float>>
     */
    private function csvRows(string $tipo, array $report): iterable
    {
        if ($tipo === 'sabana') {
            yield ['ID Estudio', 'Fecha', 'Paciente', 'Servicio', 'Sucursal', 'Dependencia', 'Precio s/IVA', 'IVA', 'Precio c/IVA', 'Estatus', 'Marca'];
            foreach ($report['lines'] as $l) {
                yield [
                    $l['study_id'], $l['date'], $l['patient'], $l['service'], $l['branch'], $l['payer'],
                    number_format($l['price_subtotal'], 2, '.', ''),
                    number_format($l['iva'], 2, '.', ''),
                    number_format($l['price_total'], 2, '.', ''),
                    $l['status'], $l['mark'],
                ];
            }
            $t = $report['totals'];
            yield [];
            yield ['', '', '', '', '', 'TOTAL c/IVA', '', '', number_format($t['total'], 2, '.', ''), '', ''];
            yield ['', '', '', '', '', 'Pagado', '', '', number_format($t['paid'], 2, '.', ''), '', ''];
            yield ['', '', '', '', '', 'Pendiente', '', '', number_format($t['pending'], 2, '.', ''), '', ''];

            return;
        }

        if ($tipo === 'corte') {
            yield ['Cajero', 'Cobros', 'Total'];
            foreach ($report['byCashier'] as $r) {
                yield [$r['cashier'], $r['count'], number_format($r['total'], 2, '.', '')];
            }
            yield [];
            yield ['Forma de pago', 'Cobros', 'Total'];
            foreach ($report['byMethod'] as $r) {
                yield [$r['method'], $r['count'], number_format($r['total'], 2, '.', '')];
            }
            yield [];
            yield ['TOTAL', $report['totals']['count'], number_format($report['totals']['total'], 2, '.', '')];

            return;
        }

        if ($tipo === 'residentes') {
            yield ['Residente', 'Grado', 'Programa', 'Volumen', 'Calificadas', 'Promedio', 'Mediana',
                'Mín', 'Máx', 'Excelente(>=90)', 'Aprobado(60-89)', 'Reprobado(<60)', 'Tasa corrección %', 'Tiempo prom (min)'];
            foreach ($report['rows'] as $r) {
                yield [
                    $r['name'], $r['grade_level'], $r['program'], $r['volume'], $r['graded'],
                    $r['avg'] ?? '', $r['median'] ?? '', $r['min'] ?? '', $r['max'] ?? '',
                    $r['excelente'], $r['aprobado'], $r['reprobado'], $r['correction_rate'], $r['avg_minutes'] ?? '',
                ];
            }

            return;
        }

        if ($tipo === 'modalidad') {
            yield ['Modalidad', 'Estudios', 'Monto cobrado (c/IVA)'];
            foreach ($report['rows'] as $r) {
                yield [$r['modality'], $r['studies_count'], number_format($r['amount'], 2, '.', '')];
            }

            return;
        }

        if ($tipo === 'productividad') {
            yield ['Técnico', 'Estudios atendidos'];
            foreach ($report['technicians'] as $r) {
                yield [$r['name'], $r['studies_count']];
            }
            yield [];
            yield ['Radiólogo', 'Estudios atendidos'];
            foreach ($report['radiologists'] as $r) {
                yield [$r['name'], $r['studies_count']];
            }

            return;
        }

        if ($tipo === 'rentabilidad') {
            $s = $report['summary'];
            yield ['Resumen', 'Ingreso', 'Costo directo', 'Utilidad', 'Margen %'];
            yield ['Global', number_format($s['ingreso'], 2, '.', ''), number_format($s['costo'], 2, '.', ''), number_format($s['utilidad'], 2, '.', ''), $s['margen']];
            yield [];
            yield ['Por médico', 'Procedimientos', 'Ingreso', 'Costo', 'Utilidad', 'Margen %'];
            foreach ($report['byDoctor'] as $r) {
                yield [$r['name'], $r['studies_count'], number_format($r['ingreso'], 2, '.', ''), number_format($r['costo'], 2, '.', ''), number_format($r['utilidad'], 2, '.', ''), $r['margen']];
            }
            yield [];
            yield ['Por procedimiento', 'Cantidad', 'Ingreso', 'Costo', 'Utilidad', 'Margen %'];
            foreach ($report['byProcedure'] as $r) {
                yield [$r['name'], $r['studies_count'], number_format($r['ingreso'], 2, '.', ''), number_format($r['costo'], 2, '.', ''), number_format($r['utilidad'], 2, '.', ''), $r['margen']];
            }

            return;
        }

        // Directivo
        yield ['Tipo de estudio', 'Estudios'];
        foreach ($report['studyTypeCounts'] as $r) {
            yield [$r['study_type'], $r['studies_count']];
        }
        yield [];
        yield ['Dependencia / Convenio', 'Pacientes', 'Estudios', 'Total cobrado'];
        foreach ($report['payerSummary'] as $r) {
            yield [
                $r['payer'],
                $r['patients_count'],
                $r['studies_count'],
                number_format($r['total_collected'], 2, '.', ''),
            ];
        }
    }
}
