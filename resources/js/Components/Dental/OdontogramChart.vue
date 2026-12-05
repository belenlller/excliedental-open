<script setup>
// Rejilla visual del odontograma por cuadrantes («SVG interactivo por cuadrantes»).
// Solo dibuja: el mapa de piezas (arcada, lado anatómico, dentición) llega de `GET /dental-catalog/teeth`
// y el vigente de `GET /patients/{id}/odontogram`. La UI no re-deriva cuadrante→arcada/lado ni la
// vigencia: agrupa por `arch`/`side` del servidor y pinta el `state_role` de cada evento.
// Se dibuja «en espejo»: el lado DERECHO del paciente queda a la izquierda del observador.
// El supernumerario no tiene casilla propia (va fuera de notación): se marca en su pieza vecina.
import { computed } from 'vue';

const props = defineProps({
  teeth: { type: Array, required: true },
  current: { type: Array, required: true },
  states: { type: Array, default: () => [] },
  selected: { type: Number, default: null },
});
const emit = defineEmits(['select']);

// Rol semántico → color de la marca de la casilla (white-label: el color es de la UI, no del dominio).
// Mismo mapeo que los Badges del panel: rojo = por hacer, azul = hecho, neutro = hallazgo existente.
const roleDot = { todo: 'bg-rose-500', done: 'bg-sky-500', base: 'bg-slate-400' };
const roleOrder = ['todo', 'done', 'base'];

// Por pieza nominal: roles presentes en su vigente y si tiene supernumerarios ligados.
const byTooth = computed(() => {
  const map = {};
  for (const e of props.current) {
    const fdi = e.is_supernumerary ? e.neighbor_tooth_fdi : e.tooth_fdi;
    const slot = (map[fdi] ??= { roles: new Set(), supernumerary: false });
    if (e.is_supernumerary) slot.supernumerary = true;
    else slot.roles.add(e.state_role);
  }
  return map;
});

// Hileras: maxilar permanente, maxilar temporal, mandibular temporal, mandibular permanente. En cada lado
// las piezas van de distal a línea media (derecho) y de línea media a distal (izquierdo).
const half = (arch, dentition, side) => {
  const list = props.teeth.filter((t) => t.arch === arch && t.dentition === dentition && t.side === side);
  return list.sort((a, b) => (side === 'right' ? b.position - a.position : a.position - b.position));
};
const rows = computed(() => [
  ['maxillary', 'permanent'],
  ['maxillary', 'temporary'],
  ['mandibular', 'temporary'],
  ['mandibular', 'permanent'],
].map(([arch, dentition]) => ({
  key: `${arch}-${dentition}`,
  right: half(arch, dentition, 'right'),
  left: half(arch, dentition, 'left'),
})));

const roles = (fdi) => roleOrder.filter((r) => byTooth.value[fdi]?.roles.has(r));

const toothTitle = (fdi) => {
  const slot = byTooth.value[fdi];
  const n = props.current.filter((e) => !e.is_supernumerary && e.tooth_fdi === fdi).length;
  return `Pieza ${fdi}` + (n ? ` · ${n} registro(s)` : '') + (slot?.supernumerary ? ' · supernumerario ligado' : '');
};
</script>

<template>
  <div class="overflow-x-auto">
    <div class="mx-auto w-max space-y-1.5">
      <div class="flex justify-between px-1 text-[11px] uppercase tracking-wide text-muted-foreground">
        <span>Derecho del paciente</span><span>Izquierdo del paciente</span>
      </div>
      <template v-for="(row, i) in rows" :key="row.key">
        <div v-if="i === 2" class="border-t border-dashed border-slate-300" />
        <div class="flex items-center">
          <template v-for="side in ['right', 'left']" :key="side">
            <div v-if="side === 'left'" class="h-9 border-l border-slate-300" />
            <div :class="['flex w-[22rem] gap-1', side === 'right' ? 'justify-end pr-2' : 'justify-start pl-2']">
              <button
                v-for="t in row[side]" :key="t.fdi" type="button"
                :title="toothTitle(t.fdi)" :aria-pressed="selected === t.fdi"
                :class="['relative flex flex-col items-center justify-center rounded-md border font-mono text-xs tabular-nums transition-colors',
                         t.dentition === 'temporary' ? 'h-9 w-9' : 'h-10 w-10',
                         selected === t.fdi ? 'border-teal-600 bg-teal-50 text-teal-800' : 'border-slate-200 bg-white hover:bg-slate-50']"
                @click="emit('select', selected === t.fdi ? null : t.fdi)"
              >
                {{ t.fdi }}
                <span class="mt-0.5 flex h-1.5 gap-0.5">
                  <span v-for="r in roles(t.fdi)" :key="r" :class="['h-1.5 w-1.5 rounded-full', roleDot[r]]" />
                </span>
                <span v-if="byTooth[t.fdi]?.supernumerary" class="absolute -right-1 -top-1 rounded bg-amber-100 px-0.5 text-[9px] leading-tight text-amber-800">S</span>
              </button>
            </div>
          </template>
        </div>
      </template>
      <!-- Leyenda: etiquetas y roles del servidor (`states[].render_role`), no texto fijo en la UI. -->
      <div class="flex flex-wrap items-center justify-center gap-4 pt-2 text-xs text-muted-foreground">
        <span v-for="s in states" :key="s.value" class="inline-flex items-center gap-1">
          <span :class="['h-2 w-2 rounded-full', roleDot[s.render_role] ?? 'bg-slate-400']" />{{ s.label }}
        </span>
        <span class="inline-flex items-center gap-1"><span class="rounded bg-amber-100 px-0.5 text-[9px] text-amber-800">S</span>Supernumerario ligado</span>
      </div>
    </div>
  </div>
</template>
