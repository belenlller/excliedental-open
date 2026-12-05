<script setup>
// Odontograma del paciente — rejilla por cuadrantes + vista de lectura + alta de eventos. Primer consumidor Vue de la API
// JSON ya existente: `GET /patients/{id}/odontogram` (vigente derivado del log append-only) y
// `GET /patients/{id}/odontogram/treatment-plan` (presupuesto recalculado server-side, por pieza y por
// fase). Aquí NO se calcula nada: montos, IVA, vigencia, etiquetas y el orden de las fases llegan del
// servidor; la UI solo mapea el rol semántico `state_role` a un tono (white-label: el
// color es de la UI, no del dominio).
import { ref, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Button } from '@/Components/ui/button';
import { AlertTriangle, Plus } from 'lucide-vue-next';
import OdontogramEntryForm from '@/Components/Dental/OdontogramEntryForm.vue';
import OdontogramChart from '@/Components/Dental/OdontogramChart.vue';

const props = defineProps({
  patientId: { type: Number, required: true },
});

const loading = ref(true);
const error = ref('');
const current = ref([]);
const plan = ref(null);
// Mapa de piezas (arcada/lado/dentición) para la rejilla. Su ruta exige escritura clínica (least
// privilege), así que solo se pide con `canChart`; sin él se queda la tabla, que no lo necesita.
const reference = ref(null);
// Pieza elegida en la rejilla: filtra la tabla del vigente y precarga el alta.
const selectedFdi = ref(null);

// El alta solo se ofrece con escritura clínica (flag de UX; la ruta la protege `can:escribir-nota-clinica`).
const canChart = computed(() => Boolean(usePage().props.auth?.can?.nota_clinica));
const showForm = ref(false);

const money = (v) => '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// Rol semántico → tono del Badge. Rojo = por hacer, azul = hecho, neutro = hallazgo existente.
const roleTone = { todo: 'rose', done: 'sky', base: 'neutral' };

// Etiqueta de la pieza: el supernumerario es una pieza distinta de la nominal (misma regla que
// ToothEvent::currentKey() en el servidor), así que se muestra con su vecina.
const toothLabel = (row) => (row.is_supernumerary ? `S${row.tooth_fdi}→${row.neighbor_tooth_fdi}` : String(row.tooth_fdi));

// El servidor ya entrega el vigente; solo se ordena para leerlo pieza por pieza (FDI).
const currentSorted = computed(() =>
  current.value.filter((e) => selectedFdi.value === null
    || (e.is_supernumerary ? e.neighbor_tooth_fdi : e.tooth_fdi) === selectedFdi.value).sort((a, b) => a.tooth_fdi - b.tooth_fdi
    || Number(a.is_supernumerary) - Number(b.is_supernumerary)
    || String(a.surface ?? '').localeCompare(String(b.surface ?? ''))),
);

const getJson = async (url) => {
  const res = await fetch(url, { headers: { Accept: 'application/json' } });
  if (!res.ok) throw new Error(String(res.status));
  return res.json();
};

const load = async () => {
  try {
    const [odontogram, treatmentPlan, teeth] = await Promise.all([
      getJson(`/patients/${props.patientId}/odontogram`),
      getJson(`/patients/${props.patientId}/odontogram/treatment-plan`),
      canChart.value && !reference.value ? getJson('/dental-catalog/teeth') : Promise.resolve(null),
    ]);
    current.value = odontogram.current ?? [];
    plan.value = treatmentPlan;
    if (teeth) reference.value = teeth;
  } catch (e) {
    error.value = e.message === '403'
      ? 'No tienes acceso al odontograma de este paciente.'
      : 'No se pudo cargar el odontograma.';
  } finally {
    loading.value = false;
  }
};

onMounted(load);

// Tras un alta se relee del servidor: el vigente y el presupuesto se derivan allá, no aquí.
const onSaved = () => { error.value = ''; load(); };

// Al elegir una pieza en la rejilla, quien chartea ve el alta ya abierta sobre esa pieza.
const onSelect = (fdi) => {
  selectedFdi.value = fdi;
  if (fdi !== null && canChart.value) showForm.value = true;
};
</script>

<template>
  <div class="space-y-6">
    <p v-if="loading" class="py-6 text-center text-xs text-muted-foreground">Cargando odontograma…</p>
    <p v-else-if="error" class="rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

    <template v-else>
      <div v-if="canChart && !showForm" class="flex justify-end">
        <Button size="sm" @click="showForm = true"><Plus class="mr-1 h-4 w-4" />Registrar hallazgo o procedimiento</Button>
      </div>
      <Card v-if="reference">
        <CardHeader><CardTitle>Odontograma</CardTitle></CardHeader>
        <CardContent>
          <OdontogramChart :teeth="reference.teeth" :states="reference.states" :current="current" :selected="selectedFdi" @select="onSelect" />
        </CardContent>
      </Card>

      <OdontogramEntryForm v-if="canChart && showForm" :patient-id="patientId" :tooth-fdi="selectedFdi" @saved="onSaved" @cancel="showForm = false" />

      <!-- Estado vigente por pieza/superficie -->
      <Card>
        <CardHeader>
          <CardTitle>Estado vigente {{ selectedFdi === null ? 'por pieza' : `· pieza ${selectedFdi}` }}</CardTitle>
          <Button v-if="selectedFdi !== null" size="sm" variant="secondary" @click="selectedFdi = null">Ver todas</Button>
        </CardHeader>
        <CardContent>
          <Table v-if="currentSorted.length">
            <TableHeader>
              <TableRow>
                <TableHead>Pieza</TableHead>
                <TableHead>Superficie</TableHead>
                <TableHead>Tipo</TableHead>
                <TableHead>Código</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead>Fase</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="e in currentSorted" :key="e.id">
                <TableCell class="font-mono tabular-nums">{{ toothLabel(e) }}</TableCell>
                <TableCell>{{ e.is_whole_tooth ? 'Pieza completa' : (e.surface_label ?? '—') }}</TableCell>
                <TableCell>{{ e.type_label }}</TableCell>
                <TableCell class="font-mono">{{ e.catalog_code }}<span v-if="e.cdt_code" class="text-muted-foreground"> · {{ e.cdt_code }}</span></TableCell>
                <TableCell><Badge :tone="roleTone[e.state_role] ?? 'neutral'">{{ e.state_label }}</Badge></TableCell>
                <TableCell>{{ e.phase_label ?? '—' }}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
          <p v-else class="py-6 text-center text-xs text-muted-foreground">{{ selectedFdi === null ? 'Sin registros en el odontograma.' : 'Sin registros en esta pieza.' }}</p>
        </CardContent>
      </Card>

      <!-- Presupuesto del plan de tratamiento por pieza -->
      <Card v-if="plan">
        <CardHeader><CardTitle>Presupuesto del plan por pieza</CardTitle></CardHeader>
        <CardContent class="space-y-3">
          <div
            v-if="plan.budget.non_quotable_count || plan.budget.discontinued_count"
            class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-700"
          >
            <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
            <span>
              <template v-if="plan.budget.non_quotable_count">{{ plan.budget.non_quotable_count }} procedimiento(s) sin tarifa (no suman al total). </template>
              <template v-if="plan.budget.discontinued_count">{{ plan.budget.discontinued_count }} procedimiento(s) descontinuado(s) en el catálogo: revísalos.</template>
            </span>
          </div>

          <Table v-if="plan.by_tooth.length">
            <TableHeader>
              <TableRow>
                <TableHead>Pieza</TableHead>
                <TableHead class="text-right">Partidas</TableHead>
                <TableHead class="text-right">Subtotal</TableHead>
                <TableHead class="text-right">IVA</TableHead>
                <TableHead class="text-right">Total</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="t in plan.by_tooth" :key="toothLabel(t)">
                <TableCell class="font-mono tabular-nums">{{ toothLabel(t) }}</TableCell>
                <TableCell class="text-right tabular-nums">{{ t.count }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(t.subtotal) }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(t.iva) }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(t.total) }}</TableCell>
              </TableRow>
              <TableRow class="font-semibold">
                <TableCell>Total del plan</TableCell>
                <TableCell class="text-right tabular-nums">{{ plan.lines.length }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(plan.budget.subtotal) }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(plan.budget.iva) }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(plan.budget.total) }}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
          <p v-else class="py-6 text-center text-xs text-muted-foreground">Sin procedimientos planificados.</p>
        </CardContent>
      </Card>

      <!-- Presupuesto del plan por fase, en el orden de ejecución que ya entrega el servidor -->
      <Card v-if="plan && plan.by_phase.length">
        <CardHeader><CardTitle>Presupuesto del plan por fase</CardTitle></CardHeader>
        <CardContent>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Fase</TableHead>
                <TableHead class="text-right">Partidas</TableHead>
                <TableHead class="text-right">Subtotal</TableHead>
                <TableHead class="text-right">IVA</TableHead>
                <TableHead class="text-right">Total</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="f in plan.by_phase" :key="f.phase ?? 'sin-fase'">
                <TableCell>
                  {{ f.phase_label ?? 'Sin fase asignada' }}
                  <span v-if="f.non_quotable_count || f.discontinued_count" class="ml-1 inline-flex items-center gap-1 text-xs text-amber-700">
                    <AlertTriangle class="h-3 w-3" />
                    <template v-if="f.non_quotable_count">{{ f.non_quotable_count }} sin tarifa</template>
                    <template v-if="f.non_quotable_count && f.discontinued_count"> · </template>
                    <template v-if="f.discontinued_count">{{ f.discontinued_count }} descontinuado(s)</template>
                  </span>
                </TableCell>
                <TableCell class="text-right tabular-nums">{{ f.count }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(f.subtotal) }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(f.iva) }}</TableCell>
                <TableCell class="text-right font-mono tabular-nums">{{ money(f.total) }}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </template>
  </div>
</template>
