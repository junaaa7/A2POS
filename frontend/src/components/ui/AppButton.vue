<script setup lang="ts">
import { computed } from 'vue';
import { Loader2 } from 'lucide-vue-next';

const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'success';
    size?: 'sm' | 'md' | 'lg' | 'touch';
    type?: 'button' | 'submit' | 'reset';
    loading?: boolean;
    disabled?: boolean;
    block?: boolean;
  }>(),
  {
    variant: 'primary',
    size: 'md',
    type: 'button',
    loading: false,
    disabled: false,
    block: false,
  }
);

const variantClasses = computed(() => {
  switch (props.variant) {
    case 'primary':
      return 'bg-indigo-600 hover:bg-indigo-700 text-white border border-indigo-600 shadow-xs';
    case 'secondary':
      return 'bg-white hover:bg-slate-50 text-slate-700 border border-slate-200/90 shadow-2xs';
    case 'ghost':
      return 'bg-transparent hover:bg-slate-100 text-slate-600 border border-transparent';
    case 'danger':
      return 'bg-red-600 hover:bg-red-700 text-white border border-red-600 shadow-xs';
    case 'success':
      return 'bg-green-600 hover:bg-green-700 text-white border border-green-600 shadow-xs';
  }
});

const sizeClasses = computed(() => {
  switch (props.size) {
    case 'sm':
      return 'h-8 px-3 text-xs gap-1.5 rounded-lg';
    case 'md':
      return 'h-10 px-4 text-sm gap-2 rounded-xl';
    case 'lg':
      return 'h-12 px-5 text-sm gap-2 rounded-xl';
    case 'touch':
      return 'min-h-[44px] px-4 py-2.5 text-sm gap-2 rounded-xl';
  }
});
</script>

<template>
  <button
    :type="type"
    :disabled="disabled || loading"
    class="inline-flex items-center justify-center font-semibold transition-all duration-150 active:scale-[0.98] disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer select-none whitespace-nowrap"
    :class="[variantClasses, sizeClasses, block ? 'w-full' : '']"
  >
    <Loader2 v-if="loading" class="w-4 h-4 animate-spin shrink-0" />
    <slot />
  </button>
</template>
