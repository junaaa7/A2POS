<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';

const props = withDefaults(
  defineProps<{
    modelValue: string;
    length?: number;
    disabled?: boolean;
    hasError?: boolean;
  }>(),
  {
    length: 6,
    disabled: false,
    hasError: false,
  }
);

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void;
  (e: 'complete', value: string): void;
}>();

const inputRefs = ref<Array<HTMLInputElement | null>>([]);

const digits = computed(() => {
  const clean = (props.modelValue || '').replace(/\D/g, '').slice(0, props.length);
  return Array.from({ length: props.length }, (_, idx) => clean[idx] ?? '');
});

function setInputRef(el: unknown, index: number) {
  inputRefs.value[index] = el instanceof HTMLInputElement ? el : null;
}

function focusBox(index: number) {
  const bounded = Math.max(0, Math.min(props.length - 1, index));
  void nextTick(() => {
    const el = inputRefs.value[bounded];
    if (el) {
      el.focus();
      el.select();
    }
  });
}

function emitJoined(nextDigits: string[]) {
  const joined = nextDigits.join('').replace(/\D/g, '').slice(0, props.length);
  emit('update:modelValue', joined);
  if (joined.length === props.length) {
    emit('complete', joined);
  }
}

function handleInput(index: number, event: Event) {
  const target = event.target as HTMLInputElement;
  const rawDigits = target.value.replace(/\D/g, '');

  // Mendukung autofill 6 digit sekaligus (mis. one-time-code di HP) atau tempel cepat
  if (rawDigits.length > 1) {
    const next = [...digits.value];
    let cursor = index;
    for (const ch of rawDigits) {
      if (cursor >= props.length) break;
      next[cursor] = ch;
      cursor++;
    }
    emitJoined(next);
    focusBox(Math.min(cursor, props.length - 1));
    return;
  }

  const single = rawDigits.slice(-1);
  const next = [...digits.value];
  next[index] = single;
  target.value = single;
  emitJoined(next);

  if (single && index < props.length - 1) {
    focusBox(index + 1);
  }
}

function handleKeydown(index: number, event: KeyboardEvent) {
  if (event.key === 'Backspace') {
    if (digits.value[index]) {
      const next = [...digits.value];
      next[index] = '';
      emitJoined(next);
    } else if (index > 0) {
      event.preventDefault();
      const next = [...digits.value];
      next[index - 1] = '';
      emitJoined(next);
      focusBox(index - 1);
    }
    return;
  }

  if (event.key === 'ArrowLeft' && index > 0) {
    event.preventDefault();
    focusBox(index - 1);
    return;
  }

  if (event.key === 'ArrowRight' && index < props.length - 1) {
    event.preventDefault();
    focusBox(index + 1);
  }
}

function handlePaste(index: number, event: ClipboardEvent) {
  event.preventDefault();
  const pasted = event.clipboardData?.getData('text') || '';
  const pastedDigits = pasted.replace(/\D/g, '');
  if (!pastedDigits) return;

  const next = [...digits.value];
  const start = pastedDigits.length >= props.length ? 0 : index;
  let cursor = start;
  for (const ch of pastedDigits) {
    if (cursor >= props.length) break;
    next[cursor] = ch;
    cursor++;
  }
  emitJoined(next);
  focusBox(Math.min(cursor, props.length - 1));
}

function focusFirst() {
  focusBox(0);
}

defineExpose({ focusFirst });
</script>

<template>
  <div class="grid grid-cols-6 gap-2 sm:gap-3" role="group" aria-label="Kode verifikasi OTP 6 digit">
    <input
      v-for="(digit, idx) in digits"
      :key="idx"
      :ref="(el) => setInputRef(el, idx)"
      :value="digit"
      type="text"
      inputmode="numeric"
      pattern="[0-9]*"
      :autocomplete="idx === 0 ? 'one-time-code' : 'off'"
      :disabled="disabled"
      :aria-label="`Digit OTP ke-${idx + 1}`"
      class="w-full h-13 sm:h-14 text-center text-xl sm:text-2xl font-extrabold font-mono pos-num rounded-xl border-2 bg-white transition-all focus:outline-none focus:ring-4 disabled:bg-slate-100 disabled:text-slate-400"
      :class="
        hasError
          ? 'border-red-300 text-red-700 focus:border-red-500 focus:ring-red-500/15'
          : digit
            ? 'border-indigo-500 text-slate-900 focus:border-indigo-600 focus:ring-indigo-500/20'
            : 'border-slate-200 text-slate-900 focus:border-indigo-500 focus:ring-indigo-500/20'
      "
      @input="handleInput(idx, $event)"
      @keydown="handleKeydown(idx, $event)"
      @paste="handlePaste(idx, $event)"
      @focus="($event.target as HTMLInputElement).select()"
    />
  </div>
</template>
