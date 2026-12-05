<template>
  <!-- Panel de marca (izquierda, solo desktop): navy sobre AQUA, con el patrón de la clínica
       de fondo si la instalación lo configura. Marca blanca: todo sale de config/branding.php. -->
  <div class="relative hidden lg:flex flex-col justify-between overflow-hidden bg-teal-300 p-14 text-[#16213b]">
    <!-- Patrón de marca (opcional), sutil -->
    <div
      v-if="brand.pattern"
      class="pointer-events-none absolute inset-0 bg-cover bg-center opacity-[0.18] mix-blend-multiply"
      :style="{ backgroundImage: `url('${brand.pattern}')` }"
    ></div>
    <!-- Velo aqua para calmar el patrón y asegurar contraste -->
    <div class="pointer-events-none absolute inset-0 bg-gradient-to-br from-teal-300/40 via-teal-300/10 to-teal-200/50"></div>

    <!-- Logotipo grande o, sin logotipo, el nombre de la clínica -->
    <div class="relative">
      <img v-if="brand.logo" :src="brand.logo" :alt="brand.name"
        class="h-32 w-auto object-contain" />
      <div v-else class="flex h-32 flex-col justify-center">
        <div class="font-display text-3xl font-bold tracking-tight">{{ brand.name }}</div>
        <div v-if="brand.tagline" class="mt-1 text-xs font-semibold uppercase tracking-[0.2em] text-[#16213b]/70">{{ brand.tagline }}</div>
      </div>
    </div>

    <!-- Promesa de marca -->
    <div class="relative max-w-md">
      <h2 class="font-display text-[2.6rem] font-bold leading-[1.1] tracking-tight">
        Excelencia médica con calidez humana.
      </h2>
      <p class="mt-5 text-[15px] leading-relaxed text-[#16213b]/75">
        Agenda, expediente clínico, odontograma y cobro — en un solo lugar, rápido y ordenado.
      </p>
      <ul class="mt-9 space-y-3.5 text-[15px] font-medium">
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#16213b]">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Odontograma y plan de tratamiento por pieza
        </li>
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#16213b]">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Expediente clínico y notas
        </li>
        <li class="flex items-center gap-3">
          <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#16213b]">
            <Check class="h-3.5 w-3.5 text-teal-300" />
          </span>
          Cobro, caja y facturación CFDI
        </li>
      </ul>
    </div>

    <p class="relative text-xs font-medium text-[#16213b]/60">© {{ brand.name }}</p>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Check } from 'lucide-vue-next';

const page = usePage();
// Marca blanca desde la prop compartida de Inertia (config/branding.php, App\Support\Branding).
const brand = computed(() => page.props.branding ?? { name: '' });
</script>
