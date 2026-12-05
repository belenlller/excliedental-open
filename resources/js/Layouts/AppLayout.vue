<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  LayoutDashboard, Calendar, ClipboardList, FileText, Users, FolderCog,
  Wallet, BarChart3, Warehouse, Megaphone, FileCheck2,
  ChevronLeft, ChevronRight, LogOut, PanelLeft, Activity, ReceiptText, BadgeDollarSign, Network, Settings, Calculator, Scissors, GraduationCap, FileSpreadsheet, ShieldCheck,
  Bell, MapPin, ChevronDown, Pin, Users2,
} from 'lucide-vue-next';
import { cn } from '@/lib/utils';

const page = usePage();
const rail = ref(false);

const user = computed(() => page.props.auth?.user);
const branches = computed(() => page.props.branches || page.props.catalogs?.branches || []);
const seesAllBranches = computed(() => page.props.auth?.sees_all_branches === true);
// Marca blanca (config/branding.php): nombre, giro y símbolo de la clínica. En modo demo sin marca
// (DEMO_HIDE_BRANDING) el servidor no manda imágenes.
const brand = computed(() => page.props.branding ?? { name: '' });
const selectedBranch = ref(user.value?.branch_id ?? null);

// Navegación — iconos Lucide con propósito.
// `can` = clave de permiso; si está presente, el ítem solo se muestra si el rol lo tiene.
// `feature` = feature flag de instalación (separación RIS/LIS); si está, el ítem se oculta
// cuando el flag correspondiente está apagado en Configuración del Sistema.
// `view` = llave del registro de vistas (control por usuario/rol, 3.ª capa). El resolver del
// backend (ViewAccess) ya incorpora el flag global y el permiso por rol; aquí solo se consume.
// `group` agrupa el menú en secciones del sidebar (rediseño: Principal/Gestión/Más).
const navItems = [
  { title: 'Inicio', icon: LayoutDashboard, path: '/dashboard', group: 'Principal' },
  { title: 'AgendaQX', icon: Scissors, path: '/agenda-qx', view: 'menu.agenda_qx', group: 'Principal' },
  { title: 'Lista de Trabajo', icon: ClipboardList, path: '/main', view: 'menu.worklist', group: 'Principal' },
  { title: 'Procedimientos', icon: FileText, path: '/interpretations', view: 'menu.interpretaciones', group: 'Principal' },
  { title: 'Pacientes', icon: Users, path: '/patients', view: 'menu.pacientes', group: 'Principal' },
  { title: 'Catálogos', icon: FolderCog, path: '/catalogs', view: 'menu.catalogos', group: 'Gestión' },
  { title: 'Finanzas', icon: Wallet, path: '/finances', view: 'menu.finanzas', group: 'Gestión' },
  { title: 'Corte de Caja', icon: Calculator, path: '/corte', view: 'menu.corte', group: 'Gestión' },
  { title: 'Facturación', icon: ReceiptText, path: '/facturas', view: 'menu.facturacion', group: 'Gestión' },
  { title: 'Cotizaciones', icon: FileSpreadsheet, path: '/cotizaciones', view: 'menu.cotizaciones', group: 'Gestión' },
  { title: 'Config. Facturación', icon: BadgeDollarSign, path: '/emisores', view: 'menu.config_facturacion', group: 'Gestión' },
  { title: 'Reportes', icon: BarChart3, path: '/reports', view: 'menu.reportes', group: 'Gestión' },
  { title: 'Inventarios', icon: Warehouse, path: '/inventory', view: 'menu.inventarios', group: 'Gestión' },
  { title: 'Marketing', icon: Megaphone, path: '/marketing', view: 'menu.marketing', group: 'Más' },
  { title: 'Doc. Legales', icon: FileCheck2, path: '/documentoslegales', view: 'menu.legales', group: 'Más' },
  { title: 'Derechos ARCO', icon: ShieldCheck, path: '/arco', view: 'menu.arco', group: 'Más' },
  { title: 'Créditos IA', icon: Activity, path: '/ai-credits', view: 'menu.creditos', group: 'Más' },
  { title: 'Configuración', icon: Settings, path: '/configuracion', group: 'Más' }, // siempre visible
];

// Filtra por permisos del backend. Sin `can` = visible para todo autenticado.
// `adminOnly` = solo rol ADMIN (1).
// `feature` = feature flag de instalación (separación RIS/LIS).
const perms = computed(() => page.props.auth?.can ?? {});
const settings = computed(() => page.props.settings ?? {});
// Visibilidad efectiva por usuario/rol (3.ª capa). Sin `view` = siempre visible (Inicio, Configuración).
const views = computed(() => page.props.auth?.views ?? {});
const visibleNavItems = computed(() => navItems.filter(
  (i) => !i.view || views.value[i.view] === true,
));
// Agrupa para el sidebar seccionado (Principal/Gestión/Más); oculta secciones vacías.
const navGroups = computed(() =>
  ['Principal', 'Gestión', 'Más']
    .map((title) => ({ title, items: visibleNavItems.value.filter((i) => i.group === title) }))
    .filter((g) => g.items.length),
);

const currentPath = computed(() => page.url.split('?')[0]);
const isActive = (path) =>
  path === '/dashboard' ? currentPath.value === '/dashboard' : currentPath.value.startsWith(path);

const currentNav = computed(() => navItems.find((i) => isActive(i.path)));
const currentTitle = computed(() => currentNav.value?.title ?? 'Panel');
const currentIcon = computed(() => currentNav.value?.icon ?? LayoutDashboard);

const userInitials = computed(() => {
  const n = user.value?.name?.trim() ?? '';
  const parts = n.split(/\s+/);
  return ((parts[0]?.[0] ?? 'U') + (parts[1]?.[0] ?? '')).toUpperCase();
});

const userBranchName = computed(() => {
  if (!user.value?.branch_id) return 'Corporativo';
  return branches.value.find((b) => b.id === user.value.branch_id)?.name ?? 'Unidad';
});

const navigate = (path) => router.get(path, {}, { preserveState: true, preserveScroll: true });
const logout = () => router.post('/logout');

// ── Motor de alertas (campana): alertas manuales entre usuarios + sistema ────
const alertsOpen = ref(false);
const newAlertOpen = ref(false);
const alerts = ref([]);
const alertsUnread = ref(0);
const alertsMeta = ref({ users: [], roles: [], severities: {} });
const alertForm = ref({ title: '', message: '', severity: 'info', target_user_id: null });
const alertSaving = ref(false);
const xsrf = () => decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');

const loadAlerts = async () => {
  try {
    const res = await fetch('/alerts', { headers: { Accept: 'application/json' } });
    if (!res.ok) return;
    const data = await res.json();
    alerts.value = data.alerts ?? [];
    alertsUnread.value = data.unread ?? 0;
    alertsMeta.value = { users: data.users ?? [], roles: data.roles ?? [], severities: data.severities ?? {} };
  } catch { /* silencioso: la campana no debe romper la app */ }
};
const toggleAlerts = () => {
  alertsOpen.value = !alertsOpen.value;
  if (alertsOpen.value) loadAlerts();
};
const postAlerts = (url, body) => fetch(url, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
  body: JSON.stringify(body),
});
const sendAlert = async () => {
  alertSaving.value = true;
  try {
    const res = await postAlerts('/alerts', alertForm.value);
    if (res.ok) {
      alertForm.value = { title: '', message: '', severity: 'info', target_user_id: null };
      newAlertOpen.value = false;
      await loadAlerts();
    }
  } finally { alertSaving.value = false; }
};
const markAlertRead = async (a) => {
  if (a.read) return;
  await postAlerts('/alerts/read', { alert_id: a.id });
  a.read = true;
  alertsUnread.value = Math.max(0, alertsUnread.value - 1);
};
const markAllAlertsRead = async () => {
  await postAlerts('/alerts/read', {});
  alerts.value.forEach((a) => { a.read = true; });
  alertsUnread.value = 0;
};
let alertsTimer = null;
onMounted(() => {
  loadAlerts();
  alertsTimer = setInterval(loadAlerts, 90000); // refresco del contador cada 90 s
});
onBeforeUnmount(() => clearInterval(alertsTimer));
const changeBranch = () =>
  router.get(currentPath.value, { branch_id: selectedBranch.value }, { preserveState: true, preserveScroll: true });

// ── Seguimientos Activos (pin): atajo global a los pacientes fijados del usuario ──
// Ícono FIJO en el header, en TODAS las pantallas (decisión de producto, 2026-07-12).
// Carga bajo demanda (mismo patrón que la campana); fail-silent para no tumbar el layout.
// Gate: solo staff con la pantalla Pacientes (el paciente-portal nunca ve esto).
const canSeePinned = computed(() => views.value['menu.pacientes'] === true);
const pinnedOpen = ref(false);
const pinned = ref([]);
const pinnedCount = ref(0);
const loadPinned = async () => {
  if (!canSeePinned.value) return;
  try {
    const res = await fetch('/pinned-patients', { headers: { Accept: 'application/json' } });
    if (!res.ok) return;
    const data = await res.json();
    pinned.value = data.patients ?? [];
    pinnedCount.value = data.count ?? 0;
  } catch { /* silencioso: el atajo nunca debe romper el layout */ }
};
const togglePinned = () => {
  pinnedOpen.value = !pinnedOpen.value;
  if (pinnedOpen.value) loadPinned();
};
const goToPinned = (p) => {
  pinnedOpen.value = false;
  router.get(`/patients/${p.patient_id}/expediente`);
};
// Nivel (resuelto en backend) → punto de color del tema.
const pinnedDot = (level) => ({
  critical: 'bg-rose-500',
  warning: 'bg-amber-500',
  success: 'bg-emerald-500',
  info: 'bg-sky-500',
}[level] || 'bg-sky-500');
onMounted(() => { if (canSeePinned.value) loadPinned(); });
</script>

<template>
  <div class="app-shell flex min-h-screen">
    <!-- Sidebar claro -->
    <aside
      :class="cn(
        'flex shrink-0 flex-col border-r border-border bg-card transition-[width] duration-150 ease-out',
        rail ? 'w-16' : 'w-64',
      )"
    >
      <!-- Marca de la clínica — símbolo (si está configurado) y nombre -->
      <div class="flex h-16 items-center gap-3 border-b border-border px-4">
        <img v-if="brand.symbol" :src="brand.symbol" :alt="brand.name"
          class="h-8 w-8 shrink-0 object-contain" />
        <div v-show="!rail" class="leading-none">
          <div class="font-display text-[17px] font-bold tracking-tight text-foreground">{{ brand.name }}</div>
          <div v-if="brand.tagline" class="mt-1 text-[8px] font-semibold uppercase tracking-[0.2em] text-muted-foreground">{{ brand.tagline }}</div>
        </div>
      </div>

      <!-- Navegación seccionada -->
      <nav class="flex-1 space-y-0.5 overflow-y-auto px-3 py-3">
        <template v-for="group in navGroups" :key="group.title">
          <div v-show="!rail" class="px-3 pb-1 pt-3 text-[10px] font-bold uppercase tracking-wider text-muted-foreground/70">
            {{ group.title }}
          </div>
          <button
            v-for="item in group.items"
            :key="item.path"
            type="button"
            @click="navigate(item.path)"
            :title="rail ? item.title : undefined"
            :class="cn(
              'relative flex w-full items-center gap-3 rounded-[10px] px-3 py-2.5 text-sm transition-colors duration-150 ease-out',
              'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
              isActive(item.path)
                ? 'bg-teal-50 font-semibold text-primary'
                : 'font-medium text-muted-foreground hover:bg-muted hover:text-foreground',
              rail && 'justify-center',
            )"
          >
            <span v-if="isActive(item.path)" class="absolute inset-y-1 left-0 w-[3px] rounded-r-full bg-primary"></span>
            <component :is="item.icon" :class="cn('h-[19px] w-[19px] shrink-0', isActive(item.path) ? 'text-primary' : 'text-slate-400')" />
            <span v-show="!rail" class="truncate">{{ item.title }}</span>
          </button>
        </template>
      </nav>

      <!-- Pie: pill de usuario (avatar + nombre + salir) -->
      <div v-if="user" class="border-t border-border p-3">
        <div class="flex items-center gap-3 rounded-xl bg-muted px-3 py-2.5" :class="{ 'justify-center': rail }">
          <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">
            {{ userInitials }}
          </div>
          <div v-show="!rail" class="min-w-0 flex-1">
            <div class="truncate text-sm font-semibold text-foreground" :title="user.name">{{ user.name }}</div>
            <div class="truncate text-[11px] text-muted-foreground">{{ user.role_label }}</div>
          </div>
          <button
            v-show="!rail"
            type="button"
            @click="logout"
            title="Cerrar sesión"
            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-rose-50 hover:text-rose-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-400"
          >
            <LogOut class="h-[18px] w-[18px]" />
          </button>
        </div>
      </div>
    </aside>

    <!-- Columna principal -->
    <div class="flex min-w-0 flex-1 flex-col">
      <!-- Topbar claro -->
      <header class="flex h-16 shrink-0 items-center gap-3 border-b border-border bg-card px-5">
        <button
          type="button"
          @click="rail = !rail"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        >
          <PanelLeft class="h-[18px] w-[18px]" />
        </button>
        <component :is="currentIcon" class="h-5 w-5 text-primary" />
        <h1 class="font-display text-lg font-bold tracking-tight text-foreground">{{ currentTitle }}</h1>

        <div class="ml-auto flex items-center gap-2.5">
          <!-- Pill de unidad: select para quien ve todas; estático para los demás -->
          <div class="flex h-9 items-center gap-2 rounded-full border border-border bg-card pl-3 pr-2 text-sm text-foreground">
            <MapPin class="h-4 w-4 text-primary" />
            <template v-if="seesAllBranches && branches.length">
              <select
                v-model="selectedBranch"
                @change="changeBranch"
                class="cursor-pointer appearance-none border-0 bg-transparent pr-4 text-sm font-medium text-foreground focus:outline-none"
              >
                <option :value="null">Todas las unidades</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
              <ChevronDown class="-ml-5 h-4 w-4 pointer-events-none text-muted-foreground" />
            </template>
            <span v-else class="text-sm font-medium">{{ userBranchName }}</span>
          </div>

          <!-- Seguimientos Activos: pin fijo del header (todas las pantallas) -->
          <div v-if="canSeePinned" class="relative">
            <button
              type="button"
              title="Seguimientos activos"
              class="relative flex h-9 w-9 items-center justify-center rounded-full border border-border text-muted-foreground transition-colors hover:bg-muted hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              :class="pinnedCount ? 'text-primary' : ''"
              @click="togglePinned"
            >
              <Pin class="h-[18px] w-[18px]" />
              <span v-if="pinnedCount" class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] font-semibold text-white">
                {{ pinnedCount > 9 ? '9+' : pinnedCount }}
              </span>
            </button>
            <div v-if="pinnedOpen" class="absolute right-0 z-40 mt-2 w-80 overflow-hidden rounded-xl border border-border bg-card shadow-lg">
              <div class="flex items-center justify-between border-b border-border px-4 py-2.5">
                <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                  <Pin class="h-4 w-4 text-primary" /> Seguimientos activos
                </h3>
                <button type="button" class="text-xs font-medium text-primary hover:underline" @click="navigate('/patients'); pinnedOpen = false">
                  Ver todos
                </button>
              </div>
              <div class="max-h-96 overflow-y-auto">
                <button v-for="p in pinned" :key="p.id" type="button"
                  class="flex w-full items-center gap-2.5 border-b border-border/60 px-4 py-2.5 text-left transition-colors hover:bg-muted/40"
                  @click="goToPinned(p)">
                  <span class="mt-0.5 h-2 w-2 shrink-0 rounded-full" :class="pinnedDot(p.level)"></span>
                  <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-medium text-foreground">{{ p.name }}</span>
                    <span v-if="p.reason" class="block truncate text-xs text-muted-foreground">{{ p.reason }}</span>
                  </span>
                  <span class="shrink-0 rounded-full bg-muted px-2 py-0.5 text-[10px] font-semibold text-muted-foreground">{{ p.status }}</span>
                </button>
                <div v-if="!pinned.length" class="flex flex-col items-center gap-1 px-4 py-8 text-center">
                  <Users2 class="h-6 w-6 text-muted-foreground/50" />
                  <p class="text-xs text-muted-foreground">Sin pacientes fijados.</p>
                  <p class="text-[11px] text-muted-foreground/70">Fíjalos desde su expediente.</p>
                </div>
              </div>
            </div>
          </div>

          <!-- Campana: motor de alertas (manuales entre usuarios + sistema) -->
          <div class="relative">
            <button
              type="button"
              class="relative flex h-9 w-9 items-center justify-center rounded-full border border-border text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              @click="toggleAlerts"
            >
              <Bell class="h-[18px] w-[18px]" />
              <span v-if="alertsUnread" class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-semibold text-white">
                {{ alertsUnread > 9 ? '9+' : alertsUnread }}
              </span>
            </button>
            <div v-if="alertsOpen" class="absolute right-0 z-40 mt-2 w-96 overflow-hidden rounded-xl border border-border bg-card shadow-lg">
              <div class="flex items-center justify-between border-b border-border px-4 py-2.5">
                <h3 class="text-sm font-semibold text-foreground">Alertas</h3>
                <div class="flex items-center gap-3">
                  <button v-if="alertsUnread" type="button" class="text-xs font-medium text-primary hover:underline" @click="markAllAlertsRead">Marcar todas leídas</button>
                  <button type="button" class="text-xs font-medium text-primary hover:underline" @click="newAlertOpen = !newAlertOpen">
                    {{ newAlertOpen ? 'Cancelar' : '+ Nueva alerta' }}
                  </button>
                </div>
              </div>

              <!-- Crear alerta manual -->
              <div v-if="newAlertOpen" class="space-y-2 border-b border-border bg-muted/20 px-4 py-3">
                <input v-model="alertForm.title" placeholder="Título de la alerta"
                  class="w-full rounded-md border border-border bg-card px-2.5 py-1.5 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
                <textarea v-model="alertForm.message" rows="2" placeholder="Mensaje (opcional)"
                  class="w-full rounded-md border border-border bg-card px-2.5 py-1.5 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"></textarea>
                <div class="flex gap-2">
                  <select v-model="alertForm.severity" class="flex-1 rounded-md border border-border bg-card px-2 py-1.5 text-xs text-foreground">
                    <option v-for="(label, val) in alertsMeta.severities" :key="val" :value="val">{{ label }}</option>
                  </select>
                  <select v-model="alertForm.target_user_id" class="flex-1 rounded-md border border-border bg-card px-2 py-1.5 text-xs text-foreground">
                    <option :value="null">Para: todos</option>
                    <option v-for="u in alertsMeta.users" :key="u.id" :value="u.id">{{ u.name }}</option>
                  </select>
                </div>
                <button type="button" :disabled="!alertForm.title || alertSaving"
                  class="w-full rounded-md bg-primary px-3 py-1.5 text-sm font-medium text-white transition-opacity disabled:opacity-50"
                  @click="sendAlert">Enviar alerta</button>
              </div>

              <!-- Lista -->
              <div class="max-h-96 overflow-y-auto">
                <button v-for="a in alerts" :key="a.id" type="button"
                  class="flex w-full items-start gap-2.5 border-b border-border/60 px-4 py-2.5 text-left transition-colors hover:bg-muted/40"
                  :class="a.read ? 'opacity-60' : ''"
                  @click="markAlertRead(a)">
                  <span class="mt-1 h-2 w-2 shrink-0 rounded-full"
                    :class="a.severity === 'critical' ? 'bg-rose-500' : (a.severity === 'warning' ? 'bg-amber-500' : 'bg-sky-500')"></span>
                  <span class="min-w-0">
                    <span class="block truncate text-sm font-medium text-foreground">{{ a.title }}</span>
                    <span v-if="a.message" class="block text-xs text-muted-foreground">{{ a.message }}</span>
                    <span class="block text-[10px] text-muted-foreground">{{ a.creator ?? 'Sistema' }} · {{ new Date(a.created_at).toLocaleString('es-MX', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) }}</span>
                  </span>
                </button>
                <p v-if="!alerts.length" class="px-4 py-6 text-center text-xs text-muted-foreground">Sin alertas.</p>
              </div>
            </div>
          </div>

          <!-- Bloque de usuario -->
          <div class="flex items-center gap-2.5 pl-1">
            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">
              {{ userInitials }}
            </div>
            <div class="hidden leading-tight md:block">
              <div class="text-sm font-semibold text-foreground">{{ user?.name }}</div>
              <div class="text-[11px] text-muted-foreground">{{ user?.role_label }} · {{ userBranchName }}</div>
            </div>
          </div>
        </div>
      </header>

      <!-- Contenido -->
      <main class="flex-1 overflow-y-auto bg-background p-6">
        <slot />
      </main>
    </div>
  </div>
</template>
