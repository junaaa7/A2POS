<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { ShieldAlert, Delete, X, Loader2 } from 'lucide-vue-next';

const props = withDefaults(
  defineProps<{
    show: boolean;
    title?: string;
    description?: string;
    maxLength?: number;
    minLength?: number;
    loading?: boolean;
    error?: string;
  }>(),
  {
    title: 'Otorisasi PIN Supervisor',
    description: 'Masukkan 4–6 digit PIN Owner atau Supervisor untuk melanjutkan aksi sensitif ini.',
    maxLength: 6,
    minLength: 4,
    loading: false,
    error: '',
  }
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'confirm', pin: string): void;
}>();

const pin = ref('');

function appendDigit(digit: string) {
  if (props.loading || pin.value.length >= props.maxLength) return;
  pin.value += digit;
}

function backspace() {
  if (props.loading) return;
  pin.value = pin.value.slice(0, -1);
}

function clearPin() {
  if (props.loading) return;
  pin.value = '';
}

function submit() {
  if (props.loading || pin.value.length < props.minLength) return;
  emit('confirm', pin.value);
}

function onKeydown(e: KeyboardEvent) {
  if (!props.show) return;
  if (e.key === 'Escape') {
    emit('close');
    return;
  }
  if (e.key === 'Backspace') {
    e.preventDefault();
    backspace();
    return;
  }
  if (e.key === 'Enter') {
    e.preventDefault();
    submit();
    return;
  }
  if (/^\d$/.test(e.key)) {
    e.preventDefault();
    appendDigit(e.key);
  }
}

watch(
  () => props.show,
  (isOpen) => {
    if (isOpen) {
      pin.value = '';
      if (typeof window !== 'undefined') window.addEventListener('keydown', onKeydown);
    } else if (typeof window !== 'undefined') {
      window.removeEventListener('keydown', onKeydown);
    }
  }
);

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('keydown', onKeydown);
  }
});
</script>

<template>
  <Teleport to="body">
    <div
      v-if="show"
      @click.self="emit('close')"
      class="fixed inset-0 z-[60] bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl max-w-sm w-full overflow-hidden">
        <!-- Header -->
        <div class="px-5 py-4 border-b border-slate-100 flex items-start justify-between gap-3">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
              <ShieldAlert class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-sm font-bold text-slate-900">{{ title }}</h3>
              <p class="text-xs text-slate-500 mt-0.5 leading-snug">{{ description }}</p>
            </div>
          </div>
          <button
            type="button"
            @click="emit('close')"
            class="p-1.5 rounded-xl text-slate-400 hover:text-slate-600 hover:bg-slate-100"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="p-5 space-y-4">
          <div v-if="error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
            {{ error }}
          </div>

          <!-- PIN Dots Display -->
          <div class="flex items-center justify-center gap-3 py-2">
            <div
              v-for="idx in maxLength"
              :key="idx"
              class="w-10 h-11 rounded-xl border-2 flex items-center justify-center transition-all"
              :class="
                idx <= pin.length
                  ? 'border-indigo-500 bg-indigo-50'
                  : 'border-slate-200 bg-slate-50'
              "
            >
              <span
                v-if="idx <= pin.length"
                class="w-2.5 h-2.5 rounded-full bg-indigo-600"
              />
            </div>
          </div>

          <!-- Touch Numeric Keypad -->
          <div class="grid grid-cols-3 gap-2">
            <button
              v-for="digit in ['1', '2', '3', '4', '5', '6', '7', '8', '9']"
              :key="digit"
              type="button"
              @click="appendDigit(digit)"
              class="h-12 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-lg font-bold text-slate-800 pos-num transition-all active:scale-95"
            >
              {{ digit }}
            </button>
            <button
              type="button"
              @click="clearPin"
              class="h-12 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 text-xs font-semibold text-slate-600 active:scale-95"
            >
              Hapus
            </button>
            <button
              type="button"
              @click="appendDigit('0')"
              class="h-12 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-lg font-bold text-slate-800 pos-num transition-all active:scale-95"
            >
              0
            </button>
            <button
              type="button"
              @click="backspace"
              class="h-12 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-600 flex items-center justify-center active:scale-95"
              aria-label="Hapus satu digit"
            >
              <Delete class="w-5 h-5" />
            </button>
          </div>

          <div class="flex gap-2 pt-1">
            <button
              type="button"
              @click="emit('close')"
              class="flex-1 h-11 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-sm font-semibold"
            >
              Batal
            </button>
            <button
              type="button"
              :disabled="loading || pin.length < minLength"
              @click="submit"
              class="flex-1 h-11 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-sm font-semibold inline-flex items-center justify-center gap-2"
            >
              <Loader2 v-if="loading" class="w-4 h-4 animate-spin" />
              <span>Konfirmasi PIN</span>
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
