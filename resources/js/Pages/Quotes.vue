<script setup>
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import { FileSpreadsheet, Plus, Trash2, Printer, Save } from 'lucide-vue-next';

const props = defineProps({
  quotes: { type: Array, default: () => [] },
  statuses: { type: Object, default: () => ({}) },
});

const IVA = 0.16;
const modal = ref(false);
const saving = ref(false);
const blankForm = () => ({ client_name: '', valid_until: '', notes: '', items: [{ description: '', quantity: 1, unit_price: 0 }] });
const form = ref(blankForm());

const money = (v) => '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const subtotal = computed(() => form.value.items.reduce((s, i) => s + (Number(i.quantity) || 0) * (Number(i.unit_price) || 0), 0));
const tax = computed(() => subtotal.value * IVA);
const total = computed(() => subtotal.value + tax.value);

const statusTone = (s) => ({
  borrador: 'bg-muted text-muted-foreground',
  enviada: 'bg-sky-100 text-sky-700',
  aceptada: 'bg-emerald-100 text-emerald-700',
  rechazada: 'bg-rose-100 text-rose-700',
  vencida: 'bg-amber-100 text-amber-700',
}[s] || 'bg-muted text-muted-foreground');

const openModal = () => { form.value = blankForm(); modal.value = true; };
const addItem = () => form.value.items.push({ description: '', quantity: 1, unit_price: 0 });
const removeItem = (i) => { if (form.value.items.length > 1) form.value.items.splice(i, 1); };
const canSave = computed(() => form.value.client_name.trim() && form.value.items.every((i) => i.description.trim()));

const save = () => {
  if (!canSave.value) return;
  saving.value = true;
  router.post('/cotizaciones', form.value, {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; },
    onFinish: () => { saving.value = false; },
  });
};
const changeStatus = (q, status) => router.post(`/cotizaciones/${q.id}/status`, { status }, { preserveScroll: true });
const del = (q) => { if (confirm('¿Eliminar esta cotización?')) router.delete(`/cotizaciones/${q.id}`, { preserveScroll: true }); };
const printQuote = (q) => window.open(`/cotizaciones/${q.id}/print`, '_blank');
</script>

<template>
  <AppLayout>
    <div class="space-y-5 p-4 sm:p-6">
      <div class="flex items-center justify-between">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground"><FileSpreadsheet class="h-5 w-5 text-primary" /> Cotizaciones</h1>
          <p class="text-sm text-muted-foreground">Presupuestos para pacientes y prospectos. IVA 16% calculado en el servidor.</p>
        </div>
        <Button variant="primary" @click="openModal"><Plus class="h-4 w-4" /> Nueva cotización</Button>
      </div>

      <Card>
        <CardContent class="p-0">
          <table class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                <th class="px-4 py-2">Folio</th><th class="px-4 py-2">Cliente</th><th class="px-4 py-2">Fecha</th>
                <th class="px-4 py-2">Vigencia</th><th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2">Estatus</th><th class="px-4 py-2 text-right">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="q in quotes" :key="q.id" class="border-b border-border/60 hover:bg-muted/40">
                <td class="px-4 py-2 font-mono tabular-nums">#{{ q.id }}</td>
                <td class="px-4 py-2 text-foreground">{{ q.client_name }}<span class="ml-1 text-xs text-muted-foreground">· {{ q.items_count }} concepto(s)</span></td>
                <td class="px-4 py-2 tabular-nums text-muted-foreground">{{ q.created_at }}</td>
                <td class="px-4 py-2 tabular-nums text-muted-foreground">{{ q.valid_until || '—' }}</td>
                <td class="px-4 py-2 text-right font-medium tabular-nums">{{ money(q.total) }}</td>
                <td class="px-4 py-2">
                  <select :value="q.status" @change="changeStatus(q, $event.target.value)"
                    class="rounded-md border-0 px-2 py-1 text-xs font-medium focus:ring-1 focus:ring-ring" :class="statusTone(q.status)">
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                  </select>
                </td>
                <td class="px-4 py-2">
                  <div class="flex items-center justify-end gap-1">
                    <Button variant="ghost" size="icon" class="h-8 w-8" title="Imprimir" @click="printQuote(q)"><Printer class="h-4 w-4" /></Button>
                    <Button variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar" @click="del(q)"><Trash2 class="h-4 w-4" /></Button>
                  </div>
                </td>
              </tr>
              <tr v-if="!quotes.length"><td colspan="7" class="px-4 py-8 text-center text-sm text-muted-foreground">Sin cotizaciones. Crea la primera.</td></tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>

    <Dialog v-model:open="modal" variant="modal" title="Nueva cotización" content-class="max-w-2xl">
      <template #default>
        <div class="flex max-h-[80vh] flex-col">
          <div class="border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Nueva cotización</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-4">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div class="space-y-1.5"><Label>Cliente / paciente *</Label><Input v-model="form.client_name" placeholder="Nombre del paciente o prospecto" /></div>
              <div class="space-y-1.5"><Label>Vigencia</Label><Input v-model="form.valid_until" type="date" /></div>
            </div>

            <div>
              <div class="mb-2 flex items-center justify-between">
                <Label>Conceptos</Label>
                <Button variant="secondary" size="sm" @click="addItem"><Plus class="h-3.5 w-3.5" /> Agregar</Button>
              </div>
              <div class="space-y-2">
                <div v-for="(it, i) in form.items" :key="i" class="grid grid-cols-12 gap-2">
                  <Input v-model="it.description" placeholder="Concepto / servicio" class="col-span-6" />
                  <Input v-model.number="it.quantity" type="number" min="0.01" step="0.01" placeholder="Cant." class="col-span-2" />
                  <Input v-model.number="it.unit_price" type="number" min="0" step="0.01" placeholder="P. unit." class="col-span-3" />
                  <Button variant="ghost" size="icon" class="col-span-1 h-9 w-9 text-destructive" @click="removeItem(i)"><Trash2 class="h-4 w-4" /></Button>
                </div>
              </div>
            </div>

            <div class="space-y-1.5"><Label>Notas (opcional)</Label><Input v-model="form.notes" placeholder="Condiciones, observaciones…" /></div>

            <div class="rounded-lg border border-border bg-muted/40 p-3 text-sm">
              <div class="flex justify-between"><span class="text-muted-foreground">Subtotal</span><span class="tabular-nums">{{ money(subtotal) }}</span></div>
              <div class="flex justify-between"><span class="text-muted-foreground">IVA (16%)</span><span class="tabular-nums">{{ money(tax) }}</span></div>
              <div class="mt-1 flex justify-between border-t border-border pt-1 font-semibold"><span>Total</span><span class="tabular-nums text-primary">{{ money(total) }}</span></div>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="modal = false">Cancelar</Button>
            <Button variant="primary" :disabled="!canSave || saving" @click="save"><Save class="h-4 w-4" /> {{ saving ? 'Guardando…' : 'Guardar cotización' }}</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>
