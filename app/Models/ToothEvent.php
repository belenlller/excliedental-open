<?php

namespace App\Models;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\ToothSurface;
use App\Enums\TreatmentPhase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Evento del odontograma (append-only). El odontograma vigente se DERIVA — nunca se cachea:
 * ver {@see self::currentForPatient()}. No hay update de dominio: corregir = agregar un evento.
 */
class ToothEvent extends Model
{
    protected $fillable = [
        'patient_id', 'tooth_fdi', 'surface', 'is_whole_tooth', 'type', 'catalog_code', 'cdt_code',
        'state', 'phase', 'provider_id', 'is_supernumerary', 'neighbor_tooth_fdi', 'notes', 'performed_at',
    ];

    protected $casts = [
        'tooth_fdi' => 'integer',
        'neighbor_tooth_fdi' => 'integer',
        'surface' => ToothSurface::class,
        // Naturaleza de "pieza completa" SNAPSHOTEADA desde el catálogo al alta (NOM-004: el evento
        // no se reinterpreta si el catálogo se reclasifica después). El controlador la sella; el
        // cliente nunca la aporta. Ver la migración add_is_whole_tooth_to_tooth_events.
        'is_whole_tooth' => 'boolean',
        'type' => ToothEventType::class,
        'state' => ToothEventState::class,
        'phase' => TreatmentPhase::class,
        'is_supernumerary' => 'boolean',
        'performed_at' => 'datetime',
    ];

    /**
     * Sella el append-only del log del odontograma a nivel del ORM (NOM-004, igual
     * que audit_log): corregir = agregar un evento, jamás mutar ni borrar uno ya persistido. Hasta
     * ahora la invariante la sostenía SOLO la convención (el controlador no expone update/delete);
     * cualquier `->update()`/`->save()` sobre un evento existente o `->delete()` de un evento la
     * habría corrompido en silencio. Aquí un intento así LANZA en vez de tocar el expediente clínico.
     *
     * El único borrado legítimo —la cascada al eliminar al paciente (FK cascadeOnDelete de la
     * migración)— ocurre a nivel de BD y NO dispara estos eventos de modelo, así que no se ve afectado.
     */
    protected static function booted(): void
    {
        // Coherencia estado↔tipo sellada en el ORM, no solo en el controlador (misma línea que el
        // append-only de abajo: la invariante no debe depender de que UNA puerta la respete). La
        // máquina de estados del odontograma no es libre (estados por enum): una
        // CONDICIÓN es un HALLAZGO → solo EXISTENTE; un PROCEDIMIENTO es un ACTO → PLANIFICADO o
        // COMPLETADO, nunca EXISTENTE. Hasta ahora esta coherencia la sostenían SOLO la validación de
        // {@see \App\Http\Controllers\OdontogramController::store()} y el guard del catálogo
        // ({@see \App\Models\DentalCatalogItem::booted()}); un `ToothEvent::create()` directo (seeder,
        // import, futuro controlador, prueba) podía persistir «caries planificada» o «extracción
        // existente» —un hecho clínico incoherente que falsea el rol de render
        // ({@see \App\Enums\ToothEventState::renderRole()}) y contamina el plan de tratamiento—. Se
        // sella con la MISMA regla ÚNICA que las otras dos puertas ({@see \App\Enums\ToothEventType::allowsState()})
        // para que las tres capas de escritura no puedan divergir. Va en `creating` (no `saving`):
        // el `updating` de abajo ya prohíbe toda mutación, así que esta coherencia solo interesa al
        // ALTA del evento inmutable.
        static::creating(function (ToothEvent $event): void {
            // Notación FDI sellada en el ORM, no solo en el controlador (misma línea que las
            // coherencias de abajo: la invariante no debe depender de que UNA puerta la respete).
            // Una pieza NOMINAL debe existir en la notación FDI ({@see self::assertValidFdi()}:
            // cuadrantes 1-8, posiciones 1-8 permanentes / 1-5 temporales); un `tooth_fdi` fuera de
            // rango (99, o un molar de leche inexistente 56) es un diente que no existe y falsearía
            // el charteo. Un SUPERNUMERARIO queda deliberadamente FUERA de notación (es una pieza
            // EXTRA, por eso su `tooth_fdi` no se valida), pero la pieza VECINA a la que se liga
            // (`neighbor_tooth_fdi`), cuando se declara, SÍ es nominal y debe ser FDI válida: de ella
            // se derivan la región anatómica ({@see self::isAnteriorFdi()}) y la identidad de
            // derivación ({@see self::currentKey()}), así que una vecina inexistente los corrompe.
            // Hasta ahora esta validez la sostenía SOLO
            // {@see \App\Http\Controllers\OdontogramController::store()} (assertValidFdi en :88/:119/:153);
            // un `ToothEvent::create()` directo (seeder, import, futuro controlador, prueba) la
            // evadía. Se reusa el MISMO validador de dominio (fuente única de verdad) y va en
            // `creating` como las demás coherencias: al alta del log inmutable.
            if (! $event->is_supernumerary && $event->tooth_fdi !== null) {
                self::assertValidFdi((int) $event->tooth_fdi);
            }
            if ($event->neighbor_tooth_fdi !== null) {
                self::assertValidFdi((int) $event->neighbor_tooth_fdi);
            }

            // Coherencia vecino↔supernumerario sellada en el ORM, no solo en el controlador (misma
            // línea que las demás: la invariante no debe depender de que UNA puerta la respete). La
            // pieza VECINA (`neighbor_tooth_fdi`) es la relación que DEFINE a un supernumerario: una
            // pieza EXTRA fuera de la notación FDI, LIGADA a una pieza nominal contigua.
            // Tres reglas recíprocas, todas autocontenidas en los campos del evento (no dependen
            // del catálogo), hasta ahora sostenidas SOLO por
            // {@see \App\Http\Controllers\OdontogramController::store()} (:106-134); un
            // `ToothEvent::create()` directo (seeder, import, futuro controlador, prueba) las evadía:
            //  (a) Un SUPERNUMERARIO DEBE declarar su vecina. Sin ella la clave de derivación colapsa a
            //      "S{fdi}>?:{surface}" ({@see self::currentKey()}): dos supernumerarios distintos del
            //      mismo número y superficie sin vecina COLISIONARÍAN en el vigente y uno desaparecería
            //      del odontograma; además la coherencia superficie↔anatomía de abajo se quedaría sin
            //      pieza de referencia (hoy no dispara si el supernumerario no tiene vecina).
            //  (b) La vecina SOLO aplica a un supernumerario: una pieza NOMINAL con vecina es un dato sin
            //      sentido (el ligado a una contigua es propio de la pieza extra, no de la nominal).
            //  (c) Un supernumerario NO puede ser su propia vecina: se liga a OTRA pieza nominal.
            if ($event->is_supernumerary && $event->neighbor_tooth_fdi === null) {
                throw new \LogicException(
                    'Evento del odontograma incoherente: un supernumerario debe declarar la pieza vecina nominal a la que se liga.'
                );
            }
            if (! $event->is_supernumerary && $event->neighbor_tooth_fdi !== null) {
                throw new \LogicException(
                    'Evento del odontograma incoherente: la pieza vecina solo aplica a un supernumerario (pieza extra ligada a una nominal contigua).'
                );
            }
            if ($event->is_supernumerary
                && $event->neighbor_tooth_fdi !== null
                && (int) $event->neighbor_tooth_fdi === (int) $event->tooth_fdi) {
                throw new \LogicException(
                    'Evento del odontograma incoherente: un supernumerario no puede ser su propia pieza vecina; se liga a otra pieza nominal.'
                );
            }

            if ($event->type !== null
                && $event->state !== null
                && ! $event->type->allowsState($event->state)) {
                throw new \LogicException(
                    "Evento del odontograma incoherente: el estado '{$event->state->value}' no aplica al tipo '{$event->type->value}'."
                );
            }

            // Coherencia fase↔estado sellada en el ORM, no solo en el controlador (misma línea que
            // las demás: la invariante no debe depender de que UNA puerta la respete). La FASE CLÍNICA
            // (urgencia→funcional→estética) SECUENCIA el plan de tratamiento y por definición solo
            // existe en partidas PLANIFICADAS ({@see \App\Enums\TreatmentPhase}): un
            // hallazgo EXISTENTE (una caries) o un procedimiento ya COMPLETADO no se "prioriza" —lo que
            // se secuencia es el trabajo por hacer—. Hasta ahora esta coherencia la sostenía SOLO la
            // validación de {@see \App\Http\Controllers\OdontogramController::store()} (:98-101, que
            // rechaza 422 una fase sobre un estado no planificado); un `ToothEvent::create()` directo
            // (seeder, import, futuro controlador, prueba) con una `phase` sobre un estado EXISTENTE o
            // COMPLETADO persistiría DATO MUERTO: el desglose por fase del presupuesto solo agrupa
            // partidas PLANIFICADAS ({@see \App\Http\Controllers\OdontogramController::treatmentPlan()}
            // filtra por PLANIFICADO antes de {@see \App\Http\Controllers\OdontogramController::budgetByPhase()}),
            // así que esa fase nunca afloraría en ningún cálculo pero contaminaría el log inmutable con
            // una prioridad que el dominio no reconoce. Es una invariante AUTOCONTENIDA en los propios
            // campos del evento (no depende del catálogo), así que se sella aquí, en el alta del log
            // inmutable, igual que las coherencias estado↔tipo y superficie↔pieza-completa.
            if ($event->phase !== null && $event->state !== ToothEventState::PLANIFICADO) {
                throw new \LogicException(
                    "Evento del odontograma incoherente: la fase clínica '{$event->phase->value}' solo aplica a partidas planificadas, no a un estado '{$event->state?->value}'."
                );
            }

            // Coherencia superficie↔pieza-completa sellada en el ORM, no solo en el controlador
            // (misma línea que la de arriba: la invariante no debe depender de que UNA puerta la
            // respete). Un evento de PIEZA COMPLETA (extracción, ausencia, implante — is_whole_tooth)
            // actúa sobre TODO el diente y NO lleva superficie: una pieza extraída/ausente no tiene
            // caras M/D/V/L/O/I sobre las que chartear. Hasta ahora esta coherencia la sostenían SOLO
            // la validación de {@see \App\Http\Controllers\OdontogramController::store()} (que rechaza
            // 422 una superficie sobre un ítem de pieza completa) y el sellado del snapshot del
            // catálogo; un `ToothEvent::create()` directo (seeder, import, futuro controlador, prueba)
            // con is_whole_tooth=true Y una superficie fabricaría un hallazgo anatómicamente imposible
            // que además PARTE EN DOS claves de derivación ({@see self::currentKey()}: "{fdi}:*" para
            // la pieza completa vs "{fdi}:{surface}") lo que es una sola pieza — el colapso pieza
            // completa ({@see self::collapseWholeTooth()}) solo indexa por la clave ":*", así que el
            // gemelo con superficie escaparía a la eviction y coexistiría con la pieza removida. Es una
            // invariante AUTOCONTENIDA en los propios campos del evento (no depende del catálogo), así
            // que se sella aquí, en el alta del log inmutable, igual que la coherencia estado↔tipo.
            if ($event->is_whole_tooth && $event->surface !== null) {
                throw new \LogicException(
                    "Evento del odontograma incoherente: un evento de pieza completa (is_whole_tooth) actúa sobre todo el diente y no admite una superficie ('{$event->surface->value}')."
                );
            }

            // Coherencia superficie↔anatomía sellada en el ORM, no solo en el controlador (misma
            // línea que las dos de arriba: la invariante no debe depender de que UNA puerta la
            // respete). La superficie INCISAL es el BORDE de corte de los dientes ANTERIORES
            // (incisivos y caninos) y la OCLUSAL la cara MASTICATORIA de los POSTERIORES (premolares
            // y molares): chartear una "incisal" sobre un molar —o una "oclusal" sobre un incisivo—
            // es un hallazgo anatómicamente IMPOSIBLE que falsea el charteo. Hasta ahora esta
            // coherencia la sostenía SOLO la validación de
            // {@see \App\Http\Controllers\OdontogramController::store()}; un `ToothEvent::create()`
            // directo (seeder, import, futuro controlador, prueba) la evadía. La región anatómica se
            // deriva de los PROPIOS campos del evento —igual que {@see self::isAnteriorFdi()}, de la
            // sola notación FDI—: una pieza NOMINAL la fija por su `tooth_fdi`; un SUPERNUMERARIO
            // (fuera de notación) la HEREDA de la pieza VECINA nominal a la que se liga
            // (`neighbor_tooth_fdi`), tal como un mesiodens es anterior y un paramolar posterior. Es
            // autocontenida en el evento (no depende del catálogo), así que se sella aquí, en el alta
            // del log inmutable, igual que las coherencias estado↔tipo y superficie↔pieza-completa. Si
            // la referencia anatómica es nula (supernumerario sin vecina), la regla no dispara para no
            // encadenar un error sobre un dato que otra puerta ya rechaza.
            $anatomyFdi = $event->is_supernumerary ? $event->neighbor_tooth_fdi : $event->tooth_fdi;
            if ($anatomyFdi !== null && $event->surface !== null) {
                // La DECISIÓN (¿esta superficie aplica a esta región?) se delega en la fuente única
                // de verdad ({@see ToothSurface::appliesToRegion()}), la MISMA que consultan el alta
                // y la referencia de la UI: así las tres puertas no pueden divergir. Solo la mordida
                // (incisal/oclusal) puede fallar (las demás superficies siempre aplican); se conserva
                // el mensaje específico por superficie para no perder el diagnóstico clínico.
                if (! $event->surface->appliesToRegion(self::isAnteriorFdi((int) $anatomyFdi))) {
                    throw new \LogicException(
                        $event->surface === ToothSurface::INCISAL
                            ? "Evento del odontograma incoherente: la superficie incisal solo aplica a dientes anteriores (incisivos y caninos), no a la pieza de referencia {$anatomyFdi}."
                            : "Evento del odontograma incoherente: la superficie oclusal solo aplica a dientes posteriores (premolares y molares); la pieza de referencia {$anatomyFdi} es anterior y usa la superficie incisal."
                    );
                }
            }

            // Coherencia tipo↔catálogo sellada en el ORM, no solo en el controlador. Es la ÚLTIMA
            // invariante de coherencia que vivía solo en {@see \App\Http\Controllers\OdontogramController::store()}
            // (:192-197, que rechaza 422 un `type` que no coincide con el del ítem del catálogo) y la
            // ÚNICA distinta de las de arriba: NO es autocontenida en los campos del evento —cruza el
            // evento con su ítem del catálogo (un lookup por `code`)—, por eso se sella al final y aparte.
            // La NATURALEZA del evento (condición=hallazgo vs. procedimiento=acto) la define el ítem del
            // catálogo, no el cliente — mismo principio anti-spoof que el precio, la tasa de IVA, el CDT y
            // la marca `is_whole_tooth`, que también se toman del catálogo y nunca del request.
            // El controlador ya sella `is_whole_tooth`/`cdt_code` snapshoteándolos del catálogo, pero
            // `type` viaja como campo propio del evento y solo se CONTRASTABA contra el catálogo en esa
            // puerta: un `ToothEvent::create()` directo (seeder, import, futuro controlador, prueba) con
            // `type='procedimiento'` sobre un código de CONDICIÓN (o al revés) persistía un evento cuyo
            // tipo contradice a su propio ítem —falsea el rol semántico del render
            // ({@see \App\Enums\ToothEventState::renderRole()}, que se decide por estado según el tipo) y
            // contamina el plan de tratamiento—. Se rechaza aquí, en el alta del log inmutable (NOM-004),
            // con la MISMA comparación que la puerta del controlador (el `type` del ítem manda). El lookup
            // corre solo cuando ambos campos están presentes; si el código no existe en el catálogo el
            // ítem es null y esta regla NO dispara (la FK `restrictOnDelete` rechaza igualmente el insert),
            // exactamente como el controlador. Es un read indexado por clave única sobre un log clínico de
            // bajo volumen de escritura: costo aceptable para cerrar la última puerta de coherencia.
            if ($event->type !== null && $event->catalog_code !== null) {
                $item = DentalCatalogItem::where('code', $event->catalog_code)->first();
                if ($item !== null && $item->type !== $event->type) {
                    throw new \LogicException(
                        "Evento del odontograma incoherente: el tipo '{$event->type->value}' no corresponde al del ítem '{$event->catalog_code}' del catálogo ('{$item->type->value}')."
                    );
                }
            }
        });

        static::updating(function (ToothEvent $event): void {
            throw new \LogicException(
                'El log del odontograma es append-only (NOM-004): corregir = agregar un evento, no editar uno existente.'
            );
        });

        static::deleting(function (ToothEvent $event): void {
            throw new \LogicException(
                'El log del odontograma es append-only (NOM-004): un evento no se borra, se corrige con otro evento.'
            );
        });
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    /**
     * Valida que un número de pieza siga la notación FDI. Los supernumerarios se permiten fuera de
     * rango (marca is_supernumerary), así que esta validación aplica solo a piezas nominales.
     *
     * La dentición permanente ocupa cuadrantes 1-4 con posiciones 1-8 (incisivo central → tercer
     * molar): 11-18, 21-28, 31-38, 41-48. La dentición temporal ocupa cuadrantes 5-8 pero solo 5
     * dientes por cuadrante (no hay premolares ni tercer molar de leche): posiciones 1-5, es decir
     * 51-55, 61-65, 71-75, 81-85. Por eso la posición máxima depende del cuadrante — aceptar 56-58
     * u 86-88 admitiría piezas temporales inexistentes.
     */
    public static function assertValidFdi(int $fdi): void
    {
        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Permanentes (cuadrantes 1-4): hasta 8 posiciones. Temporales (5-8): solo hasta 5.
        $maxPosition = $quadrant <= 4 ? 8 : 5;

        $valid = $quadrant >= 1 && $quadrant <= 8 && $position >= 1 && $position <= $maxPosition;

        if (! $valid) {
            throw new InvalidArgumentException("Pieza FDI inválida: {$fdi}");
        }
    }

    /**
     * ¿La pieza es ANTERIOR (incisivo o canino)? La notación FDI codifica la posición en el segundo
     * dígito: 1-3 = incisivo central, incisivo lateral y canino — los dientes ANTERIORES, con BORDE
     * INCISAL de corte. Las posiciones 4-8 (premolares y molares) son POSTERIORES: muerden con su
     * cara OCLUSAL y NO tienen borde incisal. Se deriva de la sola notación —igual que
     * {@see self::assertValidFdi()}—, aplica también a la dentición temporal (posiciones 1-3), y
     * solo tiene sentido en piezas nominales (los supernumerarios quedan fuera de notación FDI).
     */
    public static function isAnteriorFdi(int $fdi): bool
    {
        return in_array($fdi % 10, [1, 2, 3], true);
    }

    /**
     * Numeración UNIVERSAL (ADA) de una pieza, DERIVADA de su número FDI. El diseño del odontograma pide que
     * el odontograma se RENDERICE en varias notaciones (FDI/Universal/Palmer) sobre los MISMOS datos
     * canónicos (`tooth_fdi` se guarda siempre en FDI). La conversión FDI→Universal es una regla
     * FIJA del dominio —idéntica para toda clínica (white label), no una preferencia—: los
     * permanentes se numeran 1-32 (el molar superior derecho es 1 y se recorre la arcada superior
     * hasta el 16 en el molar superior izquierdo, luego la inferior 17-32 de izquierda a derecha) y
     * los temporales/de leche con letras A-T por el MISMO recorrido.
     *
     * Se sirve desde el servidor —igual que {@see self::isAnteriorFdi()} y a diferencia de una
     * tabla en JS— para que la UI Vue no re-implemente la conversión y las dos capas no diverjan: la
     * letra de los temporales (A-T, con el salto de la arcada superior a la inferior) es
     * especialmente propensa a error si se hardcodea en el cliente. La consume la referencia de la
     * UI ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}), que solo pasa
     * piezas NOMINALES ya validadas; los supernumerarios quedan fuera de toda notación por número
     * (son piezas extra sin posición en el arco).
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function universalNotation(int $fdi): string
    {
        // Reusa el ÚNICO validador de notación FDI del dominio (fuente de verdad): una pieza que no
        // existe no tiene número Universal. Así este método falla igual que assertValidFdi en vez de
        // devolver una conversión sin sentido.
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        return match ($quadrant) {
            // Permanentes: numeración corrida 1-32 (cuadrantes 1-4).
            1 => (string) (9 - $position),          // sup. der.:  18→1  … 11→8
            2 => (string) (8 + $position),          // sup. izq.:  21→9  … 28→16
            3 => (string) (25 - $position),         // inf. izq.:  38→17 … 31→24
            4 => (string) (24 + $position),         // inf. der.:  41→25 … 48→32
            // Temporales/de leche: letras A-T por el mismo recorrido (cuadrantes 5-8, posiciones 1-5).
            5 => chr(ord('A') + (5 - $position)),   // sup. der.:  55→A  … 51→E
            6 => chr(ord('A') + (4 + $position)),   // sup. izq.:  61→F  … 65→J
            7 => chr(ord('A') + (15 - $position)),  // inf. izq.:  75→K  … 71→O
            8 => chr(ord('A') + (14 + $position)),  // inf. der.:  81→P  … 85→T
        };
    }

    /**
     * Símbolo PALMER intra-cuadrante de una pieza, DERIVADO de su número FDI. Es la tercera notación
     * que pide el diseño del odontograma (FDI/Universal/Palmer) sobre el MISMO dato canónico. La notación
     * Palmer completa combina DOS cosas: (1) un símbolo dentro del cuadrante —permanentes 1-8
     * (1 = incisivo central … 8 = tercer molar), temporales A-E (A = incisivo central … E = segundo
     * molar)— y (2) un CORCHETE que indica el cuadrante/esquina de la boca (⌐ ¬ L Γ). El símbolo
     * (parte 1) es una regla FIJA del dominio, idéntica para toda clínica (white label) e igual para
     * los cuatro cuadrantes; el corchete (parte 2) es una decisión de RENDER —su glifo no tiene forma
     * ASCII estándar— que la UI resuelve con el `quadrant` ya expuesto por la referencia
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}). Por eso este método
     * devuelve SOLO el símbolo intra-cuadrante (parte 1): es lo no ambiguo del dominio, y se sirve
     * desde el servidor —igual que {@see self::universalNotation()}— para que la UI que renderice en
     * Palmer no re-implemente en JS el mapeo posición→letra de los temporales (A-E) ni divergencie de
     * la fuente de verdad. Reusa el ÚNICO validador de notación FDI ({@see self::assertValidFdi()}):
     * una pieza que no existe no tiene símbolo Palmer.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function palmerNotation(int $fdi): string
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Permanentes (cuadrantes 1-4): el símbolo Palmer ES la posición 1-8 dentro del cuadrante.
        // Temporales/de leche (cuadrantes 5-8): letras A-E por esa misma posición (posición 1→A … 5→E).
        return $quadrant <= 4
            ? (string) $position
            : chr(ord('A') + $position - 1);
    }

    /**
     * GRUPO anatómico de una pieza (incisivo/canino/premolar/molar), DERIVADO de su número FDI. Es
     * una clasificación FIJA de la anatomía dental, idéntica para toda clínica (white label): no es
     * una preferencia de marca ni una etiqueta traducible, es qué CLASE de diente ocupa esa posición.
     *
     * La regla tiene una trampa que un mapeo hardcodeado en JS suele equivocar: en la dentición
     * TEMPORAL las posiciones 4-5 son MOLARES de leche —NO premolares—; los premolares solo existen
     * en la permanente ({@see self::assertValidFdi()}: «no hay premolares … de leche»). Por eso el
     * grupo NO depende solo de la posición sino también del cuadrante (permanente vs temporal). Se
     * deriva de la sola notación —igual que {@see self::isAnteriorFdi()}, con la que es coherente:
     * los grupos INCISIVO y CANINO son exactamente las piezas anteriores (posiciones 1-3)— y se sirve
     * desde el servidor ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para
     * que la UI que agrupe o rotule las piezas por su clase no re-implemente el mapeo (y no bautice
     * como «premolar» un molar de leche). Reusa el ÚNICO validador de notación FDI del dominio: una
     * pieza que no existe no tiene grupo.
     *
     * @return 'incisor'|'canine'|'premolar'|'molar'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function toothGroup(int $fdi): string
    {
        // Reusa la fuente única de validez FDI (como universalNotation/palmerNotation): una pieza
        // inexistente no tiene grupo anatómico y falla igual que assertValidFdi, no devuelve basura.
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Posiciones comunes a ambas denticiones: 1-2 incisivos (central y lateral), 3 canino.
        return match (true) {
            $position <= 2 => 'incisor',
            $position === 3 => 'canine',
            // Posiciones 4-5: PREMOLAR solo en permanente (cuadrantes 1-4). En temporal (5-8) esas
            // posiciones son los MOLARES de leche —no hay premolares primarios—, así que caen abajo.
            $position <= 5 && $quadrant <= 4 => 'premolar',
            // El resto es molar: posiciones 6-8 permanentes y 4-5 temporales (molares de leche).
            default => 'molar',
        };
    }

    /**
     * ARCADA de una pieza (maxilar/superior o mandibular/inferior), DERIVADA de su número FDI. Es una
     * clasificación FIJA de la anatomía, idéntica para toda clínica (white label): no es una
     * preferencia de marca, es en qué maxilar se implanta la pieza. La notación FDI la codifica en el
     * CUADRANTE (primer dígito): los cuadrantes 1-2 (permanentes) y 5-6 (temporales) son SUPERIORES
     * (maxilar), los 3-4 y 7-8 son INFERIORES (mandíbula). Se deriva de la sola notación —igual que
     * {@see self::toothGroup()} y {@see self::toothSide()}, con la que forma la coordenada que ubica
     * la pieza en la boca— y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI que
     * dibuja las dos arcadas no re-derive el mapeo cuadrante→arcada en JS. Reusa el ÚNICO validador de
     * notación FDI del dominio: una pieza que no existe no tiene arcada.
     *
     * @return 'maxillary'|'mandibular'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function toothArch(int $fdi): string
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);

        // Superiores (maxilar): cuadrantes 1-2 permanentes y 5-6 temporales. El resto (3-4, 7-8) es
        // inferior (mandíbula). La regla es idéntica en ambas denticiones (el temporal replica 1-4→5-8).
        return in_array($quadrant, [1, 2, 5, 6], true) ? 'maxillary' : 'mandibular';
    }

    /**
     * LADO ANATÓMICO de una pieza (derecho o izquierdo del PACIENTE), DERIVADO de su número FDI. Es
     * una clasificación FIJA de la anatomía, idéntica para toda clínica (white label). La notación FDI
     * lo codifica en el CUADRANTE (primer dígito): los cuadrantes 1 y 4 (permanentes) y 5 y 8
     * (temporales) son del lado DERECHO del paciente; los 2, 3, 6 y 7 del IZQUIERDO. Se deriva de la
     * sola notación —igual que {@see self::toothArch()}, con la que forma la coordenada que ubica la
     * pieza en la boca— y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}).
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele equivocar: el lado es el ANATÓMICO del paciente,
     * NO el visual del observador. Al ver al paciente de frente, su lado derecho (cuadrantes 1/4/5/8)
     * queda a la IZQUIERDA del observador — el odontograma se dibuja «en espejo». Servir el lado
     * anatómico desde el dominio evita que la UI invierta las piezas al maquetar los cuadrantes. Reusa
     * el ÚNICO validador de notación FDI del dominio: una pieza que no existe no tiene lado.
     *
     * @return 'right'|'left'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function toothSide(int $fdi): string
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);

        // Derecho del paciente: cuadrantes 1 y 4 permanentes, 5 y 8 temporales. El resto (2, 3, 6, 7)
        // es izquierdo. La regla es idéntica en ambas denticiones (el temporal replica 1-4→5-8).
        return in_array($quadrant, [1, 4, 5, 8], true) ? 'right' : 'left';
    }

    /**
     * Pieza PERMANENTE que SUCEDE a un diente TEMPORAL (de leche), DERIVADA de su número FDI —o `null`
     * si la pieza no tiene sucesor permanente—. Es una relación FIJA de la anatomía (la dentición
     * mixta que el odontograma pediátrico chartea), idéntica para toda clínica (white
     * label): qué permanente ocupará el lugar de cada temporal. La notación FDI la hace un mapeo por
     * cuadrante manteniendo la posición: el temporal 5-8 se sustituye por el permanente 1-4 del MISMO
     * cuadrante físico y la MISMA posición (51→11, 65→25… es decir cuadrante−4, misma posición).
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele equivocar: los MOLARES de leche (posiciones 4-5)
     * son sucedidos por PREMOLARES, no por molares —el grupo anatómico CAMBIA entre el temporal y su
     * sucesor ({@see self::toothGroup()}: 54 es 'molar', su sucesor 14 es 'premolar')—; y los molares
     * PERMANENTES (posiciones 6-8) NO tienen predecesor temporal, erupcionan sin diente de leche que
     * sustituir. Un diente PERMANENTE (cuadrantes 1-4) no tiene «sucesor permanente» —ya es el
     * definitivo—, así que devuelve `null` igual que los supernumerarios quedan fuera de toda notación.
     *
     * Se deriva de la sola notación —igual que {@see self::toothArch()} / {@see self::toothSide()}— y
     * se sirve desde el servidor ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()})
     * para que la UI de dentición mixta enlace cada temporal con su permanente (o marque cuál no tiene
     * predecesor) sin re-implementar el mapeo en JS y equivocar la clase del sucesor. Reusa el ÚNICO
     * validador de notación FDI del dominio: una pieza que no existe no tiene sucesor. El resultado es
     * siempre una pieza permanente válida (la posición temporal 1-5 cae en el rango permanente 1-8).
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function permanentSuccessorFdi(int $fdi): ?int
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Solo la dentición temporal (cuadrantes 5-8) tiene sucesor permanente: se sustituye por el
        // permanente del mismo cuadrante físico (5→1, 6→2, 7→3, 8→4) conservando la posición (el
        // incisivo central de leche lo sucede el incisivo central permanente; el 1er/2º molar de leche,
        // el 1er/2º premolar). Un permanente ya es el definitivo → sin sucesor.
        if ($quadrant <= 4) {
            return null;
        }

        return ($quadrant - 4) * 10 + $position;
    }

    /**
     * Diente TEMPORAL (de leche) al que SUCEDE una pieza PERMANENTE, DERIVADO de su número FDI —o
     * `null` si la permanente no tuvo predecesor de leche—. Es la relación INVERSA de
     * {@see self::permanentSuccessorFdi()} y, junto con ella, completa el enlace BIDIRECCIONAL de la
     * dentición MIXTA que el odontograma pediátrico chartea. El sucesor se sirve en
     * la fila del TEMPORAL (temporal→permanente); el predecesor se sirve aquí, en la fila de la
     * PERMANENTE (permanente→temporal), porque esa fila hoy no lleva NINGÚN enlace de vuelta a la
     * pieza de leche que reemplaza —su `permanent_successor` es siempre `null`— y sin él la UI de
     * dentición mixta tendría que INVERTIR el mapa de sucesores en el cliente para responder «¿qué
     * diente de leche ocupaba este lugar?». Servir la pareja en ambas filas mantiene la regla FDI en
     * el servidor (como el resto de derivaciones) y evita esa inversión en JS.
     *
     * La notación FDI la hace un mapeo por cuadrante manteniendo la posición: la permanente 1-4 fue
     * precedida por el temporal 5-8 del MISMO cuadrante físico y la MISMA posición (11→51, 25→65… es
     * decir cuadrante+4, misma posición). Solo aplica a piezas PERMANENTES (cuadrantes 1-4): un diente
     * de leche (cuadrantes 5-8) es la PRIMERA dentición, no reemplaza a nada → `null`.
     *
     * La MISMA TRAMPA que {@see self::permanentSuccessorFdi()}, en sentido inverso: los PREMOLARES
     * permanentes (posiciones 4-5) fueron precedidos por MOLARES de leche —el grupo anatómico CAMBIA
     * entre el predecesor y la pieza ({@see self::toothGroup()}: 14 es 'premolar', su predecesor 54 es
     * 'molar')—; y los MOLARES permanentes (posiciones 6-8) NO tienen predecesor temporal, erupcionan
     * sin diente de leche que sustituir → `null` (no hay tercer molar ni premolares de leche,
     * {@see self::assertValidFdi()}). Reusa el ÚNICO validador de notación FDI del dominio: una pieza
     * que no existe no tiene predecesor. Es una función total sobre las permanentes 1-5 con inversa
     * exacta: {@see self::permanentSuccessorFdi()} del resultado devuelve el FDI original.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function permanentPredecessorFdi(int $fdi): ?int
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Solo las PERMANENTES (cuadrantes 1-4) pueden tener predecesor de leche; un temporal es la
        // primera dentición y no sustituye a nada.
        if ($quadrant > 4) {
            return null;
        }

        // De las permanentes, solo las posiciones 1-5 (incisivos, canino y premolares) reemplazan a un
        // temporal (incisivos, canino y molares de leche); las posiciones 6-8 son los molares
        // permanentes, que erupcionan sin predecesor de leche.
        if ($position > 5) {
            return null;
        }

        // Predecesor = temporal del mismo cuadrante físico (1→5, 2→6, 3→7, 4→8) y misma posición.
        return ($quadrant + 4) * 10 + $position;
    }

    /**
     * Pieza VECINA MESIAL (hacia la línea media) de un diente, DERIVADA de su número FDI. El contacto
     * MESIAL de una pieza toca la cara DISTAL de esta vecina; es el dato que la UI del odontograma
     * necesita para dibujar los contactos interproximales y localizar caries/restauraciones «entre
     * dos dientes». Es una relación FIJA de la anatomía, idéntica para toda clínica
     * (white label). La notación FDI ordena la posición desde la línea media hacia atrás (1 = incisivo
     * central, pegado a la línea media, … 8/5 = pieza más posterior), así que el vecino mesial está una
     * posición MÁS CERCA de la línea media.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: el incisivo central (posición 1) está
     * pegado a la LÍNEA MEDIA y su vecino mesial NO es su propia posición 2 (esa es DISTAL) sino el
     * incisivo central del cuadrante PAREJA de la MISMA arcada, al otro lado de la línea media
     * (11↔21, 31↔41, 51↔61, 71↔81) — los dos centrales se contactan mutuamente por su cara mesial. Por
     * eso el vecino mesial de una posición 1 CRUZA de cuadrante y la relación ahí es simétrica
     * (mesial↔mesial), no inversa. El resto de posiciones tienen su vecino mesial en el MISMO cuadrante.
     *
     * Nunca es `null`: toda pieza tiene contacto mesial (los centrales, entre sí). Se deriva de la sola
     * notación —igual que {@see self::toothArch()} / {@see self::toothSide()}, con las que ubica la
     * pieza en la boca— y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI no
     * re-implemente el cruce de la línea media en JS. Reusa el ÚNICO validador de notación FDI del
     * dominio: una pieza que no existe no tiene vecino.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function mesialNeighborFdi(int $fdi): int
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Posición 1 (incisivo central): su vecino mesial cruza la línea media al cuadrante PAREJA de
        // la misma arcada. Los cuadrantes van en parejas consecutivas (1,2)(3,4)(5,6)(7,8): el par de
        // un cuadrante impar es el siguiente; el de uno par, el anterior. El vecino es su incisivo
        // central (posición 1). NO la posición 2 del propio cuadrante, que es la vecina DISTAL.
        if ($position === 1) {
            $pairedQuadrant = $quadrant % 2 === 1 ? $quadrant + 1 : $quadrant - 1;

            return $pairedQuadrant * 10 + 1;
        }

        // El resto: una posición hacia la línea media en el MISMO cuadrante.
        return $quadrant * 10 + ($position - 1);
    }

    /**
     * Pieza VECINA DISTAL (alejándose de la línea media, hacia atrás) de un diente, DERIVADA de su
     * número FDI —o `null` si es la pieza más posterior de su cuadrante—. Es la relación INVERSA de
     * {@see self::mesialNeighborFdi()} dentro de un cuadrante: el contacto DISTAL de una pieza toca la
     * cara MESIAL de esta vecina. Junto con la mesial da a la UI del odontograma los dos contactos
     * interproximales de cada pieza. Es una relación FIJA de la anatomía, idéntica
     * para toda clínica (white label): el vecino distal está una posición MÁS LEJOS de la línea media,
     * en el mismo cuadrante.
     *
     * La pieza MÁS DISTAL de cada cuadrante (3er molar permanente posición 8; 2º molar de leche
     * posición 5 —no hay premolares ni 3er molar temporales, {@see self::assertValidFdi()}—) NO tiene
     * vecino distal: nada erupciona por detrás → `null`. Por eso la posición máxima depende de la
     * dentición, la MISMA regla que valida el alta. A diferencia de la mesial, la distal SÍ puede ser
     * `null` (no se cruza de cuadrante por detrás: los cuadrantes solo se tocan en la línea media).
     *
     * Se deriva de la sola notación y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI no
     * re-derive el límite por cuadrante en JS (y no invente un vecino tras el último molar). Reusa el
     * ÚNICO validador de notación FDI del dominio: una pieza que no existe no tiene vecino.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function distalNeighborFdi(int $fdi): ?int
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // La pieza más posterior no tiene vecino distal. El tope de posición lo fija la dentición
        // (permanente cuadrantes 1-4 → 8; temporal 5-8 → 5), idéntico a {@see self::assertValidFdi()}.
        $maxPosition = $quadrant <= 4 ? 8 : 5;
        if ($position >= $maxPosition) {
            return null;
        }

        // El resto: una posición alejándose de la línea media en el MISMO cuadrante.
        return $quadrant * 10 + ($position + 1);
    }

    /**
     * Pieza HOMÓLOGA CONTRALATERAL (el MISMO diente del OTRO lado de la MISMA arcada), DERIVADA de su
     * número FDI. Es el «diente espejo» a través de la línea media: el incisivo central superior
     * derecho (11) y el izquierdo (21), el primer molar inferior derecho (46) y el izquierdo (36). Es
     * una relación FIJA de la anatomía, idéntica para toda clínica (white label), que la UI del
     * odontograma necesita para dos cosas: (1) maquetar cada arcada como dos
     * MITADES EN ESPEJO alrededor de la línea media, y (2) ofrecer la comparación clínica con la pieza
     * simétrica (referencia habitual del dentista para juzgar simetría de erupción, desgaste o
     * restauración). La notación FDI la hace un mapeo por cuadrante conservando la posición: la
     * homóloga está en el cuadrante PAREJA de la MISMA arcada (1↔2, 3↔4, 5↔6, 7↔8) y la MISMA posición.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: la contralateral conserva la ARCADA y
     * voltea el LADO —NO al revés—. Es fácil confundirla con el ANTAGONISTA (el diente que ocluye, en
     * la OTRA arcada del MISMO lado) o sumar/restar 10 al cuadrante a ciegas (11→21 es +10, pero
     * 21→11 es −10, y 31→41 es +10): la regla real es el cuadrante PAREJA (impar→+1, par→−1)
     * conservando la posición, así que la arcada se mantiene (11↔21 ambos maxilares) y solo se voltea
     * el lado ({@see self::toothArch()} / {@see self::toothSide()}). El grupo anatómico
     * ({@see self::toothGroup()}) y la dentición (permanente/temporal) tampoco cambian (misma posición,
     * mismo par de cuadrantes).
     *
     * Nunca es `null`: toda pieza nominal tiene su homóloga del otro lado. Es una relación SIMÉTRICA
     * (su propia inversa): la contralateral de la contralateral es la pieza original. Para el incisivo
     * central (posición 1) COINCIDE con el vecino MESIAL ({@see self::mesialNeighborFdi()}) —los dos
     * centrales se contactan por su cara mesial a través de la línea media—; para el resto de piezas
     * DIFIERE (la contralateral cruza la línea media en TODA posición, el vecino mesial solo en la 1).
     * Se deriva de la sola notación —igual que {@see self::toothArch()} / {@see self::toothSide()}, con
     * las que es coherente— y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI no
     * re-implemente el reflejo de la línea media en JS. Reusa el ÚNICO validador de notación FDI del
     * dominio: una pieza que no existe no tiene homóloga.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function contralateralFdi(int $fdi): int
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Cuadrante PAREJA de la MISMA arcada (1↔2, 3↔4, 5↔6, 7↔8): impar→siguiente, par→anterior.
        // La posición NO cambia: es el mismo diente reflejado en la línea media, en el lado opuesto.
        $pairedQuadrant = $quadrant % 2 === 1 ? $quadrant + 1 : $quadrant - 1;

        return $pairedQuadrant * 10 + $position;
    }

    /**
     * Pieza ANTAGONISTA (el diente que OCLUYE contra este, en la arcada OPUESTA y el MISMO lado),
     * DERIVADA de su número FDI. Es el «diente que muerde» de enfrente: el incisivo central superior
     * derecho (11) ocluye contra el inferior derecho (41), el primer molar superior izquierdo (26)
     * contra el inferior izquierdo (36). Es una relación FIJA de la anatomía, idéntica para toda
     * clínica (white label), que la UI del odontograma necesita para el análisis de OCLUSIÓN:
     * enfrentar cada pieza con la que muerde para juzgar contactos, desgaste
     * (atrición) por par oclusal, extrusión de una pieza sin antagonista, o el efecto de una
     * extracción sobre el diente opuesto. La notación FDI la hace un mapeo por cuadrante conservando
     * la posición: el antagonista está en el cuadrante de la arcada OPUESTA del MISMO lado (1↔4, 2↔3,
     * 5↔8, 6↔7) y la MISMA posición.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: el antagonista conserva el LADO y voltea
     * la ARCADA —es el ESPEJO de {@see self::contralateralFdi()}, que conserva la arcada y voltea el
     * lado—, así que las dos son fáciles de confundir y usan un EMPAREJAMIENTO DISTINTO de cuadrantes:
     * el contralateral empareja (1,2)(3,4)(5,6)(7,8) (cuadrante pareja de la misma arcada) y el
     * antagonista (1,4)(2,3)(5,8)(6,7) (cuadrante de la arcada opuesta, mismo lado). Tampoco es «±10 al
     * cuadrante» a ciegas (11→41 es +30, 41→11 es −30). El grupo anatómico ({@see self::toothGroup()})
     * y la dentición (permanente/temporal) NO cambian (misma posición, mismo par de denticiones): un
     * incisivo ocluye contra un incisivo, un molar contra un molar.
     *
     * HONESTIDAD del modelo: la oclusión real NO es 1:1 —cada diente contacta con DOS antagonistas por
     * el ligero escalón mesial de las arcadas (regla «un diente, dos antagonistas»), salvo el incisivo
     * central inferior y el último molar superior—. Este método devuelve el antagonista NOMINAL/PRINCIPAL
     * (misma posición en la arcada opuesta), que es la referencia estándar del odontograma para
     * enfrentar pares; NO pretende ser el mapa completo de contactos oclusales (eso es estado clínico,
     * no derivable del FDI), igual que {@see self::palmerNotation()} devuelve solo el símbolo y deja el
     * corchete a la UI.
     *
     * Nunca es `null`: toda pieza nominal tiene su antagonista en la arcada opuesta (la posición
     * existe en ambas denticiones del mismo tipo). Es una relación SIMÉTRICA (su propia inversa): el
     * antagonista del antagonista es la pieza original. Se deriva de la sola notación —igual que
     * {@see self::toothArch()} / {@see self::toothSide()} / {@see self::contralateralFdi()}, con las
     * que es coherente (mismo lado, arcada opuesta)— y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI no
     * re-implemente el emparejamiento oclusal en JS (y no lo confunda con el reflejo contralateral).
     * Reusa el ÚNICO validador de notación FDI del dominio: una pieza que no existe no tiene antagonista.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function antagonistFdi(int $fdi): int
    {
        self::assertValidFdi($fdi);

        $quadrant = intdiv($fdi, 10);
        $position = $fdi % 10;

        // Cuadrante de la arcada OPUESTA del MISMO lado, conservando la posición. Dentro de cada
        // dentición es una reflexión: permanentes (1-4) 1↔4 y 2↔3 → 5−cuadrante; temporales (5-8)
        // 5↔8 y 6↔7 → 13−cuadrante. Así el lado se mantiene (11 y 41 ambos derechos) y solo se voltea
        // la arcada ({@see self::toothArch()} / {@see self::toothSide()}) — el ESPEJO del contralateral.
        $opposingQuadrant = $quadrant <= 4 ? 5 - $quadrant : 13 - $quadrant;

        return $opposingQuadrant * 10 + $position;
    }

    /**
     * Número NOMINAL de RAÍCES de una pieza, DERIVADO de su número FDI. Es el dato de referencia
     * anatómica que el odontograma necesita para el charteo ENDODÓNTICO: cuántas
     * raíces (y con ello, aproximadamente, cuántos conductos) tiene el diente sobre el que se planea
     * o registra un tratamiento de conductos, para sembrar el sub-esquema de raíces que el clínico
     * ajusta después con la radiografía. Es una regla FIJA de la anatomía dental, idéntica para toda
     * clínica (white label): no es una preferencia de marca, es qué morfología radicular tiene la
     * clase de diente en esa posición y arcada.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar es que el conteo NO es función del grupo
     * anatómico solo ({@see self::toothGroup()}) —hay que cruzarlo con la ARCADA
     * ({@see self::toothArch()}) y, en un caso, con la posición—:
     *  - Incisivos y caninos (anteriores, posiciones 1-3): SIEMPRE 1 raíz, en ambas denticiones.
     *  - Molares: la arcada MANDA. Los SUPERIORES (maxilares) tienen 3 raíces (dos vestibulares + una
     *    palatina); los INFERIORES (mandibulares) tienen 2 (mesial + distal). Aplica igual a los
     *    molares PERMANENTES (posiciones 6-8) y a los MOLARES DE LECHE (posiciones 4-5 de la dentición
     *    temporal, que {@see self::toothGroup()} clasifica como 'molar'): un molar primario superior
     *    también tiene 3 raíces y uno inferior 2. Un mapeo por grupo que ignore la arcada daría el
     *    mismo número a un molar de arriba y a uno de abajo, que es falso.
     *  - Premolares (solo permanentes, posiciones 4-5): 1 raíz, SALVO el PRIMER premolar superior
     *    (14, 24), que nominalmente tiene 2 (una vestibular y una palatina). Es la excepción que un
     *    mapeo «premolar = 1» pasa por alto.
     *
     * HONESTIDAD del modelo (igual que {@see self::antagonistFdi()} devuelve el antagonista NOMINAL y
     * {@see self::palmerNotation()} solo el símbolo): este es el conteo NOMINAL/de libro de texto, la
     * referencia estándar para sembrar el esquema radicular. La morfología radicular REAL de un
     * paciente varía —el primer premolar superior puede presentar 1 o 3 raíces, los TERCEROS molares
     * son muy variables y a menudo tienen raíces fusionadas— y ese detalle es estado clínico que se
     * chartea desde la radiografía, no derivable del FDI. La UI lo RECIBE como punto de partida, no
     * como verdad por paciente.
     *
     * Se deriva de la sola notación —reusando {@see self::toothGroup()} y {@see self::toothArch()},
     * las MISMAS fuentes únicas que ya usa la referencia de la UI, para no re-derivar el grupo ni la
     * arcada aquí— y se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI no
     * re-implemente en JS el cruce grupo×arcada ni la excepción del primer premolar superior. Nunca es
     * `null`: toda pieza nominal tiene al menos una raíz. Reusa el ÚNICO validador de notación FDI del
     * dominio (vía {@see self::toothGroup()}): una pieza que no existe no tiene conteo de raíces.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function rootCount(int $fdi): int
    {
        // Deriva el grupo desde la fuente única (que a su vez valida el FDI): no se re-implementa aquí
        // ni la validez ni la clasificación anatómica.
        $group = self::toothGroup($fdi);
        $position = $fdi % 10;

        return match ($group) {
            // Anteriores: una sola raíz en ambas denticiones.
            'incisor', 'canine' => 1,
            // Premolares (solo permanentes): 1 raíz, salvo el PRIMER premolar SUPERIOR (posición 4,
            // maxilar), que nominalmente tiene 2. La arcada la decide la fuente única toothArch.
            'premolar' => ($position === 4 && self::toothArch($fdi) === 'maxillary') ? 2 : 1,
            // Molares (permanentes y de leche): la ARCADA manda — superiores 3 raíces, inferiores 2.
            'molar' => self::toothArch($fdi) === 'maxillary' ? 3 : 2,
        };
    }

    /**
     * SEXTANTE de la boca al que pertenece una pieza, DERIVADO de su número FDI. Es la segmentación
     * ESTÁNDAR de la dentición en SEIS regiones —dos posteriores y una anterior por arcada— con la
     * que el odontograma agrupa piezas y resume hallazgos por zona (y sobre la que se puntúan los
     * índices periodontales CPI/CPITN, que registran el peor hallazgo POR sextante). Es una relación
     * FIJA de la anatomía, idéntica para toda clínica (white label): no es una preferencia de marca,
     * es en qué segmento de la boca cae la pieza. Se devuelve como CLAVE SEMÁNTICA —igual que
     * {@see self::toothArch()} / {@see self::toothSide()} / {@see self::toothGroup()}, que la UI
     * white-label rotula— y NO como un número 1-6, porque las numeraciones de sextante difieren entre
     * convenciones; la clave (`upper_right` / `upper_anterior` / `upper_left` / `lower_left` /
     * `lower_anterior` / `lower_right`) es inequívoca. Compone las MISMAS fuentes únicas que ya usa la
     * referencia de la UI —arcada ({@see self::toothArch()}), región ({@see self::isAnteriorFdi()}) y
     * lado ({@see self::toothSide()})— sin re-derivar ninguna.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: el sextante ANTERIOR abarca de canino a
     * canino CRUZANDO la línea media (las posiciones 1-3 de los DOS cuadrantes de la arcada), así que
     * un incisivo/canino del lado DERECHO y su homólogo del IZQUIERDO caen en el MISMO sextante
     * anterior (13 y 23 son ambos `upper_anterior`). Un mapeo ingenuo «un sextante por cuadrante»
     * partiría el segmento anterior en dos. Los POSTERIORES (premolares y molares, posiciones 4-8) sí
     * forman un sextante por cuadrante, separados por el lado anatómico del paciente. Con esto el
     * sextante es coherente con las demás derivaciones: la HOMÓLOGA contralateral de un anterior queda
     * en su MISMO sextante (cruza la línea media) y la de un posterior en el sextante opuesto de la
     * misma arcada; el ANTAGONISTA voltea la arcada (`upper_*`↔`lower_*`) conservando el segmento.
     *
     * La geometría del segmento es dentición-agnóstica —una pieza temporal también ocupa una de las
     * seis zonas de la boca, igual que tiene arcada y lado—, así que se deriva para toda pieza nominal.
     * (El SCORE clínico del índice CPI se toma sobre dientes índice de la dentición permanente y es
     * examen periodontal —fuera de esta referencia—; aquí solo se expone la zona.)
     * Se sirve desde el servidor ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()})
     * para que la UI no re-implemente en JS la partición por sextante ni el cruce de la línea media del
     * segmento anterior. Nunca es `null`: toda pieza cae en exactamente un sextante. Reusa el ÚNICO
     * validador de notación FDI del dominio (vía {@see self::toothArch()}): una pieza que no existe no
     * tiene sextante.
     *
     * @return 'upper_right'|'upper_anterior'|'upper_left'|'lower_left'|'lower_anterior'|'lower_right'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function sextant(int $fdi): string
    {
        // Arcada desde la fuente única (que además valida el FDI): no se re-deriva aquí.
        $upper = self::toothArch($fdi) === 'maxillary';

        // Sextante ANTERIOR: canino a canino cruzando la línea media (posiciones 1-3 de AMBOS
        // cuadrantes de la arcada). El lado no lo parte — los dos hemi-arcos anteriores son UN sextante.
        if (self::isAnteriorFdi($fdi)) {
            return $upper ? 'upper_anterior' : 'lower_anterior';
        }

        // Sextantes POSTERIORES (premolares y molares, posiciones 4-8): uno por cuadrante, separados
        // por el lado anatómico del PACIENTE (la MISMA fuente única que ubica la pieza en la boca).
        $right = self::toothSide($fdi) === 'right';

        return match (true) {
            $upper && $right => 'upper_right',
            $upper => 'upper_left',
            $right => 'lower_right',
            default => 'lower_left',
        };
    }

    /**
     * ¿Es la pieza SUCEDÁNEA?, DERIVADO de su número FDI: `true` solo para los dientes PERMANENTES que
     * REEMPLAZAN a uno TEMPORAL (incisivos, caninos y premolares permanentes), `false` para el resto.
     * Es el dato de referencia que la UI de dentición MIXTA necesita para saber, DE
     * UN VISTAZO, para qué piezas permanentes tiene sentido dibujar el enlace «reemplaza a la temporal
     * X» y para cuáles NO —sin tener que interpretar un `null` ambiguo—. Es una regla FIJA del
     * desarrollo dental, idéntica para toda clínica (white label): no es una preferencia de marca, es
     * qué piezas tuvieron una predecesora de leche.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: NO toda pieza permanente es sucedánea. Los
     * MOLARES permanentes (posiciones 6-8) son ACCESIONALES —erupcionan por DISTAL de la dentición
     * temporal SIN sustituir a ningún diente de leche (no hay molares de leche en esas posiciones;
     * {@see self::assertValidFdi()})—, así que NO son sucedáneos aunque sean permanentes. Un render que
     * asuma «permanente ⇒ reemplazó a una temporal» dibujaría un enlace falso «reemplaza a la temporal
     * X» sobre el molar de los 6 años. Sucedáneas son EXACTAMENTE las posiciones 1-5 de los cuadrantes
     * permanentes (incisivos, caninos y premolares).
     *
     * OJO con el otro lado del booleano: un diente TEMPORAL también devuelve `false`, pero por la razón
     * OPUESTA —es la PRIMERA dentición, la que los sucedáneos reemplazan, no una pieza que reemplace a
     * otra—. El `false` de un temporal y el de un molar permanente coinciden en valor pero no en
     * significado; la UI los separa con `dentition` (permanent/temporary), ya expuesto. Este campo
     * responde en el universo permanente: ¿esta pieza tuvo predecesora de leche?
     *
     * Se deriva de la MISMA fuente única que ya expone esa relación —{@see self::permanentPredecessorFdi()}—
     * y no re-implementa el rango de posiciones: una permanente es sucedánea SI Y SOLO SI tiene
     * predecesor temporal. Así el booleano no puede divergir del enlace `permanent_predecessor` que la
     * misma referencia sirve (queda como INVARIANTE verificable). Se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI no
     * re-derive en JS la distinción sucedáneo/accesional. Nunca es `null` (es un booleano total). Reusa
     * el ÚNICO validador de notación FDI del dominio (vía {@see self::permanentPredecessorFdi()}): una
     * pieza que no existe no es sucedánea ni deja de serlo, no existe.
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function isSuccedaneous(int $fdi): bool
    {
        // Una permanente es SUCEDÁNEA si y solo si tuvo predecesor temporal: se delega en la fuente
        // única de esa relación (que además valida el FDI) en lugar de re-derivar el rango de
        // posiciones. Molares permanentes (accesionales) y toda pieza temporal devuelven null allí → false.
        return self::permanentPredecessorFdi($fdi) !== null;
    }

    /**
     * Nombre CLÍNICO de la superficie VESTIBULAR (la cara EXTERNA/facial de la pieza), DERIVADO de su
     * número FDI: `labial` en los dientes ANTERIORES (incisivos y caninos, que miran a los LABIOS) y
     * `buccal` en los POSTERIORES (premolares y molares, que miran al CARRILLO/mejilla). El enum
     * {@see \App\Enums\ToothSurface::VESTIBULAR} guarda UNA sola cara canónica ('V') porque
     * anatómicamente es la misma superficie externa en toda la boca —por eso el charteo la registra
     * como un único valor y no se parte el catálogo de superficies—; pero su NOMBRE clínico cambia con
     * la región, y ese nombre es lo que el clínico lee y dicta en la ficha (una «caries vestibular» de
     * un molar se dicta «bucal»; la de un incisivo, «labial»). Es una regla FIJA de la nomenclatura
     * anatómica, idéntica para toda clínica (white label): no es una preferencia de marca ni una
     * etiqueta traducible, es cómo se llama esa cara según a qué mira la pieza.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: rotular «labial» la cara vestibular de un
     * MOLAR (que mira al carrillo, no al labio) —o «bucal» la de un incisivo— es un error de
     * nomenclatura; y la frontera NO es la arcada ni el cuadrante sino la REGIÓN anterior/posterior
     * ({@see self::isAnteriorFdi()}), así que un mapeo por cuadrante o por arcada la equivoca. Se
     * deriva de la sola notación —igual que {@see self::toothGroup()}, con la que es coherente: labial
     * ⟺ incisivo/canino (anterior)— y se sirve como CLAVE semántica (la UI white-label la rotula,
     * igual que `side`/`arch`/`tooth_group`) desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI que
     * rotule la cara vestibular de cada pieza no re-implemente en JS la frontera anterior/posterior de
     * la nomenclatura. Nunca es `null`: toda pieza tiene cara vestibular. Reusa el ÚNICO validador de
     * notación FDI del dominio: una pieza que no existe no tiene nombre de superficie.
     *
     * @return 'labial'|'buccal'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function vestibularSurfaceName(int $fdi): string
    {
        // isAnteriorFdi no valida por sí mismo (solo mira el segundo dígito); se reusa el ÚNICO
        // validador del dominio antes, como el resto de derivaciones, para que una pieza inexistente
        // falle igual que assertValidFdi en vez de devolver un nombre sin sentido.
        self::assertValidFdi($fdi);

        // Vestibular de un ANTERIOR (incisivo/canino) = LABIAL (mira al labio); de un POSTERIOR
        // (premolar/molar) = BUCAL (mira al carrillo). La frontera es la MISMA región anterior/posterior
        // que decide la superficie de mordida (incisal vs oclusal): fuente única isAnteriorFdi.
        return self::isAnteriorFdi($fdi) ? 'labial' : 'buccal';
    }

    /**
     * Nombre CLÍNICO de la superficie LINGUAL (la cara INTERNA/oral de la pieza), DERIVADO de su
     * número FDI: `palatal` en la arcada SUPERIOR (maxilar, cuyas caras internas miran al PALADAR) y
     * `lingual` en la INFERIOR (mandíbula, cuyas caras internas miran a la LENGUA). Es la pareja
     * INTERNA de {@see self::vestibularSurfaceName()} (la cara opuesta a la vestibular): el enum
     * {@see \App\Enums\ToothSurface::LINGUAL} guarda UNA sola cara canónica ('L') porque
     * anatómicamente es la misma superficie oral en toda la boca, pero su NOMBRE clínico cambia con la
     * ARCADA —una «restauración lingual» de un diente superior se dicta «palatina»—. Es una regla FIJA
     * de la nomenclatura anatómica, idéntica para toda clínica (white label): no es una preferencia de
     * marca, es cómo se llama la cara interna según en qué maxilar se implanta la pieza.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele fallar: la frontera de ESTA superficie NO es la
     * región anterior/posterior (como la vestibular) sino la ARCADA ({@see self::toothArch()}) —un
     * incisivo SUPERIOR y un molar SUPERIOR son ambos `palatal`; un incisivo INFERIOR es `lingual`—,
     * así que la pareja vestibular/lingual se rige por EJES DISTINTOS (región vs arcada) y un mapeo que
     * use el mismo criterio para las dos las equivoca. Se deriva de la sola notación —reusando
     * {@see self::toothArch()}, la MISMA fuente única que ubica la arcada de la pieza y que además
     * valida el FDI— y se sirve como CLAVE semántica (la UI white-label la rotula, igual que
     * `side`/`arch`/`tooth_group`) desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI que
     * rotule la cara interna de cada pieza no re-implemente en JS la frontera por arcada de la
     * nomenclatura. Nunca es `null`: toda pieza tiene cara lingual/palatina. Reusa el ÚNICO validador
     * de notación FDI del dominio (vía {@see self::toothArch()}): una pieza que no existe no tiene
     * nombre de superficie.
     *
     * @return 'palatal'|'lingual'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function lingualSurfaceName(int $fdi): string
    {
        // Cara interna de una pieza SUPERIOR (maxilar) = PALATINA (mira al paladar); de una INFERIOR
        // (mandíbula) = LINGUAL (mira a la lengua). La arcada la decide la fuente única toothArch (que
        // además valida el FDI): no se re-deriva aquí el mapeo cuadrante→arcada.
        return self::toothArch($fdi) === 'maxillary' ? 'palatal' : 'lingual';
    }

    /**
     * Nombre ANATÓMICO específico de la pieza (incisivo central, primer molar…), DERIVADO de su número
     * FDI: el rótulo con el que el clínico nombra CADA diente en la ficha, más fino que el GRUPO
     * ({@see self::toothGroup()}: incisivo/canino/premolar/molar, que solo da la CLASE). Es una regla
     * FIJA de la anatomía dental, idéntica para toda clínica (white label): no es una preferencia de
     * marca ni una etiqueta traducible, es qué diente es según su posición en el cuadrante. Se devuelve
     * como CLAVE semántica —igual que {@see self::toothGroup()} / {@see self::sextant()}, que la UI
     * white-label rotula— y NO como texto en un idioma, para no fijar el nombre visible en el dominio.
     *
     * La TRAMPA que un mapeo hardcodeado en JS suele equivocar es doble:
     *  - El ORDINAL del nombre NO es la posición cruda del FDI: la posición 6 es el PRIMER molar (no el
     *    «sexto»), la 7 el segundo y la 8 el tercero —el ordinal se REINICIA por grupo—; y los incisivos
     *    no son «primero/segundo» sino CENTRAL (posición 1) y LATERAL (posición 2).
     *  - En la dentición TEMPORAL las posiciones 4-5 son el PRIMER y SEGUNDO molar de leche, NO premolares
     *    (no hay premolares primarios; {@see self::toothGroup()} ya resuelve esa distinción). Así la MISMA
     *    clave `first_molar`/`second_molar` cubre un molar permanente (posiciones 6-7) y uno de leche
     *    (4-5); la dentición (permanente/temporal, ya expuesta) los separa, igual que hace con `tooth_group`.
     *
     * Se deriva reusando el GRUPO ({@see self::toothGroup()}, que además valida el FDI y ya resuelve la
     * trampa del molar de leche) más la posición, sin re-implementar aquí ni la validez ni la
     * clasificación —así el nombre NO puede divergir del grupo (INVARIANTE: el prefijo de CLASE del
     * nombre es siempre el `tooth_group` de la pieza)—. Se sirve desde el servidor
     * ({@see \App\Http\Controllers\OdontogramReferenceController::dentition()}) para que la UI que rotule
     * cada pieza por su nombre no re-implemente en JS el ordinal por grupo ni la excepción del molar de
     * leche (misma razón que {@see self::toothGroup()} / {@see self::sextant()}). Nunca es `null`: toda
     * pieza nominal tiene nombre. Reusa el ÚNICO validador de notación FDI del dominio (vía
     * {@see self::toothGroup()}): una pieza que no existe no tiene nombre.
     *
     * @return 'central_incisor'|'lateral_incisor'|'canine'|'first_premolar'|'second_premolar'|'first_molar'|'second_molar'|'third_molar'
     *
     * @throws InvalidArgumentException si el FDI no es una pieza nominal válida.
     */
    public static function toothName(int $fdi): string
    {
        // Deriva el grupo desde la fuente única (que valida el FDI y ya distingue molar de leche de
        // premolar): no se re-implementa aquí ni la validez ni la clasificación anatómica.
        $group = self::toothGroup($fdi);
        $position = $fdi % 10;

        return match ($group) {
            // Anteriores: el incisivo se nombra por su posición en el arco (central/lateral), no 1º/2º.
            'incisor' => $position === 1 ? 'central_incisor' : 'lateral_incisor',
            'canine' => 'canine',
            // Premolar (solo permanente): posición 4 = primero, 5 = segundo.
            'premolar' => $position === 4 ? 'first_premolar' : 'second_premolar',
            // Molar: el ordinal se REINICIA por grupo. Permanentes 6/7/8 = 1º/2º/3er molar; molares de
            // leche 4/5 = 1º/2º molar (no hay 3er molar temporal). La MISMA clave cubre ambas denticiones
            // (`dentition` las separa). toothGroup solo marca 'molar' en esas 5 posiciones {4,5,6,7,8},
            // así que el match interno es total sin default.
            'molar' => match ($position) {
                4, 6 => 'first_molar',
                5, 7 => 'second_molar',
                8 => 'third_molar',
            },
        };
    }

    /**
     * Odontograma VIGENTE del paciente: el último evento por clave (pieza + superficie),
     * derivado del log append-only ordenando por fecha del evento y desempatando por id.
     * Devuelve una colección indexada por "{tooth_fdi}:{surface|'*'}".
     */
    public static function currentForPatient(int $patientId): Collection
    {
        $current = static::query()
            ->where('patient_id', $patientId)
            ->orderBy('performed_at')
            ->orderBy('id')
            ->get()
            ->reduce(function (Collection $carry, ToothEvent $event) {
                // Al iterar en orden ascendente, el último visto por clave gana.
                $carry->put($event->currentKey(), $event);

                return $carry;
            }, collect());

        return static::collapseWholeTooth($current);
    }

    /**
     * Colapso pieza-completa↔superficie en el vigente DERIVADO (NO toca el log append-only): un
     * evento de PIEZA COMPLETA ya CONSUMADO —extracción COMPLETADA, corona/implante colocado
     * (COMPLETADO), o ausencia (condición EXISTENTE)— cambia todo el diente y SUPERSEDE los
     * hallazgos por superficie ANTERIORES de esa misma pieza: una pieza extraída no puede seguir
     * mostrando una caries oclusal "vigente" (hallazgo anatómicamente imposible que contamina el
     * odontograma y el plan). Reglas:
     *
     *  - Solo colapsa un evento de pieza completa **consumado**; uno PLANIFICADO (extracción aún no
     *    hecha) no borra nada — el diente sigue como está hasta ejecutarlo, con su caries vigente.
     *  - Solo evicta los hallazgos por superficie ESTRICTAMENTE ANTERIORES al evento de pieza
     *    completa. Los POSTERIORES (p. ej. una caries charteada sobre la corona/implante ya
     *    colocado) coexisten: son hallazgos sobre la pieza nueva, no sobre la que se removió.
     *  - Aplica igual a piezas nominales ("{fdi}:*") y supernumerarias ("S{fdi}>{vecina}:*"): la
     *    identidad de pieza es la clave sin el segmento final de superficie.
     *
     * El log inmutable queda intacto (NOM-004): esto es pura derivación de presentación, reversible.
     *
     * @param  Collection<string,ToothEvent>  $current
     * @return Collection<string,ToothEvent>
     */
    private static function collapseWholeTooth(Collection $current): Collection
    {
        // Índice pieza→evento de pieza completa CONSUMADO (no planificado). Clave = identidad de la
        // pieza (la clave de derivación sin el ":*" final de "toda la pieza").
        $consumed = [];
        foreach ($current as $key => $event) {
            if ($event->is_whole_tooth
                && $event->state !== ToothEventState::PLANIFICADO
                && str_ends_with($key, ':*')) {
                $consumed[substr($key, 0, -2)] = $event;
            }
        }

        if ($consumed === []) {
            return $current;
        }

        return $current->reject(function (ToothEvent $event, string $key) use ($consumed): bool {
            // Las propias entradas de pieza completa nunca se evictan.
            if (str_ends_with($key, ':*')) {
                return false;
            }

            $toothId = substr($key, 0, (int) strrpos($key, ':'));
            $wholeTooth = $consumed[$toothId] ?? null;
            if ($wholeTooth === null) {
                return false;
            }

            // Evicta el hallazgo por superficie si es anterior (o simultáneo previo por id) al evento
            // de pieza completa consumado; los posteriores se conservan.
            $eventTs = $event->performed_at?->getTimestamp() ?? 0;
            $wholeTs = $wholeTooth->performed_at?->getTimestamp() ?? 0;

            return $eventTs !== $wholeTs
                ? $eventTs < $wholeTs
                : $event->id < $wholeTooth->id;
        });
    }

    /** Clave de agrupación para la derivación del estado vigente. */
    public function currentKey(): string
    {
        $surface = $this->surface instanceof ToothSurface ? $this->surface->value : '*';

        // Un supernumerario es una pieza EXTRA cuyo tooth_fdi NO está atado a la notación FDI (la
        // validación de alta solo pasa por assertValidFdi las piezas nominales), así que puede
        // COMPARTIR número con una pieza nominal. Sin distinguirlo, su evento sobrescribiría en la
        // derivación el estado vigente de esa pieza nominal del mismo número —una de las dos piezas
        // desaparecería del odontograma vigente—. La clave lo separa por su marca y por la pieza
        // vecina a la que se liga: dos supernumerarios ligados a vecinas distintas son piezas
        // distintas. Las claves de las piezas nominales quedan intactas (compatibilidad).
        if ($this->is_supernumerary) {
            $neighbor = $this->neighbor_tooth_fdi ?? '?';

            return "S{$this->tooth_fdi}>{$neighbor}:{$surface}";
        }

        return "{$this->tooth_fdi}:{$surface}";
    }

    /** Solo eventos aún pendientes de ejecutar (para el plan de tratamiento). */
    public function scopePlanned(Builder $query): Builder
    {
        return $query->where('state', ToothEventState::PLANIFICADO->value);
    }
}
