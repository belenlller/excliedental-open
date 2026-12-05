<script setup>
import { cn } from '@/lib/utils';
import { ChevronDown } from 'lucide-vue-next';

// Select nativo estilizado. Nativo = 100% operable con teclado
// (flechas, escritura, Enter), sin dependencias extra. Foco con ring teal.
const props = defineProps({
  modelValue: { type: [String, Number, Boolean, null], default: null },
  class: { type: null, default: '' },
});
defineEmits(['update:modelValue']);
</script>

<template>
  <div class="relative">
    <select
      :value="modelValue"
      @change="$emit('update:modelValue', $event.target.value)"
      :class="cn(
        'h-9 w-full appearance-none rounded-md border border-input bg-card pl-3 pr-9 text-sm text-foreground',
        'transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
        'disabled:cursor-not-allowed disabled:opacity-50',
        props.class,
      )"
    >
      <slot />
    </select>
    <ChevronDown class="pointer-events-none absolute right-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
  </div>
</template>
