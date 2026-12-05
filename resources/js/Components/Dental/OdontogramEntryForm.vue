<script setup>
// Alta de un evento del odontograma — pieza nominal o supernumeraria. Consume la paleta
// `GET /dental-catalog` y la referencia `GET /dental-catalog/teeth`, y escribe en
// `POST /patients/{id}/odontogram/events`. Las opciones que ofrece (superficies por pieza, estados por
// tipo, fase solo en estados que la aceptan) llegan del servidor: la UI no re-implementa la máquina de
// estados ni la anatomía. La validación real es la del alta (422); aquí solo se muestran sus errores.
// Un supernumerario va fuera de notación (código libre 1-99) y se liga a una pieza VECINA nominal, de
// la que hereda la anatomía: sus superficies son las de la vecina (misma regla que el alta).
import { ref, computed, watch, onMounted, nextTick } from 'vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';

const props = defineProps({
  patientId: { type: Number, required: true },
  // Pieza nominal elegida en la rejilla (OdontogramChart): precarga el selector de pieza.
  toothFdi: { type: Number, default: null },
});
const emit = defineEmits(['saved', 'cancel']);

const loading = ref(true);
const loadError = ref('');
const catalog = ref([]);
const reference = ref(null);

const emptyForm = (keep = {}) => ({
  kind: 'nominal', tooth_fdi: '', neighbor_tooth_fdi: '',
  catalog_code: '', surface: '', state: '', phase: '', notes: '', ...keep,
});
const form = ref(emptyForm());
const errors = ref({});
const saving = ref(false);

const item = computed(() => catalog.value.find((i) => i.code === form.value.catalog_code) ?? null);
// Pieza nominal que fija la anatomía: la propia o, en un supernumerario, su vecina.
const isSuper = computed(() => form.value.kind === 'supernumerary');
const anatomyFdi = computed(() => (isSuper.value ? form.value.neighbor_tooth_fdi : form.value.tooth_fdi));
const tooth = computed(() => reference.value?.teeth.find((t) => String(t.fdi) === String(anatomyFdi.value)) ?? null);

const permanentTeeth = computed(() => reference.value?.teeth.filter((t) => t.dentition === 'permanent') ?? []);
const temporaryTeeth = computed(() => reference.value?.teeth.filter((t) => t.dentition === 'temporary') ?? []);

// Superficies que el alta acepta para la pieza elegida; un ítem de pieza completa no lleva superficie.
const surfaceOptions = computed(() => {
  if (!reference.value || !tooth.value || item.value?.is_whole_tooth) return [];
  return reference.value.surfaces.filter((s) => tooth.value.allowed_surfaces.includes(s.value));
});

// Estados que el alta acepta para la naturaleza (tipo) del ítem elegido.
const stateOptions = computed(() => {
  if (!reference.value || !item.value) return [];
  const allowed = reference.value.types.find((t) => t.value === item.value.type)?.allowed_states ?? [];
  return reference.value.states.filter((s) => allowed.includes(s.value));
});

const acceptsPhase = computed(() => reference.value?.states.find((s) => s.value === form.value.state)?.accepts_phase ?? false);

// Al cambiar de ítem se propone su estado natural; se limpian las opciones que dejaron de aplicar.
watch(() => form.value.catalog_code, () => {
  form.value.state = item.value?.default_state ?? '';
  if (item.value?.is_whole_tooth) form.value.surface = '';
});
watch(surfaceOptions, (opts) => {
  if (form.value.surface && !opts.some((s) => s.value === form.value.surface)) form.value.surface = '';
});
watch(acceptsPhase, (ok) => { if (!ok) form.value.phase = ''; });
watch(() => form.value.kind, () => { form.value.tooth_fdi = ''; form.value.neighbor_tooth_fdi = ''; });

// La rejilla solo tiene casillas nominales: elegir una pasa el alta a nominal sobre esa pieza. Se espera
// al watcher de `kind` (que limpia las piezas) antes de fijarla.
const applyToothFdi = async (fdi) => {
  if (fdi === null) return;
  if (form.value.kind !== 'nominal') {
    form.value.kind = 'nominal';
    await nextTick();
  }
  form.value.tooth_fdi = String(fdi);
};
watch(() => props.toothFdi, applyToothFdi, { immediate: true });

const getJson = async (url) => {
  const res = await fetch(url, { headers: { Accept: 'application/json' } });
  if (!res.ok) throw new Error(String(res.status));
  return res.json();
};

onMounted(async () => {
  try {
    const [cat, ref_] = await Promise.all([getJson('/dental-catalog'), getJson('/dental-catalog/teeth')]);
    catalog.value = cat.items ?? [];
    reference.value = ref_;
  } catch {
    loadError.value = 'No se pudo cargar el catálogo dental.';
  } finally {
    loading.value = false;
  }
});

const submit = async () => {
  if (!item.value) return;
  saving.value = true;
  errors.value = {};
  try {
    const res = await fetch(`/patients/${props.patientId}/odontogram/events`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
      },
      // El tipo se toma del ítem del catálogo (el alta rechaza uno que no le corresponda); el CDT,
      // el precio y la naturaleza de pieza completa los sella el servidor, no se envían.
      body: JSON.stringify({
        tooth_fdi: Number(form.value.tooth_fdi),
        is_supernumerary: isSuper.value,
        neighbor_tooth_fdi: isSuper.value ? Number(form.value.neighbor_tooth_fdi) : null,
        catalog_code: item.value.code,
        type: item.value.type,
        surface: form.value.surface || null,
        state: form.value.state,
        phase: form.value.phase || null,
        notes: form.value.notes.trim() || null,
      }),
    });
    if (res.status === 201) {
      const { kind, tooth_fdi, neighbor_tooth_fdi } = form.value;
      form.value = emptyForm({ kind, tooth_fdi, neighbor_tooth_fdi });
      emit('saved');
      return;
    }
    if (res.status === 422) {
      errors.value = (await res.json()).errors ?? {};
      return;
    }
    errors.value = { _: [res.status === 403 ? 'No tienes permiso para registrar en el odontograma.' : 'No se pudo guardar.'] };
  } catch {
    errors.value = { _: ['No se pudo guardar.'] };
  } finally {
    saving.value = false;
  }
};

const canSubmit = computed(() => !saving.value && form.value.tooth_fdi && item.value && form.value.state
  && (!isSuper.value || form.value.neighbor_tooth_fdi));
const err = (k) => errors.value[k]?.[0] ?? '';
</script>

<template>
  <Card>
    <CardHeader><CardTitle>Registrar en el odontograma</CardTitle></CardHeader>
    <CardContent>
      <p v-if="loading" class="py-4 text-center text-xs text-muted-foreground">Cargando catálogo…</p>
      <p v-else-if="loadError" class="rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ loadError }}</p>

      <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <div class="space-y-1.5">
          <Label for="oe-kind">Tipo de pieza</Label>
          <Select id="oe-kind" v-model="form.kind">
            <option value="nominal">Nominal (FDI)</option>
            <option value="supernumerary">Supernumeraria</option>
          </Select>
          <p v-if="err('is_supernumerary')" class="text-xs text-rose-700">{{ err('is_supernumerary') }}</p>
        </div>

        <div v-if="!isSuper" class="space-y-1.5">
          <Label for="oe-tooth">Pieza (FDI)</Label>
          <Select id="oe-tooth" v-model="form.tooth_fdi">
            <option value="" disabled>Selecciona una pieza</option>
            <optgroup label="Permanentes">
              <option v-for="t in permanentTeeth" :key="t.fdi" :value="String(t.fdi)">{{ t.fdi }}</option>
            </optgroup>
            <optgroup label="Temporales">
              <option v-for="t in temporaryTeeth" :key="t.fdi" :value="String(t.fdi)">{{ t.fdi }}</option>
            </optgroup>
          </Select>
          <p v-if="err('tooth_fdi')" class="text-xs text-rose-700">{{ err('tooth_fdi') }}</p>
        </div>

        <template v-else>
          <div class="space-y-1.5">
            <Label for="oe-super">Número del supernumerario</Label>
            <Input id="oe-super" v-model="form.tooth_fdi" type="number" min="1" max="99" placeholder="1–99" />
            <p v-if="err('tooth_fdi')" class="text-xs text-rose-700">{{ err('tooth_fdi') }}</p>
          </div>
          <div class="space-y-1.5">
            <Label for="oe-neighbor">Pieza vecina (FDI)</Label>
            <Select id="oe-neighbor" v-model="form.neighbor_tooth_fdi">
              <option value="" disabled>Selecciona la vecina</option>
              <optgroup label="Permanentes">
                <option v-for="t in permanentTeeth" :key="t.fdi" :value="String(t.fdi)">{{ t.fdi }}</option>
              </optgroup>
              <optgroup label="Temporales">
                <option v-for="t in temporaryTeeth" :key="t.fdi" :value="String(t.fdi)">{{ t.fdi }}</option>
              </optgroup>
            </Select>
            <p v-if="err('neighbor_tooth_fdi')" class="text-xs text-rose-700">{{ err('neighbor_tooth_fdi') }}</p>
          </div>
        </template>

        <div class="space-y-1.5">
          <Label for="oe-item">Condición o procedimiento</Label>
          <Select id="oe-item" v-model="form.catalog_code">
            <option value="" disabled>Selecciona del catálogo</option>
            <option v-for="i in catalog" :key="i.code" :value="i.code">{{ i.name }} · {{ i.type_label }}</option>
          </Select>
          <p v-if="err('catalog_code') || err('type')" class="text-xs text-rose-700">{{ err('catalog_code') || err('type') }}</p>
        </div>

        <div class="space-y-1.5">
          <Label for="oe-surface">Superficie</Label>
          <Select id="oe-surface" v-model="form.surface" :disabled="!surfaceOptions.length">
            <option value="">{{ item?.is_whole_tooth ? 'Pieza completa' : 'Sin superficie' }}</option>
            <option v-for="s in surfaceOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
          </Select>
          <p v-if="err('surface')" class="text-xs text-rose-700">{{ err('surface') }}</p>
        </div>

        <div class="space-y-1.5">
          <Label for="oe-state">Estado</Label>
          <Select id="oe-state" v-model="form.state" :disabled="!stateOptions.length">
            <option value="" disabled>—</option>
            <option v-for="s in stateOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
          </Select>
          <p v-if="err('state')" class="text-xs text-rose-700">{{ err('state') }}</p>
        </div>

        <div v-if="acceptsPhase" class="space-y-1.5">
          <Label for="oe-phase">Fase del plan</Label>
          <Select id="oe-phase" v-model="form.phase">
            <option value="">Sin fase asignada</option>
            <option v-for="p in reference.phases" :key="p.value" :value="p.value">{{ p.label }}</option>
          </Select>
          <p v-if="err('phase')" class="text-xs text-rose-700">{{ err('phase') }}</p>
        </div>

        <div class="space-y-1.5 sm:col-span-2">
          <Label for="oe-notes">Notas</Label>
          <Textarea id="oe-notes" v-model="form.notes" rows="2" maxlength="2000" />
          <p v-if="err('notes')" class="text-xs text-rose-700">{{ err('notes') }}</p>
        </div>

        <p v-if="err('_')" class="text-sm text-rose-700 sm:col-span-2">{{ err('_') }}</p>

        <div class="flex justify-end gap-2 sm:col-span-2">
          <Button type="button" variant="secondary" @click="emit('cancel')">Cancelar</Button>
          <Button type="submit" :disabled="!canSubmit">{{ saving ? 'Guardando…' : 'Registrar' }}</Button>
        </div>
      </form>
    </CardContent>
  </Card>
</template>
