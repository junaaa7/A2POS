<script setup lang="ts">
import { computed, ref, watch } from 'vue';

const props = withDefaults(
  defineProps<{
    storeName: string;
    branchName?: string;
    logoUrl?: string | null;
    collapsed?: boolean;
    compact?: boolean;
  }>(),
  {
    branchName: '',
    logoUrl: null,
    collapsed: false,
    compact: false,
  }
);

const imgFailed = ref(false);

watch(
  () => props.logoUrl,
  () => {
    imgFailed.value = false;
  }
);

const displayName = computed(() => props.storeName?.trim() || 'Toko Saya');
const displaySubtext = computed(() => props.branchName?.trim() || 'Sistem Kasir');

const storeInitials = computed(() => {
  const words = displayName.value.split(/\s+/).filter(Boolean);
  if (words.length >= 2) {
    return ((words[0]?.[0] || '') + (words[1]?.[0] || '')).toUpperCase();
  }
  return displayName.value.slice(0, 2).toUpperCase() || 'TK';
});

const showImage = computed(() => Boolean(props.logoUrl && !imgFailed.value));
</script>

<template>
  <div
    class="inline-flex items-center min-w-0 select-none"
    :class="compact ? 'gap-2' : 'gap-3'"
    :title="displayName"
  >
    <!-- Store Logo or Store Monogram Initials -->
    <div
      class="shrink-0 flex items-center justify-center overflow-hidden transition-colors"
      :class="[
        compact ? 'w-8 h-8 rounded-lg' : 'w-10 h-10 rounded-xl',
        showImage
          ? 'bg-white border border-slate-200/80 p-1 shadow-xs'
          : 'bg-indigo-600 text-white font-bold tracking-tight shadow-xs',
        !showImage && (compact ? 'text-xs' : 'text-sm'),
      ]"
    >
      <img
        v-if="showImage"
        :src="logoUrl!"
        :alt="displayName"
        class="w-full h-full object-contain"
        draggable="false"
        @error="imgFailed = true"
      />
      <span v-else>{{ storeInitials }}</span>
    </div>

    <!-- Store Name & Active Branch -->
    <div v-if="!collapsed" class="min-w-0 leading-tight">
      <p
        class="font-bold text-slate-900 tracking-tight truncate"
        :class="compact ? 'text-sm max-w-[130px]' : 'text-[15px]'"
      >
        {{ displayName }}
      </p>
      <p v-if="!compact" class="text-xs text-slate-500 truncate mt-0.5">
        {{ displaySubtext }}
      </p>
    </div>
  </div>
</template>
