<?php

namespace App\Http\Controllers;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\ToothSurface;
use App\Enums\TreatmentPhase;
use App\Models\ToothEvent;
use Illuminate\Http\JsonResponse;

/**
 * Referencia de piezas y superficies del odontograma: el MAPA de dentición que
 * la UI Vue del odontograma necesita para dibujar su rejilla de dientes y ofrecer, por pieza, solo
 * las superficies anatómicamente válidas.
 *
 * ¿Por qué un endpoint y no calcularlo en JS? El servidor ya es la fuente de verdad de dos reglas
 * del dominio: qué números FDI son piezas reales ({@see ToothEvent::assertValidFdi()} — cuadrantes
 * 1-4 hasta 8 posiciones, temporales 5-8 solo hasta 5) y qué región tiene cada pieza
 * ({@see ToothEvent::isAnteriorFdi()} — posiciones 1-3 anteriores con borde INCISAL, 4-8 posteriores
 * con cara OCLUSAL). El alta de eventos ({@see OdontogramController::store()}) RECHAZA (422) una
 * superficie incisal sobre un posterior o una oclusal sobre un anterior. Si la UI construyera la
 * rejilla y su selector de superficie re-implementando esas reglas en JS, duplicaría la fuente de
 * verdad (el mismo antipatrón que evita {@see OdontogramController::serialize()} exponiendo el rol
 * de render en vez de recalcularlo en el cliente) y podría ofrecer una superficie que el servidor
 * rechaza. Aquí se sirve la dentición derivada del dominio, una sola vez —incluidas la numeración
 * UNIVERSAL (ADA) ({@see ToothEvent::universalNotation()}) y el símbolo PALMER intra-cuadrante
 * ({@see ToothEvent::palmerNotation()}) de cada pieza, para el render configurable de notaciones
 * (FDI/Universal/Palmer) que pide el diseño del odontograma sin re-implementar las conversiones en JS, y el
 * GRUPO anatómico ({@see ToothEvent::toothGroup()}: incisivo/canino/premolar/molar) para agrupar o
 * rotular las piezas por su clase sin que la UI equivoque los molares de leche con premolares—.
 * Junto al mapa de piezas
 * expone la LEYENDA del render (estado→rol semántico, tipo, y fase→orden de ejecución) por el mismo
 * motivo: son enums PHP que el cliente Vue no puede importar y que, hardcodeados en JS, duplicarían
 * la fuente de verdad del dominio (colores por estado, orden urgencia→funcional→estética).
 *
 * NO es PHI: es la nomenclatura FDI universal, igual para toda clínica (white label). Se gatea con
 * la misma capacidad de escritura clínica que la paleta del catálogo (least privilege: solo quien
 * chartea necesita el mapa de piezas).
 */
class OdontogramReferenceController extends Controller
{
    /** Mapa de dentición (piezas FDI válidas + su región + superficies permitidas) y catálogo de superficies. */
    public function teeth(): JsonResponse
    {
        return response()->json([
            // Todas las superficies con su etiqueta clínica (la UI las rotula sin importar el enum PHP).
            'surfaces' => array_map(fn (ToothSurface $s) => [
                'value' => $s->value,
                'label' => $s->label(),
            ], ToothSurface::cases()),
            // Leyenda del render: estado→rol semántico, tipo y fase→orden. Misma razón que las
            // superficies y la metadata por evento ({@see OdontogramController::serialize()}): el
            // cliente Vue NO puede importar los enums PHP, así que si la leyenda de colores
            // (existente=base / planificado=todo / completado=done) y el orden de fases
            // (urgencia→funcional→estética) se hardcodearan en JS, duplicarían la fuente de verdad
            // del dominio y podrían divergir de lo que valida el alta. Se sirven aquí una sola vez.
            'states' => array_map(fn (ToothEventState $s) => [
                'value' => $s->value,
                'label' => $s->label(),
                // Rol semántico (no color): la UI white-label mapea rol→color por marca.
                'render_role' => $s->renderRole(),
                // ¿Este estado admite una FASE clínica? Solo el PLANIFICADO (el plan de tratamiento se
                // secuencia por fase; un hallazgo existente o un procedimiento completado no). Derivado
                // de la MISMA regla que valida el alta ({@see OdontogramController::store()}) desde la
                // fuente única ({@see ToothEventState::acceptsPhase()}): la UI muestra el selector de
                // fase solo en los estados que lo aceptan y no ofrece uno que el alta rechace (422) —
                // mismo motivo que `allowed_surfaces` por pieza y `allowed_states` por tipo: no
                // re-implementar la máquina de estados del odontograma en JS.
                'accepts_phase' => $s->acceptsPhase(),
            ], ToothEventState::cases()),
            'types' => array_map(fn (ToothEventType $t) => [
                'value' => $t->value,
                'label' => $t->label(),
                // Estados que el alta ACEPTA para esta naturaleza de evento, derivados de la MISMA
                // regla que valida el alta ({@see OdontogramController::store()}) y sella el ORM
                // ({@see ToothEvent}): una CONDICIÓN es un hallazgo → solo EXISTENTE; un
                // PROCEDIMIENTO es un acto → PLANIFICADO o COMPLETADO, nunca EXISTENTE. La UI ofrece
                // por tipo solo estos estados y no fabrica uno que el alta rechace (422) —mismo
                // motivo que `allowed_surfaces` por pieza: no re-implementar la máquina de estados
                // del odontograma en JS (duplicaría la fuente de verdad y podría divergir).
                'allowed_states' => $this->allowedStates($t),
            ], ToothEventType::cases()),
            // Fases ORDENADAS por su prioridad de ejecución del dominio (no por orden de declaración):
            // la UI puede confiar en que el orden del arreglo ES el orden del plan, igual que el
            // presupuesto por fase ({@see OdontogramController::budgetByPhase()}).
            'phases' => $this->phases(),
            'teeth' => $this->dentition(),
        ]);
    }

    /**
     * Fases clínicas del plan de tratamiento, ordenadas por su prioridad de ejecución del dominio
     * ({@see TreatmentPhase::order()}: urgencia→funcional→estética). El orden lo fija el dominio, no
     * la UI — se sirve ya secuenciado para que el cliente no re-implemente la prioridad.
     *
     * @return array<int,array<string,mixed>>
     */
    private function phases(): array
    {
        $phases = TreatmentPhase::cases();
        usort($phases, fn (TreatmentPhase $a, TreatmentPhase $b) => $a->order() <=> $b->order());

        return array_map(fn (TreatmentPhase $p) => [
            'value' => $p->value,
            'label' => $p->label(),
            'order' => $p->order(),
        ], $phases);
    }

    /**
     * Dentición completa derivada del dominio: recorre los cuadrantes 1-8 y sus posiciones, y deja
     * pasar solo los números que {@see ToothEvent::assertValidFdi()} acepta como piezas reales (así
     * la lista de piezas y la validación de alta comparten UNA sola definición de la notación FDI).
     *
     * @return array<int,array<string,mixed>>
     */
    private function dentition(): array
    {
        $teeth = [];

        // Cuadrantes 1-4 permanentes (hasta 8 posiciones), 5-8 temporales (hasta 5). El rango amplio
        // lo filtra assertValidFdi: no se replica aquí el límite por cuadrante, se delega en el dominio.
        for ($quadrant = 1; $quadrant <= 8; $quadrant++) {
            for ($position = 1; $position <= 8; $position++) {
                $fdi = $quadrant * 10 + $position;

                try {
                    ToothEvent::assertValidFdi($fdi);
                } catch (\InvalidArgumentException) {
                    continue; // No es una pieza real (p. ej. 56-58 temporal): fuera de la rejilla.
                }

                $isAnterior = ToothEvent::isAnteriorFdi($fdi);

                $teeth[] = [
                    'fdi' => $fdi,
                    // Numeración UNIVERSAL (ADA) DERIVADA del FDI (permanentes 1-32, temporales A-T):
                    // el diseño del odontograma pide render configurable de notaciones sobre el MISMO dato
                    // canónico. La conversión es una regla fija del dominio ({@see ToothEvent::universalNotation()});
                    // se sirve aquí para que la UI que renderice en Universal no la re-implemente en JS
                    // (misma razón que `is_anterior`/`allowed_surfaces`). La notación Palmer —su
                    // representación textual (número/letra + cuadrante) es ambigua sin glifos— queda para
                    // una rebanada posterior. El dato base sigue siendo el FDI.
                    'universal' => ToothEvent::universalNotation($fdi),
                    // Símbolo PALMER intra-cuadrante DERIVADO del FDI (permanentes 1-8, temporales
                    // A-E): la tercera notación del odontograma. Es una regla fija del dominio
                    // ({@see ToothEvent::palmerNotation()}). Se sirve SOLO el símbolo; el corchete de
                    // cuadrante que completa la notación Palmer (⌐ ¬ L Γ, sin forma ASCII estándar) lo
                    // dibuja la UI a partir del `quadrant` de abajo —es decisión de render white-label,
                    // no dato del dominio—. Igual que `universal`: la UI la RECIBE, no la re-implementa.
                    'palmer' => ToothEvent::palmerNotation($fdi),
                    'quadrant' => $quadrant,
                    'position' => $position,
                    // Permanente (cuadrantes 1-4) vs temporal/de leche (5-8): la UI puede separar arcadas.
                    'dentition' => $quadrant <= 4 ? 'permanent' : 'temporary',
                    // Anterior (incisivo/canino, borde incisal) vs posterior (premolar/molar, cara oclusal).
                    'is_anterior' => $isAnterior,
                    // GRUPO anatómico (incisivo/canino/premolar/molar) DERIVADO del FDI: clasificación
                    // fija de la anatomía dental, no una etiqueta de marca. Se sirve como clave semántica
                    // (la UI white-label la rotula, igual que `render_role`) porque tiene una trampa que
                    // un mapeo en JS suele fallar: en la dentición TEMPORAL las posiciones 4-5 son MOLARES
                    // de leche, NO premolares ({@see ToothEvent::toothGroup()}). La UI que agrupe o
                    // etiquete piezas por su clase la RECIBE, no la re-implementa (misma razón que
                    // `is_anterior`/`universal`); es más fina que `is_anterior` (con la que es coherente:
                    // incisivo/canino ⟺ anterior).
                    'tooth_group' => ToothEvent::toothGroup($fdi),
                    // ARCADA (maxilar/superior vs mandibular/inferior) y LADO anatómico del PACIENTE
                    // (derecho/izquierdo) DERIVADOS del FDI: juntos ubican la pieza en la boca para que
                    // la UI maquete los cuatro cuadrantes SIN re-derivar el mapeo cuadrante→posición en
                    // JS (misma razón que `universal`/`tooth_group`). El `quadrant` ya se expone, pero
                    // convertirlo a arcada/lado en el cliente tiene una trampa: el lado es el ANATÓMICO
                    // del paciente, no el visual — al verlo de frente su lado derecho queda a la
                    // izquierda del observador, así que el odontograma se dibuja «en espejo»
                    // ({@see ToothEvent::toothSide()}). Servirlos desde el dominio evita esa inversión.
                    'arch' => ToothEvent::toothArch($fdi),
                    'side' => ToothEvent::toothSide($fdi),
                    // Pieza HOMÓLOGA CONTRALATERAL (el mismo diente del OTRO lado de la MISMA arcada)
                    // DERIVADA del FDI: el «diente espejo» a través de la línea media (11↔21, 46↔36).
                    // Se sirve desde el dominio ({@see ToothEvent::contralateralFdi()}) porque tiene
                    // una trampa que un mapeo en JS suele fallar: conserva la ARCADA y voltea el LADO
                    // —no al revés— y no es «±10 al cuadrante» a ciegas, sino el cuadrante PAREJA. La UI
                    // la RECIBE para maquetar cada arcada EN ESPEJO y ofrecer la comparación con la
                    // pieza simétrica, sin re-implementar el reflejo de la línea media en JS (misma
                    // razón que `arch`/`side`, con las que es coherente: misma arcada, lado opuesto).
                    // Nunca es null (toda pieza tiene su homóloga); es simétrica (su propia inversa).
                    'contralateral' => ToothEvent::contralateralFdi($fdi),
                    // Pieza ANTAGONISTA (la que OCLUYE contra esta, en la arcada OPUESTA y el MISMO
                    // lado) DERIVADA del FDI: el «diente que muerde» de enfrente (11↔41, 26↔36), para
                    // el análisis de OCLUSIÓN (contactos, desgaste por par oclusal,
                    // extrusión sin antagonista). Se sirve desde el dominio
                    // ({@see ToothEvent::antagonistFdi()}) porque tiene una trampa que un mapeo en JS
                    // suele fallar: es el ESPEJO del contralateral —conserva el LADO y voltea la ARCADA,
                    // no al revés— y usa OTRO emparejamiento de cuadrantes (antagonista 1↔4/2↔3/5↔8/6↔7,
                    // contralateral 1↔2/3↔4/5↔6/7↔8). Es el antagonista NOMINAL (misma posición); la
                    // oclusión real es 1:2 y ese detalle es estado clínico, no derivable del FDI. La UI
                    // lo RECIBE para enfrentar pares oclusales sin re-implementar el emparejamiento en JS
                    // (misma razón que `arch`/`side`/`contralateral`, con los que es coherente: mismo
                    // lado, arcada opuesta). Nunca es null; es simétrico (su propia inversa).
                    'antagonist' => ToothEvent::antagonistFdi($fdi),
                    // Vecinos MESIAL y DISTAL de la pieza DERIVADOS del FDI: los dos contactos
                    // interproximales que la UI del odontograma dibuja y sobre los que se chartean las
                    // caries/restauraciones «entre dos dientes». Se sirven desde el dominio
                    // ({@see ToothEvent::mesialNeighborFdi()} / {@see ToothEvent::distalNeighborFdi()})
                    // porque tienen una trampa que un mapeo en JS suele fallar: el vecino MESIAL del
                    // incisivo central CRUZA la línea media al cuadrante contrario (11↔21, no 11→12), y
                    // la pieza más posterior de cada cuadrante NO tiene vecino distal (null). La mesial
                    // nunca es null (todo diente contacta hacia la línea media); la distal sí, en el
                    // último molar. Misma razón que `arch`/`side`/`permanent_successor`: la UI los
                    // RECIBE, no re-implementa el cruce de la línea media ni el tope por cuadrante.
                    'mesial_neighbor' => ToothEvent::mesialNeighborFdi($fdi),
                    'distal_neighbor' => ToothEvent::distalNeighborFdi($fdi),
                    // Pieza PERMANENTE que SUCEDE a este temporal (o null) DERIVADA del FDI: la relación
                    // de dentición MIXTA que el odontograma pediátrico chartea. Se
                    // sirve desde el dominio ({@see ToothEvent::permanentSuccessorFdi()}) porque tiene
                    // una trampa que un mapeo en JS suele fallar: los MOLARES de leche (posiciones 4-5)
                    // son sucedidos por PREMOLARES —el grupo anatómico cambia entre temporal y sucesor—,
                    // y los molares permanentes no tienen predecesor temporal. Las piezas permanentes
                    // traen null (ya son definitivas). La UI que enlace la dentición mixta lo RECIBE, no
                    // lo re-implementa (misma razón que `universal`/`tooth_group`/`arch`/`side`).
                    'permanent_successor' => ToothEvent::permanentSuccessorFdi($fdi),
                    // Diente TEMPORAL que esta PERMANENTE reemplazó (o null) DERIVADO del FDI: la
                    // relación INVERSA de `permanent_successor`, que completa el enlace BIDIRECCIONAL
                    // de la dentición mixta. Se expone en la fila de la permanente
                    // porque su `permanent_successor` es siempre null y sin este campo la UI tendría
                    // que INVERTIR el mapa de sucesores en JS para saber qué diente de leche ocupaba
                    // este lugar. Misma trampa que el sucesor, en inverso: un PREMOLAR permanente fue
                    // precedido por un MOLAR de leche (el grupo cambia) y los MOLARES permanentes
                    // (posiciones 6-8) no tienen predecesor —erupcionan sin diente de leche—. La UI que
                    // enlace la dentición mixta lo RECIBE, no lo re-implementa
                    // ({@see \App\Models\ToothEvent::permanentPredecessorFdi()}).
                    'permanent_predecessor' => ToothEvent::permanentPredecessorFdi($fdi),
                    // ¿Pieza SUCEDÁNEA? DERIVADO del FDI: true solo para las PERMANENTES que reemplazan
                    // a una temporal (incisivos, caninos y premolares). Se sirve desde el dominio
                    // ({@see ToothEvent::isSuccedaneous()}) porque tiene una trampa que un mapeo en JS
                    // suele fallar: NO toda permanente es sucedánea —los MOLARES permanentes (6-8) son
                    // ACCESIONALES, erupcionan sin diente de leche que reemplazar—, así que un render que
                    // asuma «permanente ⇒ reemplazó a una temporal» dibujaría un enlace falso «reemplaza
                    // a la temporal X» sobre el molar de los 6 años. Un TEMPORAL también da false, pero
                    // por ser la primera dentición (se separa con `dentition`). Se deriva de la MISMA
                    // fuente que `permanent_predecessor` (sucedánea ⟺ tiene predecesor) → invariante
                    // verificable. La UI lo RECIBE para decidir a qué permanentes dibujar el enlace.
                    'is_succedaneous' => ToothEvent::isSuccedaneous($fdi),
                    // Número NOMINAL de RAÍCES de la pieza DERIVADO del FDI: el dato de referencia
                    // para el charteo ENDODÓNTICO —cuántas raíces tiene el diente al
                    // que se planea o registra un tratamiento de conductos, para sembrar su esquema
                    // radicular—. Se sirve desde el dominio ({@see ToothEvent::rootCount()}) porque
                    // tiene una trampa que un mapeo en JS suele fallar: NO es función del grupo solo,
                    // hay que cruzarlo con la ARCADA (molares SUPERIORES 3 raíces / INFERIORES 2, igual
                    // en permanentes y molares de leche) y, en un caso, con la posición (el PRIMER
                    // premolar superior tiene 2, el resto de premolares 1). La UI lo RECIBE, no
                    // re-implementa el cruce grupo×arcada ni la excepción del premolar (misma razón que
                    // `tooth_group`/`arch`). Es el conteo NOMINAL de libro de texto (como el antagonista
                    // es el nominal): la morfología radicular real varía por paciente y se chartea desde
                    // la radiografía, no se deriva del FDI. Nunca es null (toda pieza tiene ≥1 raíz).
                    'root_count' => ToothEvent::rootCount($fdi),
                    // SEXTANTE de la boca (clave semántica) DERIVADO del FDI: la segmentación estándar
                    // en SEIS regiones —dos posteriores y una anterior por arcada— con la que el
                    // odontograma agrupa piezas y resume hallazgos por zona (y sobre la que se puntúan
                    // los índices periodontales CPI/CPITN). Se sirve desde el dominio
                    // ({@see ToothEvent::sextant()}) porque tiene una trampa que un mapeo en JS suele
                    // fallar: el sextante ANTERIOR cruza la línea media —de canino a canino, los DOS
                    // cuadrantes de la arcada— así que un anterior derecho y su homólogo izquierdo caen
                    // en el MISMO sextante (13 y 23 son `upper_anterior`); un mapeo «un sextante por
                    // cuadrante» partiría ese segmento en dos. Los posteriores sí van por cuadrante,
                    // separados por lado. Se devuelve como clave semántica (la UI white-label la rotula,
                    // igual que `arch`/`side`/`tooth_group`) para no fijar una numeración 1-6 que difiere
                    // entre convenciones; compone arcada/región/lado ya expuestos, coherente con ellos
                    // (misma razón que `tooth_group`/`arch`). El SCORE clínico del CPI es examen
                    // periodontal, fuera de esta referencia; aquí solo va la zona. Nunca es null.
                    'sextant' => ToothEvent::sextant($fdi),
                    // Nombre CLÍNICO de las superficies LIBRES (no interproximales) de la pieza,
                    // DERIVADO del FDI: la cara VESTIBULAR se llama `labial` en los anteriores (miran al
                    // labio) y `buccal` en los posteriores (miran al carrillo); la cara LINGUAL se llama
                    // `palatal` en la arcada superior (mira al paladar) y `lingual` en la inferior (mira
                    // a la lengua). El enum ToothSurface guarda UNA cara canónica por cada una ('V'/'L')
                    // —el charteo registra un único valor y no se parte el catálogo—, pero su NOMBRE
                    // clínico cambia con la pieza y es lo que el clínico lee/dicta en la ficha. Se sirven
                    // desde el dominio ({@see ToothEvent::vestibularSurfaceName()} /
                    // {@see ToothEvent::lingualSurfaceName()}) como claves semánticas (la UI white-label
                    // las rotula, igual que `side`/`arch`) porque tienen una trampa que un mapeo en JS
                    // suele fallar: las dos se rigen por EJES DISTINTOS —la vestibular por la REGIÓN
                    // anterior/posterior (labial⟺anterior), la lingual por la ARCADA (palatal⟺superior)—,
                    // así que un mapeo con un solo criterio las equivoca (rotula «labial» un molar o
                    // «lingual» un diente superior). La UI que rotule las caras de cada pieza las RECIBE,
                    // no re-implementa la nomenclatura en JS (misma razón que `tooth_group`/`arch`).
                    'vestibular_surface' => ToothEvent::vestibularSurfaceName($fdi),
                    'lingual_surface' => ToothEvent::lingualSurfaceName($fdi),
                    // Nombre ANATÓMICO específico de la pieza (incisivo central, primer molar…) DERIVADO
                    // del FDI: el rótulo con el que el clínico nombra CADA diente, más fino que
                    // `tooth_group` (que solo da la CLASE incisivo/canino/premolar/molar). Se sirve desde
                    // el dominio ({@see ToothEvent::toothName()}) como clave semántica (la UI white-label
                    // la rotula, igual que `tooth_group`/`sextant`) porque tiene una trampa que un mapeo en
                    // JS suele fallar: el ORDINAL se reinicia por grupo —la posición 6 es el PRIMER molar,
                    // no el «sexto»; los incisivos son CENTRAL (1) y LATERAL (2)— y en la dentición
                    // TEMPORAL las posiciones 4-5 son molares de leche (1º/2º), no premolares. La MISMA
                    // clave first_molar/second_molar cubre permanente y de leche; `dentition` los separa
                    // (igual que en `tooth_group`). Se deriva del MISMO `tooth_group` → no puede divergir
                    // de él (el prefijo de clase del nombre ES el grupo, invariante verificable). La UI lo
                    // RECIBE, no re-implementa el ordinal por grupo ni la excepción del molar de leche.
                    'tooth_name' => ToothEvent::toothName($fdi),
                    // Superficies que el alta ACEPTA para esta pieza: un anterior no admite oclusal, un
                    // posterior no admite incisal (misma regla que valida store). Mesial/distal/vestibular/
                    // lingual aplican a todas. La UI ofrece solo estas y no fabrica una superficie que 422.
                    'allowed_surfaces' => $this->allowedSurfaces($isAnterior),
                ];
            }
        }

        return $teeth;
    }

    /**
     * Superficies permitidas para una pieza según su región, derivadas de la MISMA regla que valida
     * el alta ({@see OdontogramController::store()}) y sella el ORM ({@see ToothEvent}): la oclusal
     * es de posteriores, la incisal de anteriores; el resto aplica a cualquier pieza. Se delega la
     * DECISIÓN en la fuente única de verdad ({@see ToothSurface::appliesToRegion()}) para que lo que
     * la UI OFRECE no pueda divergir de lo que el alta ACEPTA (antes esta regla estaba triplicada).
     *
     * @return array<int,string>
     */
    private function allowedSurfaces(bool $isAnterior): array
    {
        return array_values(array_map(
            fn (ToothSurface $s) => $s->value,
            array_filter(
                ToothSurface::cases(),
                fn (ToothSurface $s) => $s->appliesToRegion($isAnterior)
            )
        ));
    }

    /**
     * Estados que el alta ACEPTA para una naturaleza de evento, derivados de la MISMA regla que
     * valida el alta ({@see OdontogramController::store()}) y sella el ORM ({@see ToothEvent}): una
     * CONDICIÓN es un hallazgo → solo EXISTENTE; un PROCEDIMIENTO es un acto → PLANIFICADO o
     * COMPLETADO, nunca EXISTENTE. Se delega la DECISIÓN en la fuente única de verdad
     * ({@see ToothEventType::allowsState()}) —la MISMA que consulta el guard del catálogo
     * ({@see \App\Models\DentalCatalogItem})— para que el selector de estado por tipo de la UI no
     * pueda ofrecer un estado que el alta rechace (422). Mismo patrón que {@see self::allowedSurfaces()}
     * por pieza: la máquina de estados del odontograma vive en el dominio, no re-implementada en JS.
     *
     * @return array<int,string>
     */
    private function allowedStates(ToothEventType $type): array
    {
        return array_values(array_map(
            fn (ToothEventState $s) => $s->value,
            array_filter(
                ToothEventState::cases(),
                fn (ToothEventState $s) => $type->allowsState($s)
            )
        ));
    }
}
