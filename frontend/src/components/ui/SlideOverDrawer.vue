<script setup lang="ts">
import { onBeforeUnmount, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = withDefaults(
  defineProps<{
    show: boolean;
    title: string;
    subtitle?: string;
    width?: 'md' | 'lg' | 'xl' | '2xl' | '3xl';
  }>(),
  {
    width: 'lg',
  }
);

const emit = defineEmits<{
  (e: 'close'): void;
}>();

function handleKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape' && props.show) {
    emit('close');
  }
}

watch(
  () => props.show,
  (open) => {
    if (typeof window === 'undefined') return;
    if (open) {
      window.addEventListener('keydown', handleKeydown);
    } else {
      window.removeEventListener('keydown', handleKeydown);
    }
  },
  { immediate: true }
);

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('keydown', handleKeydown);
  }
});
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150 ease-in"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="show"
        @click.self="emit('close')"
        class="fixed inset-0 z-50 bg-slate-900/35 backdrop-blur-[2px] flex justify-end"
      >
        <div
          class="bg-white w-full h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden"
          :class="{
            'max-w-md': width === 'md',
            'max-w-lg': width === 'lg',
            'max-w-xl': width === 'xl',
            'max-w-3xl': width === '2xl',
            'max-w-4xl': width === '3xl',
          }"
        >
          <!-- Sticky Header -->
          <div class="px-5 py-4 border-b border-slate-200/80 flex items-start justify-between gap-3 shrink-0 bg-white">
            <div class="min-w-0">
              <div class="flex items-center gap-2 flex-wrap">
                <h3 class="text-base font-bold text-slate-900 truncate">{{ title }}</h3>
                <slot name="badge" />
              </div>
              <p v-if="subtitle" class="text-xs text-slate-500 mt-0.5 truncate">{{ subtitle }}</p>
            </div>
            <button
              type="button"
              @click="emit('close')"
              class="p-1.5 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors shrink-0"
              aria-label="Tutup panel"
            >
              <X class="w-5 h-5" />
            </button>
          </div>

          <!-- Scrollable Content -->
          <div class="flex-1 overflow-y-auto p-5">
            <slot />
          </div>

          <!-- Optional Sticky Footer -->
          <div
            v-if="$slots.footer"
            class="px-5 py-3.5 border-t border-slate-200/80 bg-slate-50/80 shrink-0"
          >
            <slot name="footer" />
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
