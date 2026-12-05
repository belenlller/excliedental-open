<?php

namespace App\Http\Controllers;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\ToothSurface;
use App\Enums\TreatmentPhase;
use App\Models\DentalCatalogItem;
use App\Models\Patient;
use App\Models\ToothEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Odontograma del paciente. Superficie de datos del log append-only:
 *
 *  - {@see self::show()} DERIVA el estado vigente del log (nunca lo cachea) y lo devuelve junto
 *    con la bitácora completa. La consume el componente Vue del odontograma (siguiente rebanada).
 *  - {@see self::store()} AGREGA un evento. No hay update ni delete: corregir = agregar un evento
 *    (inmutabilidad del expediente, NOM-004). El prestador, la fecha y el CDT (desde el catálogo)
 *    se sellan server-side; nunca se toman del cliente.
 *
 * Autorización a nivel de OBJETO en ambos extremos ({@see \App\Policies\ToothEventPolicy}) para
 * cerrar el IDOR de PHI heredado de HIS: no basta un gate de rol, el paciente debe ser alcanzable.
 */
class OdontogramController extends Controller
{
    /** Odontograma vigente (derivado) + log completo del paciente. */
    public function show(Patient $patient): JsonResponse
    {
        // IDOR: el odontograma es PHI del expediente — objeto autorizado primero.
        Gate::authorize('viewOdontogram', [ToothEvent::class, $patient]);

        $current = ToothEvent::currentForPatient($patient->id)
            ->map(fn (ToothEvent $e) => $this->serialize($e))
            ->values();

        $log = ToothEvent::query()
            ->where('patient_id', $patient->id)
            ->orderBy('performed_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ToothEvent $e) => $this->serialize($e));

        return response()->json([
            'patient_id' => $patient->id,
            'current' => $current,
            'log' => $log,
        ]);
    }

    /** Agrega un evento al log del odontograma (append-only). */
    public function store(Request $request, Patient $patient): JsonResponse
    {
        // Escritura clínica + candado de objeto (gate de ruta + policy).
        Gate::authorize('create', [ToothEvent::class, $patient]);

        // Validación manual → 422 JSON siempre: el handler global solo renderiza JSON para `api/*`
        // (bootstrap/app.php), y estas rutas son web pero las consume un cliente JSON (el Vue del
        // odontograma). Así el error de validación no se degrada a un redirect 302.
        $validator = Validator::make($request->all(), [
            'tooth_fdi' => ['required', 'integer', 'min:1', 'max:99'],
            'surface' => ['nullable', Rule::in(array_column(ToothSurface::cases(), 'value'))],
            'type' => ['required', Rule::in(array_column(ToothEventType::cases(), 'value'))],
            // El código debe existir en el catálogo dental propio y estar ACTIVO (FK real).
            'catalog_code' => ['required', 'string', Rule::exists('dental_catalog_items', 'code')
                ->where('is_active', true)],
            // El cdt_code NO se valida ni se acepta del cliente: se SELLA desde el catálogo al crear
            // (ver abajo). Un CDT arbitrario del request es el mismo vector de spoof que el precio.
            'state' => ['required', Rule::in(array_column(ToothEventState::cases(), 'value'))],
            // Fase clínica: solo tiene sentido en partidas PLANIFICADAS (plan de tratamiento).
            'phase' => ['nullable', Rule::in(array_column(TreatmentPhase::cases(), 'value'))],
            'is_supernumerary' => ['sometimes', 'boolean'],
            'neighbor_tooth_fdi' => ['nullable', 'integer', 'min:1', 'max:99'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // Las piezas nominales siguen notación FDI (los supernumerarios usan códigos fuera de rango).
        $validator->after(function ($v) use ($request) {
            if (! $request->boolean('is_supernumerary') && $request->filled('tooth_fdi')) {
                try {
                    ToothEvent::assertValidFdi((int) $request->input('tooth_fdi'));
                } catch (\InvalidArgumentException $e) {
                    $v->errors()->add('tooth_fdi', $e->getMessage());
                }
            }

            // Consistencia fase↔estado: la fase clínica solo existe en el plan de tratamiento
            // (partidas PLANIFICADAS). Una condición EXISTENTE o un procedimiento COMPLETADO no se
            // secuencian por urgencia/función/estética, así que una fase ahí sería dato muerto que
            // nunca aflora en el presupuesto por fase. La DECISIÓN se delega en la fuente única de
            // verdad ({@see ToothEventState::acceptsPhase()}) —la MISMA que expone la referencia de la
            // UI ({@see OdontogramReferenceController::teeth()}) como `accepts_phase`— para que el
            // selector de fase que la UI OFRECE no pueda divergir de lo que aquí se ACEPTA (antes esta
            // regla era un literal inline). Si el state no es un valor del enum, Rule::in ya lo marcó y
            // aquí no se encadena un segundo error sobre un dato ya inválido.
            $phaseStateEnum = ToothEventState::tryFrom((string) $request->input('state'));
            if ($request->filled('phase')
                && $phaseStateEnum !== null && ! $phaseStateEnum->acceptsPhase()) {
                $v->errors()->add('phase', 'La fase clínica solo aplica a partidas planificadas.');
            }

            // Consistencia vecino↔supernumerario: el número de pieza vecina solo tiene sentido para
            // un supernumerario (pieza extra LIGADA a la vecina). Además debe apuntar
            // a una pieza nominal FDI real: se une a un diente existente, no a otro fuera de notación.
            if ($request->filled('neighbor_tooth_fdi')) {
                if (! $request->boolean('is_supernumerary')) {
                    $v->errors()->add('neighbor_tooth_fdi', 'La pieza vecina solo aplica a supernumerarios.');
                } else {
                    // Un supernumerario se liga a OTRA pieza nominal: no puede ser su propia vecina.
                    // Aceptar neighbor==tooth_fdi fabrica un lazo reflexivo (la pieza extra colgando de
                    // sí misma) que ninguna clave de derivación ({@see ToothEvent::currentKey()}) ni
                    // impreso puede interpretar. Se comprueba antes que la FDI para que valga aun si el
                    // propio tooth_fdi del supernumerario cae fuera de notación.
                    if ((int) $request->input('neighbor_tooth_fdi') === (int) $request->input('tooth_fdi')) {
                        $v->errors()->add('neighbor_tooth_fdi', 'Un supernumerario no puede ser su propia pieza vecina.');
                    }
                    try {
                        ToothEvent::assertValidFdi((int) $request->input('neighbor_tooth_fdi'));
                    } catch (\InvalidArgumentException $e) {
                        $v->errors()->add('neighbor_tooth_fdi', $e->getMessage());
                    }
                }
            }

            // Recíproco de la regla anterior: un supernumerario es POR DEFINICIÓN una pieza extra
            // LIGADA a una vecina nominal. Sin vecina no tiene ancla anatómica y su
            // clave de derivación cae al placeholder "?" ({@see ToothEvent::currentKey()}:
            // "S{tooth_fdi}>?:{surface}"): dos supernumerarios sin vecina, del mismo número y superficie,
            // colisionan en esa clave y uno DESAPARECE del odontograma vigente —exactamente la colisión
            // que la clave por vecina existe para evitar—. Se exige la vecina en vez de aceptar el ancla
            // nula. (La FK ya cubierta arriba garantiza además que esa vecina sea una pieza FDI real.)
            if ($request->boolean('is_supernumerary') && ! $request->filled('neighbor_tooth_fdi')) {
                $v->errors()->add('neighbor_tooth_fdi', 'Un supernumerario debe declarar la pieza vecina a la que se liga.');
            }

            // Pieza FDI de referencia para la ANATOMÍA (anterior/posterior) de la superficie de mordida.
            // En una pieza NOMINAL la región la fija su propia notación. Un SUPERNUMERARIO va fuera de
            // notación, PERO declara la pieza VECINA nominal a la que se liga (sellado arriba) y de ella
            // hereda la región: un mesiodens (junto a incisivos) es ANTERIOR; un paramolar/distomolar
            // (junto a molares) es POSTERIOR. Antes el supernumerario quedaba EXENTO de esta coherencia
            // y podía chartearse un borde "incisal" sobre un paramolar (o "oclusal" sobre un mesiodens),
            // hallazgo anatómicamente imposible; ahora que declara la vecina, se deriva de ella. Si la
            // vecina falta o es FDI inválida (ya reportado arriba), la referencia queda nula y esta regla
            // no dispara para no encadenar errores sobre un dato ya rechazado.
            $anatomyFdi = null;
            if (! $request->boolean('is_supernumerary')) {
                if ($request->filled('tooth_fdi')) {
                    $anatomyFdi = (int) $request->input('tooth_fdi');
                }
            } elseif ($request->filled('neighbor_tooth_fdi')) {
                try {
                    ToothEvent::assertValidFdi((int) $request->input('neighbor_tooth_fdi'));
                    $anatomyFdi = (int) $request->input('neighbor_tooth_fdi');
                } catch (\InvalidArgumentException) {
                    // Vecina inválida: el error ya lo agregó la regla vecino↔supernumerario.
                }
            }

            // Consistencia superficie↔anatomía: la superficie INCISAL es el BORDE de corte de los
            // incisivos y caninos (dientes ANTERIORES); la OCLUSAL es la cara MASTICATORIA de los
            // premolares y molares (POSTERIORES). Chartear una "incisal" sobre un molar —o una
            // "oclusal" sobre un incisivo—, en una pieza nominal o en un supernumerario ligado a esa
            // región, es un hallazgo anatómicamente imposible que falsea el charteo. La DECISIÓN se
            // delega en la fuente única de verdad ({@see ToothSurface::appliesToRegion()}) —la MISMA
            // que sella el ORM ({@see ToothEvent}) y que consulta la referencia de la UI
            // ({@see OdontogramReferenceController::allowedSurfaces()})— para que lo que la UI OFRECE
            // no pueda divergir de lo que aquí se ACEPTA. Se conserva el mensaje por superficie.
            $surface = $request->filled('surface') ? ToothSurface::tryFrom((string) $request->input('surface')) : null;
            if ($anatomyFdi !== null && $surface !== null
                && ! $surface->appliesToRegion(ToothEvent::isAnteriorFdi($anatomyFdi))) {
                $v->errors()->add('surface', $surface === ToothSurface::INCISAL
                    ? 'La superficie incisal solo aplica a dientes anteriores (incisivos y caninos).'
                    : 'La superficie oclusal solo aplica a dientes posteriores (premolares y molares); los anteriores usan la superficie incisal.');
            }

            // Consistencia tipo↔catálogo: la NATURALEZA del evento (condición vs. procedimiento) la
            // define el ítem del catálogo, no el cliente — mismo principio que el precio, que también
            // se toma del catálogo y nunca del request. Un evento que se declara
            // 'procedimiento' sobre un código de condición (o al revés) es un dato incoherente: falsea
            // el rol semántico del render ({@see ToothEventState::renderRole()}) y contamina el plan.
            // Se rechaza en vez de aceptarlo en silencio.
            if ($request->filled('type') && $request->filled('catalog_code')) {
                $item = DentalCatalogItem::where('code', $request->input('catalog_code'))->first();
                if ($item !== null && $item->type->value !== $request->input('type')) {
                    $v->errors()->add('type', 'El tipo no corresponde al del ítem del catálogo.');
                }
            }

            // Consistencia superficie↔pieza-completa: un ítem marcado "de pieza completa" en el
            // catálogo (extracción, ausencia, implante — {@see \App\Enums\ToothSurface}) actúa sobre
            // TODA la pieza y no lleva superficie. Una pieza extraída/ausente no tiene caras
            // M/D/V/L/O/I sobre las que chartear: aceptar una superficie ahí fabrica un charteo
            // anatómicamente incoherente que además parte en dos claves de derivación lo que es una
            // sola pieza. La marca la define el CATÁLOGO, no el cliente (white label) —
            // mismo principio que el precio, la tasa de IVA y el CDT. Se rechaza en vez de aceptarla.
            if ($request->filled('surface') && $request->filled('catalog_code')) {
                $item = DentalCatalogItem::where('code', $request->input('catalog_code'))->first();
                if ($item !== null && $item->is_whole_tooth) {
                    $v->errors()->add('surface', 'Este ítem actúa sobre toda la pieza y no admite una superficie.');
                }
            }

            // Consistencia estado↔tipo: la máquina de estados del odontograma no es libre
            // (estados por enum). Una CONDICIÓN es un HALLAZGO presente → solo EXISTENTE: no se "planifica"
            // ni se "completa" una caries; lo que se planifica/completa es el PROCEDIMIENTO que la trata.
            // Un PROCEDIMIENTO es un ACTO → PLANIFICADO o COMPLETADO: nunca EXISTENTE (un hallazgo no es un
            // acto). Aceptar «caries planificada» o «extracción existente» falsea el rol de render
            // ({@see ToothEventState::renderRole()}: EXISTENTE→base, PLANIFICADO→todo, COMPLETADO→done) y
            // fabrica un hecho clínico incoherente. La regla vive en UN solo lugar
            // ({@see ToothEventType::allowsState()}), compartida con el guard del catálogo
            // ({@see \App\Models\DentalCatalogItem::booted()}) para que el default de la paleta jamás
            // sea uno que el alta rechace. Si type/state no son valores del enum, Rule::in ya los marcó
            // y aquí no se encadena un segundo error sobre un dato ya inválido.
            $typeEnum = ToothEventType::tryFrom((string) $request->input('type'));
            $stateEnum = ToothEventState::tryFrom((string) $request->input('state'));
            if ($typeEnum !== null && $stateEnum !== null && ! $typeEnum->allowsState($stateEnum)) {
                $message = $typeEnum === ToothEventType::CONDICION
                    ? 'Una condición solo puede ser un hallazgo existente.'
                    : 'Un procedimiento debe estar planificado o completado, no existente.';
                $v->errors()->add('state', $message);
            }
        });

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos inválidos.', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        // El CDT (código de servicio ADA) se toma del CATÁLOGO, jamás del cliente: es la fuente de
        // verdad del código real del ítem — mismo principio anti-spoof que el precio y la tasa de IVA.
        // Un CDT arbitrario en el request adjuntaría un código de servicio que no
        // corresponde al ítem, contaminando cualquier impreso/exportación. Se ignora y se sella el
        // del catálogo (null si el ítem no lo carga; el catálogo no depende de CDT).
        $item = DentalCatalogItem::where('code', $data['catalog_code'])->first();

        $event = DB::transaction(function () use ($data, $patient, $item) {
            return ToothEvent::create([
                ...$data,
                // patient_id y provider_id se sellan server-side: NUNCA se toman del cliente (anti-IDOR/spoof).
                'patient_id' => $patient->id,
                'provider_id' => Auth::id(),
                // La fecha clínica del evento la sella el servidor (captura en línea).
                'performed_at' => now(),
                // CDT sellado desde el catálogo (fuente del código de servicio), no del cliente.
                'cdt_code' => $item?->cdt_code,
                // Naturaleza de "pieza completa" SNAPSHOTEADA desde el catálogo, no del cliente
                // (mismo principio que el CDT/precio/IVA). El evento del odontograma
                // es un log inmutable (NOM-004): si la clínica reclasifica el ítem del catálogo
                // después, este evento histórico conserva su significado clínico. La derivación y los
                // impresos leen la marca del propio evento sin unir al catálogo.
                'is_whole_tooth' => (bool) $item?->is_whole_tooth,
            ]);
        });

        return response()->json(['event' => $this->serialize($event)], 201);
    }

    /**
     * Plan de tratamiento vigente del paciente: los procedimientos PLANIFICADOS
     * derivados del odontograma, con el presupuesto recalculado SIEMPRE server-side.
     *
     * Verdad de dominio: el precio unitario y la TASA DE IVA vienen del CATÁLOGO
     * (nunca del cliente); los montos son SIN IVA y el IVA + total se recalculan aquí POR PARTIDA.
     * La tasa es por servicio (0% exento terapéutico / 16% estético), no una const global — así
     * un acto médico exento no fabrica impuesto. Un procedimiento cuyo ítem no tiene precio cargado
     * se marca no presupuestable (0) sin romper el cálculo.
     */
    public function treatmentPlan(Patient $patient): JsonResponse
    {
        // Mismo candado de objeto que la lectura del odontograma (anti-IDOR de PHI).
        Gate::authorize('viewOdontogram', [ToothEvent::class, $patient]);

        // El plan son los eventos PLANIFICADOS que siguen VIGENTES en el odontograma derivado: si
        // un planificado fue luego completado o reemplazado, deja de estar en el plan (no se cachea).
        $planned = ToothEvent::currentForPatient($patient->id)
            ->filter(fn (ToothEvent $e) => $e->state === ToothEventState::PLANIFICADO)
            ->values();

        // Precio, tasa de IVA Y vigencia del ítem por code en una sola consulta (evita N+1). El
        // catálogo es la fuente del monto, de la tasa fiscal y de si el servicio sigue ofrecido —
        // nunca el cliente.
        $items = DentalCatalogItem::query()
            ->whereIn('code', $planned->pluck('catalog_code')->unique()->all())
            ->get(['code', 'unit_price', 'iva_rate', 'is_active'])
            ->keyBy('code');

        $lines = $planned->map(function (ToothEvent $e) use ($items) {
            $item = $items->get($e->catalog_code);
            $raw = $item?->unit_price;
            $unitPrice = $raw !== null ? round((float) $raw, 2) : 0.0;
            // Tasa POR PARTIDA desde el catálogo. Un ítem sin precio (condición) no se cotiza:
            // su IVA es 0 aunque el ítem tenga tasa cargada.
            $ivaRate = $item !== null ? (float) $item->iva_rate : 0.0;
            $iva = round($unitPrice * $ivaRate, 2);

            return [
                ...$this->serialize($e),
                'unit_price' => $unitPrice,
                'iva_rate' => $ivaRate,
                'iva' => $iva,
                'is_quotable' => $raw !== null,
                // ¿El catálogo AÚN ofrece este servicio? El alta (`store`) exige `is_active` al
                // chartear, pero una pieza planificada sobrevive a que la clínica DESACTIVE después
                // el ítem del catálogo (FK `restrictOnDelete` bloquea el borrado, no la desactivación).
                // Se snapshotea aquí para que el presupuesto no presente en silencio una tarifa de un
                // procedimiento descontinuado como si la clínica lo siguiera realizando.
                'is_offered' => $item !== null && (bool) $item->is_active,
            ];
        })->values();

        // Presupuesto SIEMPRE server-side: el IVA se suma POR PARTIDA (cada una con su tasa del
        // catálogo), no con una tasa global — un acto terapéutico exento no suma impuesto.
        $subtotal = round($lines->sum('unit_price'), 2);
        $iva = round($lines->sum('iva'), 2);
        $total = round($subtotal + $iva, 2);

        // Honestidad del presupuesto (mismo eje que «no fabricar impuesto»): una partida PLANIFICADA
        // cuyo ítem no tiene tarifa cargada (is_quotable=false) NO suma al total —contribuye 0— pero
        // sí es parte del plan. Sin declararlo, el total se ve completo mientras OMITE en silencio N
        // procedimientos sin precio: un impreso/UI que lea solo `budget` presentaría un número mudo
        // que oculta trabajo por cotizar. Se declara el conteo para que el consumidor advierta
        // «N procedimientos sin tarifa» en vez de dar por cerrado un presupuesto incompleto. Escenario
        // real white-label: la clínica agrega un procedimiento al catálogo y aún no le fijó precio.
        $nonQuotableCount = $lines->reject(fn (array $line) => $line['is_quotable'])->count();

        // Honestidad, misma línea (ahora de VIGENCIA, no de tarifa): una partida PLANIFICADA cuyo
        // ítem del catálogo fue DESACTIVADO después de charteada apunta a un servicio que la clínica
        // ya no ofrece. Su tarifa SÍ suma al total —no se descuenta dinero que ya se cotizó ni se
        // toma una decisión de negocio en silencio— pero se declara el conteo para que el consumidor
        // advierta «N procedimientos descontinuados, revísalos» en vez de presentar como vigente un
        // presupuesto anclado a un ítem retirado del catálogo. Si se decide que esas partidas
        // deban EXCLUIRSE del total (re-cotizarse), la bandera por partida (`is_offered`) ya lo permite.
        $discontinuedCount = $lines->reject(fn (array $line) => $line['is_offered'])->count();

        return response()->json([
            'patient_id' => $patient->id,
            'lines' => $lines,
            // Desglose por fase clínica (urgencia→funcional→estética): la clínica
            // secuencia y puede aceptar el plan por fase. Cada subtotal/IVA se recalcula server-side.
            'by_phase' => $this->budgetByPhase($lines),
            // Desglose por PIEZA («plan de tratamiento por pieza»): la clínica
            // explica y cotiza diente por diente. Mismo recálculo server-side que el global.
            'by_tooth' => $this->budgetByTooth($lines),
            'budget' => [
                'subtotal' => $subtotal,
                'iva' => $iva,
                'total' => $total,
                'non_quotable_count' => $nonQuotableCount,
                'discontinued_count' => $discontinuedCount,
            ],
        ]);
    }

    /**
     * Presupuesto agrupado por fase clínica, ordenado por prioridad de ejecución (urgencia primero).
     * Las partidas sin fase caen en un bloque final `null` (aún sin priorizar). Cada subtotal/IVA/total
     * se recalcula server-side desde el catálogo (monto + tasa por partida) — nunca del cliente;
     * el IVA de la fase es la SUMA del IVA de sus partidas, no el subtotal por una
     * tasa global (así una fase con partidas exentas y gravadas cobra lo justo).
     *
     * @param  \Illuminate\Support\Collection<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    private function budgetByPhase(\Illuminate\Support\Collection $lines): array
    {
        return $lines
            ->groupBy(fn (array $line) => $line['phase'] ?? '')
            ->map(function (\Illuminate\Support\Collection $group, string $phaseValue) {
                $phase = $phaseValue === '' ? null : TreatmentPhase::from($phaseValue);
                $subtotal = round($group->sum('unit_price'), 2);
                // IVA por partida (cada una con su tasa del catálogo), sumado dentro de la fase.
                $iva = round($group->sum('iva'), 2);

                return [
                    'phase' => $phase?->value,
                    'phase_label' => $phase?->label(),
                    'order' => $phase?->order(),
                    'count' => $group->count(),
                    // Partidas de esta fase sin tarifa cargada: no suman al subtotal pero SÍ cuentan
                    // en `count`. Declararlo por fase evita presentar el subtotal de una fase como si
                    // ya cubriera todas sus partidas (misma honestidad que el conteo global).
                    'non_quotable_count' => $group->reject(fn (array $line) => $line['is_quotable'])->count(),
                    // Partidas de esta fase que apuntan a un ítem descontinuado (desactivado en el
                    // catálogo tras charteadas): su tarifa SÍ suma al subtotal de la fase, pero se
                    // declara para que el desglose no oculte que la fase depende de un servicio
                    // retirado (misma honestidad de vigencia que el conteo global).
                    'discontinued_count' => $group->reject(fn (array $line) => $line['is_offered'])->count(),
                    'subtotal' => $subtotal,
                    'iva' => $iva,
                    'total' => round($subtotal + $iva, 2),
                ];
            })
            // Orden de ejecución del plan; las partidas sin fase (order null) van al final.
            ->sortBy(fn (array $bucket) => $bucket['order'] ?? PHP_INT_MAX)
            ->values()
            ->all();
    }

    /**
     * Presupuesto agrupado por PIEZA, en orden FDI (cuadrante y posición). Un supernumerario es una
     * pieza DISTINTA de la nominal con la que comparte `tooth_fdi` (misma regla que
     * {@see ToothEvent::currentKey()}): agruparlo por `tooth_fdi` solo sumaría su tratamiento al
     * diente nominal. Cada subtotal/IVA/total se recalcula server-side sumando el IVA por partida
     * (tasa del catálogo), igual que el global y el desglose por fase.
     *
     * @param  \Illuminate\Support\Collection<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    private function budgetByTooth(\Illuminate\Support\Collection $lines): array
    {
        return $lines
            ->groupBy(fn (array $line) => $line['is_supernumerary']
                ? "S{$line['tooth_fdi']}>{$line['neighbor_tooth_fdi']}"
                : (string) $line['tooth_fdi'])
            ->map(function (\Illuminate\Support\Collection $group) {
                $first = $group->first();
                $subtotal = round($group->sum('unit_price'), 2);
                $iva = round($group->sum('iva'), 2);

                return [
                    'tooth_fdi' => $first['tooth_fdi'],
                    'is_supernumerary' => $first['is_supernumerary'],
                    'neighbor_tooth_fdi' => $first['neighbor_tooth_fdi'],
                    'count' => $group->count(),
                    // Misma honestidad que el global y por fase: partidas sin tarifa (no suman) y
                    // partidas de ítems descontinuados (sí suman) se declaran por pieza.
                    'non_quotable_count' => $group->reject(fn (array $line) => $line['is_quotable'])->count(),
                    'discontinued_count' => $group->reject(fn (array $line) => $line['is_offered'])->count(),
                    'subtotal' => $subtotal,
                    'iva' => $iva,
                    'total' => round($subtotal + $iva, 2),
                ];
            })
            // Orden FDI; el supernumerario va justo después de la nominal con la que comparte número.
            ->sortBy([['tooth_fdi', 'asc'], ['is_supernumerary', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Proyección segura de un evento para la API (sin exponer relaciones ni PHI de más).
     *
     * Incluye la metadata de RENDER derivada de los enums (rol semántico + etiquetas clínicas). El
     * odontograma vive en Vue (JS) y NO puede importar los enums PHP: sin exponer aquí el rol y las
     * etiquetas, la UI tendría que re-implementar la lógica del dominio en el cliente y duplicaría la
     * fuente de verdad. Se sirve `state_role` ({@see ToothEventState::renderRole()}: base/todo/done),
     * no un color — los colores concretos son white-label y los resuelve la UI a partir del rol. Las
     * etiquetas son términos clínicos genéricos (no marca), así que exponerlas no rompe white-label.
     */
    private function serialize(ToothEvent $e): array
    {
        return [
            'id' => $e->id,
            'tooth_fdi' => $e->tooth_fdi,
            'surface' => $e->surface?->value,
            'surface_label' => $e->surface?->label(),
            // Naturaleza de pieza completa snapshoteada del catálogo (extracción/ausencia/implante):
            // la UI white-label la renderiza sobre todo el diente sin unir al catálogo.
            'is_whole_tooth' => $e->is_whole_tooth,
            'type' => $e->type->value,
            'type_label' => $e->type->label(),
            'catalog_code' => $e->catalog_code,
            'cdt_code' => $e->cdt_code,
            'state' => $e->state->value,
            'state_label' => $e->state->label(),
            // Rol semántico del render (no color): la UI white-label mapea rol→color por marca.
            'state_role' => $e->state->renderRole(),
            'phase' => $e->phase?->value,
            'phase_label' => $e->phase?->label(),
            'provider_id' => $e->provider_id,
            'is_supernumerary' => $e->is_supernumerary,
            'neighbor_tooth_fdi' => $e->neighbor_tooth_fdi,
            'notes' => $e->notes,
            'performed_at' => $e->performed_at?->toISOString(),
        ];
    }
}
