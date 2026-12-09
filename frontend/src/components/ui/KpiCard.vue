<script setup lang="ts">
import { computed, type Component } from 'vue';

const props = withDefaults(
  defineProps<{
    label: string;
    value: string | number;
    subtext?: string;
    delta?: string;
    deltaTone?: 'positive' | 'negative' | 'warning' | 'neutral';
    icon?: Component;
    tone?: 'indigo' | 'green' | 'amber' | 'red' | 'slate';
  }>(),
  {
    tone: 'indigo',
    deltaTone: 'neutral',
  }
);

const iconWrapClass = computed(() => {
  switch (props.tone) {
    case 'green':
      return 'bg-green-50 text-green-600';
    case 'amber':
      return 'bg-amber-50 text-amber-600';
    case 'red':
      return 'bg-red-50 text-red-600';
    case 'slate':
      return 'bg-slate-100 text-slate-600';
    default:
      return 'bg-indigo-50 text-indigo-600';
  }
});

const deltaClass = computed(() => {
  switch (props.deltaTone) {
    case 'positive':
      return 'bg-green-50 text-green-700';
    case 'negative':
      return 'bg-red-50 text-red-700';
    case 'warning':
      return 'bg-amber-50 text-amber-800';
    default:
      return 'bg-slate-100 text-slate-600';
  }
});
</script>

<template>
  <div class="card-surface p-5 flex flex-col justify-between gap-3 transition-colors hover:border-slate-300/80">
    <div class="flex items-start justify-between gap-3">
      <p class="text-xs font-medium text-slate-500 leading-snug">{{ label }}</p>
      <div
        v-if="icon"
        class="w-9 h-9 rounded-xl flex items-center justify-center shrink-0"
        :class="iconWrapClass"
      >
        <component :is="icon" class="w-[18px] h-[18px]" />
      </div>
    </div>

    <div>
      <p class="text-2xl font-bold text-slate-900 tracking-tight pos-num leading-tight truncate" :title="String(value)">
        {{ value }}
      </p>
      <div v-if="subtext || delta" class="mt-2 flex items-center flex-wrap gap-1.5">
        <span v-if="delta" class="px-2 py-0.5 rounded-full text-[11px] font-semibold pos-num" :class="deltaClass">
          {{ delta }}
        </span>
        <span v-if="subtext" class="text-xs text-slate-500 truncate">{{ subtext }}</span>
      </div>
    </div>
  </div>
</template>
