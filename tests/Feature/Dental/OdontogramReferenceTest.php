<?php

namespace Tests\Feature\Dental;

use App\Enums\ToothEventState;
use App\Enums\ToothEventType;
use App\Enums\ToothSurface;
use App\Enums\TreatmentPhase;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API de referencia de piezas del odontograma: el mapa de dentición FDI que la
 * UI del odontograma consume para dibujar su rejilla y ofrecer solo superficies válidas por pieza.
 * Reference data white-label (notación FDI universal), no PHI; misma capacidad de escritura clínica
 * que la paleta del catálogo. Verifica que el mapa se DERIVA del dominio (assertValidFdi/isAnteriorFdi),
 * no de una tabla duplicada en JS.
 */
class OdontogramReferenceTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    public function test_devuelve_la_denticion_completa_y_el_catalogo_de_superficies(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk()
            // 32 permanentes (4 cuadrantes × 8) + 20 temporales (4 × 5) = 52 piezas FDI reales.
            ->assertJsonCount(52, 'teeth')
            ->assertJsonCount(count(ToothSurface::cases()), 'surfaces')
            ->assertJsonStructure([
                'surfaces' => [['value', 'label']],
                'teeth' => [['fdi', 'universal', 'palmer', 'quadrant', 'position', 'dentition', 'is_anterior', 'tooth_group', 'arch', 'side', 'contralateral', 'antagonist', 'mesial_neighbor', 'distal_neighbor', 'permanent_successor', 'permanent_predecessor', 'is_succedaneous', 'root_count', 'sextant', 'vestibular_surface', 'lingual_surface', 'tooth_name', 'allowed_surfaces']],
            ]);
    }

    public function test_expone_la_arcada_y_el_lado_anatomico_derivados_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // Arcada (maxilar/mandibular) y lado (derecho/izquierdo del PACIENTE) salen de la fuente única
        // del dominio ({@see \App\Models\ToothEvent::toothArch()} / ::toothSide()); juntos ubican la
        // pieza en la boca y la UI los RECIBE para maquetar los cuatro cuadrantes sin re-derivar el
        // mapeo cuadrante→posición en JS (misma razón que `universal`/`tooth_group`).
        $teeth = collect($res->json('teeth'))->keyBy('fdi');

        // Los cuatro cuadrantes permanentes, uno por esquina de la boca:
        //   1 = sup. der. · 2 = sup. izq. · 3 = inf. izq. · 4 = inf. der. (perspectiva del paciente).
        $this->assertSame(['maxillary', 'right'], [$teeth[11]['arch'], $teeth[11]['side']]);
        $this->assertSame(['maxillary', 'left'], [$teeth[21]['arch'], $teeth[21]['side']]);
        $this->assertSame(['mandibular', 'left'], [$teeth[31]['arch'], $teeth[31]['side']]);
        $this->assertSame(['mandibular', 'right'], [$teeth[41]['arch'], $teeth[41]['side']]);

        // La dentición temporal replica el mapeo 1-4 → 5-8 (mismo cuadrante físico de la boca).
        $this->assertSame(['maxillary', 'right'], [$teeth[55]['arch'], $teeth[55]['side']]);
        $this->assertSame(['maxillary', 'left'], [$teeth[65]['arch'], $teeth[65]['side']]);
        $this->assertSame(['mandibular', 'left'], [$teeth[75]['arch'], $teeth[75]['side']]);
        $this->assertSame(['mandibular', 'right'], [$teeth[85]['arch'], $teeth[85]['side']]);

        // Coherencia global: cada pieza cae en exactamente una arcada y un lado (52 piezas repartidas
        // en las cuatro esquinas), y la partición por arcada respeta la dentición (permanente vs temporal).
        $byArch = collect($res->json('teeth'))->groupBy('arch');
        $this->assertEqualsCanonicalizing(['maxillary', 'mandibular'], $byArch->keys()->all());
        $this->assertSame(26, $byArch['maxillary']->count());   // (8+8) permanentes + (5+5) temporales
        $this->assertSame(26, $byArch['mandibular']->count());
    }

    public function test_expone_la_numeracion_universal_derivada_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // La conversión FDI→Universal sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::universalNotation()}); la UI la RECIBE, no la re-implementa
        // en JS (misma razón que `is_anterior`/`allowed_surfaces`). Se verifican las fronteras de los
        // cuatro cuadrantes permanentes (numeración corrida 1-32) y de los cuatro temporales (A-T).
        $universal = collect($res->json('teeth'))->pluck('universal', 'fdi');

        // Permanentes (1-32): recorrido molar sup. der.=1 → arcada superior → arcada inferior=32.
        $this->assertSame('8', $universal[11]);   // incisivo central sup. der.
        $this->assertSame('1', $universal[18]);   // 3er molar sup. der.
        $this->assertSame('9', $universal[21]);   // incisivo central sup. izq.
        $this->assertSame('16', $universal[28]);  // 3er molar sup. izq.
        $this->assertSame('24', $universal[31]);  // incisivo central inf. izq.
        $this->assertSame('17', $universal[38]);  // 3er molar inf. izq.
        $this->assertSame('25', $universal[41]);  // incisivo central inf. der.
        $this->assertSame('32', $universal[48]);  // 3er molar inf. der.

        // Temporales/de leche (A-T): mismo recorrido, con letras.
        $this->assertSame('E', $universal[51]);   // incisivo central primario sup. der.
        $this->assertSame('A', $universal[55]);   // 2º molar primario sup. der.
        $this->assertSame('F', $universal[61]);   // incisivo central primario sup. izq.
        $this->assertSame('J', $universal[65]);   // 2º molar primario sup. izq.
        $this->assertSame('O', $universal[71]);   // incisivo central primario inf. izq.
        $this->assertSame('K', $universal[75]);   // 2º molar primario inf. izq.
        $this->assertSame('P', $universal[81]);   // incisivo central primario inf. der.
        $this->assertSame('T', $universal[85]);   // 2º molar primario inf. der.
    }

    public function test_expone_el_simbolo_palmer_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El símbolo Palmer intra-cuadrante sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::palmerNotation()}); la UI lo RECIBE y le antepone el corchete
        // de cuadrante (render, derivado del `quadrant`). Permanentes = posición 1-8 (mismo símbolo en
        // los cuatro cuadrantes); temporales = A-E.
        $palmer = collect($res->json('teeth'))->pluck('palmer', 'fdi');

        // Permanentes: incisivo central = 1 en los cuatro cuadrantes; tercer molar = 8.
        $this->assertSame('1', $palmer[11]);  // incisivo central sup. der.
        $this->assertSame('8', $palmer[18]);  // 3er molar sup. der.
        $this->assertSame('1', $palmer[21]);  // incisivo central sup. izq.
        $this->assertSame('8', $palmer[38]);  // 3er molar inf. izq.
        $this->assertSame('1', $palmer[41]);  // incisivo central inf. der.

        // Temporales/de leche: incisivo central = A; segundo molar = E.
        $this->assertSame('A', $palmer[51]);  // incisivo central primario sup. der.
        $this->assertSame('E', $palmer[55]);  // 2º molar primario sup. der.
        $this->assertSame('A', $palmer[61]);  // incisivo central primario sup. izq.
        $this->assertSame('E', $palmer[75]);  // 2º molar primario inf. izq.
        $this->assertSame('A', $palmer[81]);  // incisivo central primario inf. der.
    }

    public function test_expone_el_grupo_anatomico_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El grupo anatómico (incisivo/canino/premolar/molar) sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::toothGroup()}); la UI que agrupe/rotule piezas por su clase lo
        // RECIBE, no lo re-implementa en JS (misma razón que `is_anterior`/`universal`).
        $group = collect($res->json('teeth'))->pluck('tooth_group', 'fdi');

        // Permanente: 1-2 incisivo, 3 canino, 4-5 premolar, 6-8 molar.
        $this->assertSame('incisor', $group[11]);
        $this->assertSame('canine', $group[13]);
        $this->assertSame('premolar', $group[14]);
        $this->assertSame('molar', $group[16]);
        $this->assertSame('molar', $group[18]);

        // Temporal: las posiciones 4-5 son MOLARES de leche, no premolares (la trampa que un mapeo en
        // JS suele fallar). Ninguna pieza primaria puede ser premolar.
        $this->assertSame('molar', $group[54]);
        $this->assertSame('molar', $group[85]);
        $temporales = collect($res->json('teeth'))->where('dentition', 'temporary')->pluck('tooth_group');
        $this->assertNotContains('premolar', $temporales->all());
    }

    public function test_expone_el_sucesor_permanente_de_los_temporales_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El sucesor permanente de cada temporal sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::permanentSuccessorFdi()}); la UI de dentición mixta lo RECIBE,
        // no re-implementa el mapeo en JS (misma razón que `universal`/`tooth_group`/`arch`/`side`).
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $succ = $teeth->map(fn ($t) => $t['permanent_successor']);

        // Temporal → permanente del mismo cuadrante físico y misma posición (cuadrante−4, posición).
        $this->assertSame(11, $succ[51]);   // incisivo central de leche → incisivo central permanente
        $this->assertSame(21, $succ[61]);
        $this->assertSame(31, $succ[71]);
        $this->assertSame(41, $succ[81]);
        $this->assertSame(13, $succ[53]);   // canino de leche → canino permanente

        // LA TRAMPA: los MOLARES de leche (posiciones 4-5) los suceden PREMOLARES, no molares — el grupo
        // anatómico CAMBIA entre el temporal y su sucesor (un mapeo en JS suele mantener "molar").
        $this->assertSame(14, $succ[54]);   // 1er molar de leche → 1er PREMOLAR permanente
        $this->assertSame(15, $succ[55]);   // 2º molar de leche  → 2º  PREMOLAR permanente
        $this->assertSame(45, $succ[85]);
        $this->assertSame('molar', $teeth[55]['tooth_group']);      // el temporal es molar…
        $this->assertSame('premolar', $teeth[15]['tooth_group']);   // …pero su sucesor es premolar

        // Las piezas PERMANENTES no tienen «sucesor permanente» (ya son definitivas) → null. Incluye a
        // los molares permanentes (posiciones 6-8), que además no tienen predecesor temporal.
        $this->assertNull($succ[11]);
        $this->assertNull($succ[16]);
        $this->assertNull($succ[48]);

        // Coherencia global: exactamente las 20 piezas temporales traen sucesor; las 32 permanentes, null.
        $conSucesor = collect($res->json('teeth'))->whereNotNull('permanent_successor');
        $this->assertCount(20, $conSucesor);
        $this->assertTrue($conSucesor->every(fn ($t) => $t['dentition'] === 'temporary'));
        // Todo sucesor apunta a una pieza permanente real presente en el mapa (cuadrantes 1-4).
        $fdis = collect($res->json('teeth'))->pluck('fdi')->all();
        $this->assertTrue($conSucesor->every(fn ($t) => in_array($t['permanent_successor'], $fdis, true)
            && intdiv($t['permanent_successor'], 10) <= 4));
    }

    public function test_expone_el_predecesor_temporal_de_las_permanentes_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El predecesor de leche de cada permanente sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::permanentPredecessorFdi()}) — la relación INVERSA del
        // sucesor. Se expone en la fila de la PERMANENTE para completar el enlace BIDIRECCIONAL de la
        // dentición mixta sin que la UI invierta el mapa de sucesores en JS.
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $pred = $teeth->map(fn ($t) => $t['permanent_predecessor']);

        // Permanente → temporal del mismo cuadrante físico y misma posición (cuadrante+4, posición).
        $this->assertSame(51, $pred[11]);   // incisivo central permanente ← incisivo central de leche
        $this->assertSame(61, $pred[21]);
        $this->assertSame(71, $pred[31]);
        $this->assertSame(81, $pred[41]);
        $this->assertSame(53, $pred[13]);   // canino permanente ← canino de leche

        // LA TRAMPA (en inverso): los PREMOLARES permanentes (posiciones 4-5) los precedieron MOLARES
        // de leche — el grupo anatómico CAMBIA entre la pieza y su predecesor (un mapeo en JS suele
        // mantener "premolar").
        $this->assertSame(54, $pred[14]);   // 1er PREMOLAR permanente ← 1er molar de leche
        $this->assertSame(55, $pred[15]);   // 2º  PREMOLAR permanente ← 2º  molar de leche
        $this->assertSame(85, $pred[45]);
        $this->assertSame('premolar', $teeth[15]['tooth_group']);   // la permanente es premolar…
        $this->assertSame('molar', $teeth[55]['tooth_group']);      // …pero su predecesor es molar

        // Los MOLARES permanentes (posiciones 6-8) erupcionan SIN predecesor de leche → null.
        $this->assertNull($pred[16]);
        $this->assertNull($pred[18]);
        $this->assertNull($pred[48]);
        // Un diente de leche es la PRIMERA dentición: no reemplaza a nada → null.
        $this->assertNull($pred[55]);
        $this->assertNull($pred[81]);

        // Coherencia global: exactamente las 20 piezas permanentes 1-5 traen predecesor (las mismas 20
        // posiciones que tienen sucesor los temporales); las 32 restantes (12 molares permanentes + 20
        // temporales), null.
        $conPredecesor = collect($res->json('teeth'))->whereNotNull('permanent_predecessor');
        $this->assertCount(20, $conPredecesor);
        $this->assertTrue($conPredecesor->every(fn ($t) => $t['dentition'] === 'permanent'
            && ($t['fdi'] % 10) <= 5));
        // Todo predecesor apunta a una pieza temporal real presente en el mapa (cuadrantes 5-8).
        $fdis = collect($res->json('teeth'))->pluck('fdi')->all();
        $this->assertTrue($conPredecesor->every(fn ($t) => in_array($t['permanent_predecessor'], $fdis, true)
            && intdiv($t['permanent_predecessor'], 10) >= 5));

        // Inversa exacta: sucesor(predecesor(permanente)) == permanente (enlace bidireccional coherente).
        $succ = $teeth->map(fn ($t) => $t['permanent_successor']);
        foreach ($conPredecesor as $t) {
            $this->assertSame($t['fdi'], $succ[$t['permanent_predecessor']],
                "Predecesor de {$t['fdi']} debe tener a {$t['fdi']} como sucesor (inversa exacta)");
        }
    }

    public function test_expone_la_pieza_homologa_contralateral_derivada_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // La homóloga contralateral (el mismo diente del OTRO lado de la MISMA arcada) sale de la
        // fuente única del dominio ({@see \App\Models\ToothEvent::contralateralFdi()}); la UI la RECIBE
        // para maquetar cada arcada en espejo y ofrecer la comparación con la pieza simétrica, sin
        // re-implementar el reflejo de la línea media en JS (misma razón que `arch`/`side`).
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $contra = $teeth->map(fn ($t) => $t['contralateral']);

        // El diente espejo a través de la línea media: cuadrante pareja de la arcada, MISMA posición.
        $this->assertSame(21, $contra[11]);
        $this->assertSame(11, $contra[21]);
        $this->assertSame(41, $contra[31]);
        $this->assertSame(26, $contra[16]);   // 1er molar sup. der. ↔ 1er molar sup. izq.
        $this->assertSame(65, $contra[55]);   // el reflejo también en la dentición temporal
        $this->assertSame(75, $contra[85]);

        // LA TRAMPA: conserva la ARCADA y voltea el LADO (no al revés), y no es «±10 al cuadrante» a
        // ciegas. Recorre TODAS las piezas: cada homóloga queda en la misma arcada, el lado opuesto, y
        // conserva grupo, dentición y posición que su pieza.
        foreach ($res->json('teeth') as $t) {
            $mirror = $teeth[$t['contralateral']];
            $this->assertSame($t['arch'], $mirror['arch'], "La homóloga de {$t['fdi']} conserva la arcada");
            $this->assertNotSame($t['side'], $mirror['side'], "La homóloga de {$t['fdi']} voltea el lado");
            $this->assertSame($t['tooth_group'], $mirror['tooth_group'], "La homóloga de {$t['fdi']} conserva el grupo");
            $this->assertSame($t['dentition'], $mirror['dentition'], "La homóloga de {$t['fdi']} conserva la dentición");
            $this->assertSame($t['position'], $mirror['position'], "La homóloga de {$t['fdi']} conserva la posición");
        }

        // Relación SIMÉTRICA (su propia inversa): la contralateral de la contralateral es la original.
        foreach ($res->json('teeth') as $t) {
            $this->assertSame($t['fdi'], $contra[$t['contralateral']],
                "La contralateral de la contralateral de {$t['fdi']} debe ser {$t['fdi']} (relación simétrica)");
        }

        // Coherencia global: NINGUNA pieza carece de homóloga (todo diente tiene su espejo); toda
        // homóloga apunta a una pieza real presente en el mapa. Para el incisivo central coincide con
        // el vecino MESIAL (los dos centrales se contactan por la línea media); en el resto difiere.
        $sinContra = collect($res->json('teeth'))->whereNull('contralateral');
        $this->assertCount(0, $sinContra);
        $fdis = collect($res->json('teeth'))->pluck('fdi')->all();
        $this->assertTrue(collect($res->json('teeth'))->every(fn ($t) => in_array($t['contralateral'], $fdis, true)));
        $this->assertSame($teeth[11]['mesial_neighbor'], $contra[11]);      // central: mesial == contralateral
        $this->assertNotSame($teeth[13]['mesial_neighbor'], $contra[13]);   // canino: difieren
    }

    public function test_expone_la_pieza_antagonista_derivada_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El antagonista (la pieza que OCLUYE contra esta, en la arcada OPUESTA y el MISMO lado) sale
        // de la fuente única del dominio ({@see \App\Models\ToothEvent::antagonistFdi()}); la UI lo
        // RECIBE para enfrentar pares oclusales (contactos, desgaste, extrusión) sin re-implementar el
        // emparejamiento en JS (misma razón que `arch`/`side`/`contralateral`).
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $antag = $teeth->map(fn ($t) => $t['antagonist']);

        // El diente que muerde de enfrente: arcada opuesta, MISMO lado, MISMA posición.
        $this->assertSame(41, $antag[11]);
        $this->assertSame(11, $antag[41]);
        $this->assertSame(31, $antag[21]);
        $this->assertSame(36, $antag[26]);   // 1er molar sup. izq. ↔ 1er molar inf. izq.
        $this->assertSame(81, $antag[51]);   // el emparejamiento también en la dentición temporal
        $this->assertSame(55, $antag[85]);

        // LA TRAMPA: es el ESPEJO del contralateral —conserva el LADO y voltea la ARCADA (no al revés)—
        // y usa OTRO emparejamiento de cuadrantes. Recorre TODAS las piezas: cada antagonista queda en
        // la arcada opuesta, el MISMO lado, y conserva grupo, dentición y posición que su pieza.
        foreach ($res->json('teeth') as $t) {
            $opposing = $teeth[$t['antagonist']];
            $this->assertNotSame($t['arch'], $opposing['arch'], "El antagonista de {$t['fdi']} voltea la arcada");
            $this->assertSame($t['side'], $opposing['side'], "El antagonista de {$t['fdi']} conserva el lado");
            $this->assertSame($t['tooth_group'], $opposing['tooth_group'], "El antagonista de {$t['fdi']} conserva el grupo");
            $this->assertSame($t['dentition'], $opposing['dentition'], "El antagonista de {$t['fdi']} conserva la dentición");
            $this->assertSame($t['position'], $opposing['position'], "El antagonista de {$t['fdi']} conserva la posición");
            // ESPEJO del contralateral: uno voltea el lado, el otro la arcada → nunca coinciden.
            $this->assertNotSame($t['antagonist'], $t['contralateral'], "El antagonista de {$t['fdi']} difiere del contralateral");
        }

        // Relación SIMÉTRICA (su propia inversa): el antagonista del antagonista es la pieza original.
        foreach ($res->json('teeth') as $t) {
            $this->assertSame($t['fdi'], $antag[$t['antagonist']],
                "El antagonista del antagonista de {$t['fdi']} debe ser {$t['fdi']} (relación simétrica)");
        }

        // Coherencia global: NINGUNA pieza carece de antagonista (toda pieza tiene su opuesta que
        // muerde); todo antagonista apunta a una pieza real presente en el mapa.
        $sinAntag = collect($res->json('teeth'))->whereNull('antagonist');
        $this->assertCount(0, $sinAntag);
        $fdis = collect($res->json('teeth'))->pluck('fdi')->all();
        $this->assertTrue(collect($res->json('teeth'))->every(fn ($t) => in_array($t['antagonist'], $fdis, true)));
    }

    public function test_expone_los_vecinos_mesial_y_distal_derivados_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // Los contactos mesial/distal salen de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::mesialNeighborFdi()} / {@see \App\Models\ToothEvent::distalNeighborFdi()});
        // la UI del odontograma los RECIBE para dibujar los contactos interproximales sin re-implementar
        // el cruce de la línea media ni el tope por cuadrante en JS.
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $mesial = $teeth->map(fn ($t) => $t['mesial_neighbor']);
        $distal = $teeth->map(fn ($t) => $t['distal_neighbor']);

        // LA TRAMPA: el incisivo central cruza la línea media al cuadrante contrario (11↔21), NO a su
        // propia posición 2 (esa es la vecina DISTAL).
        $this->assertSame(21, $mesial[11]);
        $this->assertSame(12, $distal[11]);
        $this->assertSame(11, $mesial[21]);
        $this->assertSame(41, $mesial[31]);
        $this->assertSame(61, $mesial[51]);   // el cruce también en la dentición temporal

        // Piezas intermedias: una posición a cada lado en el mismo cuadrante.
        $this->assertSame(12, $mesial[13]);
        $this->assertSame(14, $distal[13]);

        // La pieza más posterior de cada cuadrante no tiene vecino distal (nada erupciona por detrás).
        $this->assertNull($distal[18]);   // 3er molar permanente
        $this->assertNull($distal[55]);   // 2º molar de leche
        $this->assertSame(17, $mesial[18]);

        // Coherencia global: exactamente 8 piezas (la más posterior de cada uno de los 8 cuadrantes)
        // no tienen vecino distal; NINGUNA carece de vecino mesial (todo diente contacta hacia la línea
        // media). Todo vecino apunta a una pieza real presente en el mapa.
        $sinDistal = collect($res->json('teeth'))->whereNull('distal_neighbor');
        $this->assertCount(8, $sinDistal);
        $sinMesial = collect($res->json('teeth'))->whereNull('mesial_neighbor');
        $this->assertCount(0, $sinMesial);
        $fdis = collect($res->json('teeth'))->pluck('fdi')->all();
        $conDistal = collect($res->json('teeth'))->whereNotNull('distal_neighbor');
        $this->assertTrue($conDistal->every(fn ($t) => in_array($t['distal_neighbor'], $fdis, true)));
        $this->assertTrue(collect($res->json('teeth'))->every(fn ($t) => in_array($t['mesial_neighbor'], $fdis, true)));
    }

    public function test_expone_el_conteo_nominal_de_raices_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El conteo nominal de raíces sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::rootCount()}); la UI del charteo endodóntico lo RECIBE para
        // sembrar el esquema radicular, no re-implementa el cruce grupo×arcada en JS (misma razón que
        // `tooth_group`/`arch`). Es el conteo NOMINAL de libro de texto, no la morfología por paciente.
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $roots = $teeth->map(fn ($t) => $t['root_count']);

        // Anteriores (incisivos y caninos): 1 raíz, en permanente y temporal.
        $this->assertSame(1, $roots[11]);   // incisivo central permanente
        $this->assertSame(1, $roots[13]);   // canino permanente
        $this->assertSame(1, $roots[51]);   // incisivo central de leche
        $this->assertSame(1, $roots[63]);   // canino de leche

        // LA TRAMPA #1 (molares): la ARCADA manda. Superiores 3 raíces, inferiores 2 — igual en
        // permanentes y en molares de leche. Un mapeo por grupo que ignore la arcada los igualaría.
        $this->assertSame(3, $roots[16]);   // 1er molar SUPERIOR permanente
        $this->assertSame(2, $roots[46]);   // 1er molar INFERIOR permanente (mismo grupo, otra arcada)
        $this->assertSame(3, $roots[18]);   // 3er molar superior (nominal; el real suele fusionarse)
        $this->assertSame(3, $roots[54]);   // 1er molar de leche SUPERIOR → 3
        $this->assertSame(2, $roots[84]);   // 1er molar de leche INFERIOR → 2

        // LA TRAMPA #2 (premolares): 1 raíz, SALVO el PRIMER premolar SUPERIOR (2 raíces).
        $this->assertSame(2, $roots[14]);   // 1er premolar superior derecho
        $this->assertSame(2, $roots[24]);   // 1er premolar superior izquierdo
        $this->assertSame(1, $roots[15]);   // 2º premolar superior → 1
        $this->assertSame(1, $roots[44]);   // 1er premolar INFERIOR → 1 (la excepción es solo maxilar)

        // Coherencia global: toda pieza tiene ≥1 raíz (ninguna null ni 0); el conteo es consistente con
        // el par grupo×arcada de la propia fila (no un dato suelto), y homóloga/antagonista —que
        // conservan grupo y difieren en lado/arcada respectivamente— coinciden solo cuando toca:
        //  · la HOMÓLOGA conserva la arcada → SIEMPRE mismo conteo de raíces.
        //  · el ANTAGONISTA voltea la arcada → puede DIFERIR (un molar superior vs su antagonista inferior).
        $this->assertTrue(collect($res->json('teeth'))->every(fn ($t) => $t['root_count'] >= 1));
        foreach ($res->json('teeth') as $t) {
            $this->assertSame($roots[$t['fdi']], $roots[$t['contralateral']],
                "La homóloga de {$t['fdi']} conserva la arcada → mismo conteo de raíces");
        }
        // El antagonista de un molar superior (3 raíces) es un molar inferior (2): la arcada cambia el
        // conteo. Se comprueba puntualmente para no fijar como invariante algo que solo aplica a molares.
        $this->assertNotSame($roots[16], $roots[$teeth[16]['antagonist']]);   // 16(3) vs 46(2)
    }

    public function test_expone_el_sextante_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El sextante (la segmentación estándar de la boca en 6 regiones) sale de la fuente única del
        // dominio ({@see \App\Models\ToothEvent::sextant()}); la UI lo RECIBE como clave semántica para
        // agrupar/resumir por zona, no re-implementa la partición en JS (misma razón que `arch`/`side`).
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $sextant = $teeth->map(fn ($t) => $t['sextant']);

        // Posteriores (premolares y molares): un sextante por cuadrante, separado por lado del paciente.
        $this->assertSame('upper_right', $sextant[16]);   // 1er molar sup. der.
        $this->assertSame('upper_left', $sextant[26]);    // 1er molar sup. izq.
        $this->assertSame('lower_left', $sextant[36]);    // 1er molar inf. izq.
        $this->assertSame('lower_right', $sextant[46]);   // 1er molar inf. der.
        $this->assertSame('upper_right', $sextant[14]);   // 1er premolar sup. der. (posición 4 = posterior)

        // LA TRAMPA: el sextante ANTERIOR abarca de canino a canino CRUZANDO la línea media (los DOS
        // cuadrantes de la arcada), así que un anterior derecho y su homólogo izquierdo caen en el
        // MISMO sextante — un mapeo «un sextante por cuadrante» los partiría en dos.
        $this->assertSame('upper_anterior', $sextant[13]);   // canino sup. DERECHO …
        $this->assertSame('upper_anterior', $sextant[23]);   // … y canino sup. IZQUIERDO: mismo sextante
        $this->assertSame('upper_anterior', $sextant[11]);
        $this->assertSame('upper_anterior', $sextant[21]);
        $this->assertSame('lower_anterior', $sextant[33]);
        $this->assertSame('lower_anterior', $sextant[43]);

        // La geometría es dentición-agnóstica: una pieza temporal también ocupa una de las seis zonas.
        $this->assertSame('upper_right', $sextant[54]);   // 1er molar de leche sup. der. (posterior)
        $this->assertSame('upper_anterior', $sextant[63]); // canino de leche sup. izq. (anterior, cruza)
        $this->assertSame('lower_anterior', $sextant[71]); // incisivo central de leche inf. izq.
        $this->assertSame('lower_right', $sextant[85]);   // 2º molar de leche inf. der. (posterior)

        // Coherencia global: exactamente los 6 sextantes canónicos, ninguna pieza sin sextante, y el
        // reparto respeta arcada/región/lado de la propia fila (no es un dato suelto).
        $keys = ['upper_right', 'upper_anterior', 'upper_left', 'lower_left', 'lower_anterior', 'lower_right'];
        $bySextant = collect($res->json('teeth'))->groupBy('sextant');
        $this->assertEqualsCanonicalizing($keys, $bySextant->keys()->all());
        $this->assertCount(0, collect($res->json('teeth'))->whereNull('sextant'));

        // Conteo por sextante: los ANTERIORES (posiciones 1-3 de dos cuadrantes, en permanente y
        // temporal) reúnen 12 piezas; cada POSTERIOR (positions 4-8 perm + 4-5 temp de un cuadrante), 7.
        $this->assertSame(12, $bySextant['upper_anterior']->count());
        $this->assertSame(12, $bySextant['lower_anterior']->count());
        foreach (['upper_right', 'upper_left', 'lower_right', 'lower_left'] as $post) {
            $this->assertSame(7, $bySextant[$post]->count(), "El sextante posterior {$post} reúne 7 piezas");
        }

        foreach ($res->json('teeth') as $t) {
            $s = $t['sextant'];
            // El prefijo de arcada del sextante coincide con la arcada de la pieza (fuente única).
            $this->assertSame($t['arch'] === 'maxillary', str_starts_with($s, 'upper_'),
                "El sextante de {$t['fdi']} concuerda con su arcada");
            // El sufijo `_anterior` equivale EXACTAMENTE a ser pieza anterior (canino a canino).
            $this->assertSame($t['is_anterior'], str_ends_with($s, '_anterior'),
                "El sextante anterior de {$t['fdi']} equivale a is_anterior");
            // En los POSTERIORES el segmento lleva el lado anatómico del paciente (fuente única).
            if (! $t['is_anterior']) {
                $this->assertStringEndsWith($t['side'], $s, "El sextante posterior de {$t['fdi']} lleva su lado");
            }
        }

        // Coherencia con las otras derivaciones de posición:
        //  · la HOMÓLOGA de un ANTERIOR queda en su MISMO sextante (cruza la línea media); la de un
        //    posterior, en el sextante opuesto de la misma arcada.
        $this->assertSame($sextant[11], $sextant[$teeth[11]['contralateral']]);   // 11↔21 upper_anterior
        $this->assertSame('upper_left', $sextant[$teeth[16]['contralateral']]);   // 16 upper_right → 26 upper_left
        foreach (collect($res->json('teeth'))->where('is_anterior', true) as $t) {
            $this->assertSame($t['sextant'], $sextant[$t['contralateral']],
                "La homóloga del anterior {$t['fdi']} queda en su mismo sextante (cruza la línea media)");
        }
        //  · el ANTAGONISTA voltea la arcada (`upper_*`↔`lower_*`) conservando el SEGMENTO.
        foreach ($res->json('teeth') as $t) {
            $seg = substr($t['sextant'], (int) strpos($t['sextant'], '_') + 1);
            $antagSextant = $sextant[$t['antagonist']];
            $this->assertSame($seg, substr($antagSextant, (int) strpos($antagSextant, '_') + 1),
                "El antagonista de {$t['fdi']} conserva el segmento del sextante");
            $this->assertNotSame(str_starts_with($t['sextant'], 'upper_'), str_starts_with($antagSextant, 'upper_'),
                "El antagonista de {$t['fdi']} voltea la arcada del sextante");
        }
    }

    public function test_expone_si_la_pieza_es_sucedanea_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // Si la pieza es SUCEDÁNEA (una permanente que reemplaza a una temporal) sale de la fuente única
        // del dominio ({@see \App\Models\ToothEvent::isSuccedaneous()}); la UI lo RECIBE para decidir a
        // qué permanentes dibujar «reemplaza a la temporal X», no re-deriva la distinción en JS.
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $succ = $teeth->map(fn ($t) => $t['is_succedaneous']);

        // Sucedáneas: incisivos, caninos y premolares permanentes (posiciones 1-5 de cuadrantes 1-4).
        $this->assertTrue($succ[11]);  // incisivo central permanente
        $this->assertTrue($succ[13]);  // canino permanente
        $this->assertTrue($succ[15]);  // 2º premolar permanente (posición 5)
        $this->assertTrue($succ[24]);  // 1er premolar permanente
        $this->assertTrue($succ[45]);  // premolar inferior

        // LA TRAMPA: los MOLARES permanentes (posiciones 6-8) son ACCESIONALES —erupcionan sin diente de
        // leche que reemplazar—, así que NO son sucedáneos aunque sean permanentes.
        $this->assertFalse($succ[16]);  // 1er molar permanente (el «molar de los 6 años»)
        $this->assertFalse($succ[17]);
        $this->assertFalse($succ[18]);  // tercer molar
        $this->assertFalse($succ[36]);
        $this->assertFalse($succ[48]);

        // El otro false: una pieza TEMPORAL no es sucedánea (es la primera dentición, la que se
        // reemplaza), pese a devolver también false — la UI la separa con `dentition`.
        $this->assertFalse($succ[51]);  // incisivo central de leche
        $this->assertFalse($succ[54]);  // 1er molar de leche
        $this->assertFalse($succ[85]);  // 2º molar de leche inferior

        // INVARIANTE con la referencia de dentición mixta: una pieza es sucedánea SI Y SOLO SI tiene
        // predecesor temporal (`permanent_predecessor`), la fuente de la que se deriva. No pueden divergir.
        foreach ($res->json('teeth') as $t) {
            $this->assertSame($t['permanent_predecessor'] !== null, $t['is_succedaneous'],
                "is_succedaneous de {$t['fdi']} debe equivaler a tener permanent_predecessor");
        }

        // Coherencia con `dentition`/`tooth_group`: toda sucedánea es PERMANENTE y NO-molar; y dentro de
        // las permanentes, ser sucedánea equivale EXACTAMENTE a no ser molar (fija la equivalencia).
        foreach (collect($res->json('teeth'))->where('is_succedaneous', true) as $t) {
            $this->assertSame('permanent', $t['dentition'], "La sucedánea {$t['fdi']} es permanente");
            $this->assertNotSame('molar', $t['tooth_group'], "La sucedánea {$t['fdi']} no es molar");
        }
        foreach (collect($res->json('teeth'))->where('dentition', 'permanent') as $t) {
            $this->assertSame($t['tooth_group'] !== 'molar', $t['is_succedaneous'],
                "En permanentes, ser sucedánea equivale a no ser molar ({$t['fdi']})");
        }

        // Conteo: las sucedáneas son las 20 piezas permanentes no-molares (5 posiciones × 4 cuadrantes).
        $this->assertSame(20, collect($res->json('teeth'))->where('is_succedaneous', true)->count());
    }

    public function test_expone_el_nombre_clinico_de_las_superficies_libres_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El nombre clínico de las caras VESTIBULAR y LINGUAL sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::vestibularSurfaceName()} / ::lingualSurfaceName()); la UI que
        // rotule las caras de cada pieza lo RECIBE, no re-implementa la nomenclatura en JS (misma razón
        // que `side`/`arch`/`tooth_group`). El enum ToothSurface guarda una cara canónica ('V'/'L'); el
        // nombre clínico es el refinamiento por pieza.
        $teeth = collect($res->json('teeth'))->keyBy('fdi');
        $vest = $teeth->map(fn ($t) => $t['vestibular_surface']);
        $ling = $teeth->map(fn ($t) => $t['lingual_surface']);

        // VESTIBULAR por REGIÓN: labial en anteriores (miran al labio), buccal en posteriores (carrillo).
        $this->assertSame('labial', $vest[11]);   // incisivo central: anterior → labial
        $this->assertSame('labial', $vest[13]);   // canino: anterior → labial
        $this->assertSame('buccal', $vest[14]);   // 1er premolar: posterior → buccal
        $this->assertSame('buccal', $vest[16]);   // molar: posterior → buccal
        $this->assertSame('labial', $vest[51]);   // también en la dentición temporal
        $this->assertSame('buccal', $vest[54]);   // 1er molar de leche → buccal

        // LINGUAL por ARCADA: palatal en la superior (mira al paladar), lingual en la inferior (lengua).
        $this->assertSame('palatal', $ling[11]);  // superior → palatal
        $this->assertSame('palatal', $ling[16]);  // molar SUPERIOR también → palatal
        $this->assertSame('lingual', $ling[31]);  // inferior → lingual
        $this->assertSame('lingual', $ling[46]);  // molar INFERIOR → lingual
        $this->assertSame('palatal', $ling[55]);  // temporal superior → palatal
        $this->assertSame('lingual', $ling[85]);  // temporal inferior → lingual

        // LA TRAMPA: las dos caras se rigen por EJES DISTINTOS. La vestibular por la REGIÓN
        // (labial⟺is_anterior); la lingual por la ARCADA (palatal⟺maxillary). Un mapeo con un solo
        // criterio las equivoca. Se fija la equivalencia exacta contra las fuentes ya expuestas.
        foreach ($res->json('teeth') as $t) {
            $this->assertSame($t['is_anterior'] ? 'labial' : 'buccal', $t['vestibular_surface'],
                "La vestibular de {$t['fdi']} es labial ⟺ anterior");
            $this->assertSame($t['arch'] === 'maxillary' ? 'palatal' : 'lingual', $t['lingual_surface'],
                "La lingual de {$t['fdi']} es palatal ⟺ maxilar");
        }

        // Coherencia global: solo dos nombres por cara, ninguna pieza sin nombre; y el reparto respeta
        // región (vestibular) y arcada (lingual): 24 anteriores (12 permanentes + 12 temporales) → labial,
        // 26 piezas maxilares → palatal.
        $this->assertEqualsCanonicalizing(['labial', 'buccal'], $vest->unique()->values()->all());
        $this->assertEqualsCanonicalizing(['palatal', 'lingual'], $ling->unique()->values()->all());
        $this->assertSame(24, collect($res->json('teeth'))->where('vestibular_surface', 'labial')->count());
        $this->assertSame(26, collect($res->json('teeth'))->where('lingual_surface', 'palatal')->count());

        // Coherencia con las otras derivaciones de posición:
        //  · la HOMÓLOGA contralateral conserva arcada y región → conserva AMBOS nombres.
        //  · el ANTAGONISTA voltea la arcada conservando la posición → conserva la vestibular (misma
        //    región) pero VOLTEA la lingual (palatal↔lingual).
        foreach ($res->json('teeth') as $t) {
            $this->assertSame($t['vestibular_surface'], $vest[$t['contralateral']],
                "La homóloga de {$t['fdi']} conserva el nombre vestibular");
            $this->assertSame($t['lingual_surface'], $ling[$t['contralateral']],
                "La homóloga de {$t['fdi']} conserva el nombre lingual");
            $this->assertSame($t['vestibular_surface'], $vest[$t['antagonist']],
                "El antagonista de {$t['fdi']} conserva el nombre vestibular (misma región)");
            $this->assertNotSame($t['lingual_surface'], $ling[$t['antagonist']],
                "El antagonista de {$t['fdi']} voltea el nombre lingual (arcada opuesta)");
        }
    }

    public function test_expone_el_nombre_anatomico_de_la_pieza_derivado_del_fdi(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // El nombre anatómico específico de cada pieza sale de la fuente única del dominio
        // ({@see \App\Models\ToothEvent::toothName()}); la UI que rotule cada diente por su nombre lo
        // RECIBE, no re-implementa el ordinal por grupo en JS (misma razón que `tooth_group`/`sextant`).
        // Es más fino que `tooth_group`, que solo da la CLASE.
        $name = collect($res->json('teeth'))->pluck('tooth_name', 'fdi');

        // El ordinal se reinicia por grupo; los incisivos son central/lateral, no 1º/2º.
        $this->assertSame('central_incisor', $name[11]);
        $this->assertSame('lateral_incisor', $name[12]);
        $this->assertSame('canine', $name[13]);
        $this->assertSame('first_premolar', $name[14]);
        $this->assertSame('second_premolar', $name[15]);
        $this->assertSame('first_molar', $name[16]);   // posición 6 = PRIMER molar (no «sexto»)
        $this->assertSame('third_molar', $name[18]);

        // LA TRAMPA: en la dentición temporal las posiciones 4-5 son molares de leche, no premolares. La
        // MISMA clave first_molar/second_molar cubre ambas denticiones; `dentition` (ya expuesta) las separa.
        $this->assertSame('central_incisor', $name[51]);
        $this->assertSame('first_molar', $name[54]);   // 1er molar de leche
        $this->assertSame('second_molar', $name[55]);  // 2º molar de leche

        // INVARIANTE con lo ya expuesto: el prefijo de CLASE del nombre es SIEMPRE el `tooth_group` de la
        // pieza (no puede divergir, se deriva de él). Se sella contra TODAS las piezas de la rejilla.
        $nombreAGrupo = [
            'central_incisor' => 'incisor', 'lateral_incisor' => 'incisor', 'canine' => 'canine',
            'first_premolar' => 'premolar', 'second_premolar' => 'premolar',
            'first_molar' => 'molar', 'second_molar' => 'molar', 'third_molar' => 'molar',
        ];
        foreach ($res->json('teeth') as $t) {
            $this->assertArrayHasKey($t['tooth_name'], $nombreAGrupo, "nombre conocido para {$t['fdi']}");
            $this->assertSame(
                $t['tooth_group'],
                $nombreAGrupo[$t['tooth_name']],
                "El nombre de {$t['fdi']} tiene por prefijo de clase su tooth_group"
            );
        }

        // Ninguna pieza sin nombre; aparecen las 8 claves anatómicas y solo esas.
        $this->assertEqualsCanonicalizing(array_keys($nombreAGrupo), $name->unique()->values()->all());
    }

    public function test_cada_hemiarcada_de_la_rejilla_trae_sus_posiciones_completas_y_sin_huecos(): void
    {
        // La rejilla Vue (OdontogramChart) arma 4 hileras (maxilar/mandibular × permanente/temporal) y
        // las parte por `side`, ordenando por `position`. No re-deriva nada del FDI: si una hemiarcada
        // llegara con un hueco o una pieza repetida, la rejilla saldría desalineada sin error visible.
        $teeth = collect($this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth')->json('teeth'));

        $halves = $teeth->groupBy(fn ($t) => "{$t['arch']}|{$t['dentition']}|{$t['side']}");

        // 2 arcadas × 2 denticiones × 2 lados = 8 medias hileras; juntas cubren las 52 piezas una vez.
        $this->assertCount(8, $halves);
        $this->assertSame(52, $teeth->pluck('fdi')->unique()->count());

        foreach ($halves as $key => $half) {
            $expected = str_contains($key, '|permanent|') ? range(1, 8) : range(1, 5);
            $this->assertSame($expected, $half->pluck('position')->sort()->values()->all(), "Hemiarcada {$key} incompleta.");
            // Una hemiarcada es exactamente un cuadrante FDI.
            $this->assertCount(1, $half->pluck('quadrant')->unique(), "Hemiarcada {$key} mezcla cuadrantes.");
        }
    }

    public function test_no_incluye_piezas_temporales_inexistentes(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $fdis = collect($res->json('teeth'))->pluck('fdi');

        // Permanentes llegan hasta el tercer molar (18, 48); temporales solo hasta la 5ª posición.
        $this->assertTrue($fdis->contains(18));
        $this->assertTrue($fdis->contains(55));
        // 56-58 / 86-88 serían molares de leche inexistentes: assertValidFdi los rechaza → fuera del mapa.
        $this->assertFalse($fdis->contains(56));
        $this->assertFalse($fdis->contains(88));
    }

    public function test_las_superficies_permitidas_respetan_la_anatomia_de_la_pieza(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $teeth = collect($res->json('teeth'))->keyBy('fdi');

        // Incisivo central superior derecho (11): ANTERIOR → incisal sí, oclusal no.
        $anterior = $teeth->get(11);
        $this->assertTrue($anterior['is_anterior']);
        $this->assertContains(ToothSurface::INCISAL->value, $anterior['allowed_surfaces']);
        $this->assertNotContains(ToothSurface::OCLUSAL->value, $anterior['allowed_surfaces']);

        // Primer molar superior derecho (16): POSTERIOR → oclusal sí, incisal no.
        $posterior = $teeth->get(16);
        $this->assertFalse($posterior['is_anterior']);
        $this->assertContains(ToothSurface::OCLUSAL->value, $posterior['allowed_surfaces']);
        $this->assertNotContains(ToothSurface::INCISAL->value, $posterior['allowed_surfaces']);

        // Mesial/distal/vestibular/lingual aplican a cualquier pieza (anterior y posterior).
        foreach ([ToothSurface::MESIAL, ToothSurface::DISTAL, ToothSurface::VESTIBULAR, ToothSurface::LINGUAL] as $s) {
            $this->assertContains($s->value, $anterior['allowed_surfaces']);
            $this->assertContains($s->value, $posterior['allowed_surfaces']);
        }
    }

    public function test_expone_la_leyenda_de_estados_tipos_y_fases_derivada_de_los_enums(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk()
            ->assertJsonCount(count(ToothEventState::cases()), 'states')
            ->assertJsonCount(count(ToothEventType::cases()), 'types')
            ->assertJsonCount(count(TreatmentPhase::cases()), 'phases')
            ->assertJsonStructure([
                'states' => [['value', 'label', 'render_role', 'accepts_phase']],
                'types' => [['value', 'label', 'allowed_states']],
                'phases' => [['value', 'label', 'order']],
            ]);

        // El rol de render sale del enum (fuente única): planificado=todo, completado=done, existente=base.
        $roles = collect($res->json('states'))->pluck('render_role', 'value');
        $this->assertSame('todo', $roles[ToothEventState::PLANIFICADO->value]);
        $this->assertSame('done', $roles[ToothEventState::COMPLETADO->value]);
        $this->assertSame('base', $roles[ToothEventState::EXISTENTE->value]);
    }

    public function test_expone_los_estados_permitidos_por_tipo_derivados_del_enum(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // La UI ofrece por tipo solo los estados que el alta acepta (mismo patrón que allowed_surfaces
        // por pieza): la máquina de estados sale del enum del dominio, no re-implementada en JS.
        $allowed = collect($res->json('types'))->pluck('allowed_states', 'value');

        // CONDICIÓN es un hallazgo → solo EXISTENTE. La UI no ofrece "caries planificada", que el alta 422.
        $this->assertSame(
            [ToothEventState::EXISTENTE->value],
            $allowed[ToothEventType::CONDICION->value]
        );

        // PROCEDIMIENTO es un acto → PLANIFICADO o COMPLETADO, nunca EXISTENTE (un acto no es un hallazgo).
        $this->assertEqualsCanonicalizing(
            [ToothEventState::PLANIFICADO->value, ToothEventState::COMPLETADO->value],
            $allowed[ToothEventType::PROCEDIMIENTO->value]
        );
        $this->assertNotContains(
            ToothEventState::EXISTENTE->value,
            $allowed[ToothEventType::PROCEDIMIENTO->value]
        );
    }

    public function test_expone_que_solo_el_estado_planificado_admite_fase_clinica(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        $res->assertOk();

        // `accepts_phase` sale de la fuente única del enum ({@see ToothEventState::acceptsPhase()}):
        // la MISMA regla que el alta usa para rechazar (422) una fase sobre un estado que no la admite.
        // La UI muestra el selector de fase solo donde este flag es true; no lo re-implementa en JS.
        $accepts = collect($res->json('states'))->pluck('accepts_phase', 'value');

        // Solo el plan de tratamiento se secuencia por fase → solo PLANIFICADO la admite.
        $this->assertTrue($accepts[ToothEventState::PLANIFICADO->value]);
        // Un hallazgo EXISTENTE y un procedimiento COMPLETADO no se priorizan por fase.
        $this->assertFalse($accepts[ToothEventState::EXISTENTE->value]);
        $this->assertFalse($accepts[ToothEventState::COMPLETADO->value]);
    }

    public function test_las_fases_llegan_ordenadas_por_prioridad_de_ejecucion(): void
    {
        $res = $this->actingAs($this->user(UserRole::ADMIN))->getJson('/dental-catalog/teeth');

        // El orden del arreglo ES el orden del plan (urgencia→funcional→estética): la UI puede confiar
        // en él sin re-implementar TreatmentPhase::order() en JS.
        $orders = collect($res->json('phases'))->pluck('order');
        $this->assertSame([1, 2, 3], $orders->all());

        $values = collect($res->json('phases'))->pluck('value');
        $this->assertSame([
            TreatmentPhase::URGENCIA->value,
            TreatmentPhase::FUNCIONAL->value,
            TreatmentPhase::ESTETICA->value,
        ], $values->all());
    }

    public function test_rol_sin_escritura_clinica_no_ve_la_referencia(): void
    {
        // RECEPCIÓN no chartea: no necesita el mapa de piezas (mismo gate que la paleta del catálogo).
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->getJson('/dental-catalog/teeth')
            ->assertForbidden();
    }

    public function test_invitado_no_autenticado_es_rechazado(): void
    {
        // Ruta bajo el grupo 'auth': sin sesión el middleware redirige (302).
        $this->get('/dental-catalog/teeth')->assertRedirect();
    }
}
