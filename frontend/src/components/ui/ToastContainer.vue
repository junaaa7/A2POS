<script setup lang="ts">
import { CheckCircle2, AlertTriangle, XCircle, Info, X } from 'lucide-vue-next';
import { useToast } from '../../composables/useToast';

const { toasts, dismiss } = useToast();
</script>

<template>
  <Teleport to="body">
    <div
      class="fixed z-[70] top-3 left-1/2 -translate-x-1/2 sm:left-auto sm:translate-x-0 sm:top-4 sm:right-4 w-[calc(100vw-1.5rem)] max-w-sm flex flex-col gap-2 pointer-events-none"
      aria-live="polite"
    >
      <TransitionGroup
        enter-active-class="transition duration-200 ease-out"
        enter-from-class="opacity-0 -translate-y-2 scale-95"
        enter-to-class="opacity-100 translate-y-0 scale-100"
        leave-active-class="transition duration-150 ease-in"
        leave-from-class="opacity-100 translate-y-0 scale-100"
        leave-to-class="opacity-0 -translate-y-2 scale-95"
      >
        <div
          v-for="item in toasts"
          :key="item.id"
          class="pointer-events-auto rounded-2xl border px-4 py-3 shadow-lg backdrop-blur-sm flex items-start gap-3 text-sm"
          :class="{
            'bg-green-50/95 border-green-200 text-green-900': item.type === 'success',
            'bg-amber-50/95 border-amber-200 text-amber-900': item.type === 'warning',
            'bg-red-50/95 border-red-200 text-red-900': item.type === 'error',
            'bg-white/95 border-indigo-200 text-slate-800': item.type === 'info',
          }"
        >
          <CheckCircle2 v-if="item.type === 'success'" class="w-4 h-4 text-green-600 shrink-0 mt-0.5" />
          <AlertTriangle v-else-if="item.type === 'warning'" class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
          <XCircle v-else-if="item.type === 'error'" class="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
          <Info v-else class="w-4 h-4 text-indigo-600 shrink-0 mt-0.5" />

          <div class="flex-1 min-w-0">
            <p v-if="item.title" class="font-semibold text-xs leading-snug mb-0.5">{{ item.title }}</p>
            <p class="text-xs leading-relaxed font-medium">{{ item.message }}</p>
          </div>

          <button
            type="button"
            @click="dismiss(item.id)"
            class="p-0.5 rounded-lg opacity-60 hover:opacity-100 transition-opacity shrink-0"
            aria-label="Tutup notifikasi"
          >
            <X class="w-4 h-4" />
          </button>
        </div>
      </TransitionGroup>
    </div>
  </Teleport>
</template>
