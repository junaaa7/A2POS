import { ref } from 'vue';

export type ToastType = 'success' | 'warning' | 'error' | 'info';

export interface ToastItem {
  id: number;
  type: ToastType;
  message: string;
  title?: string;
}

const toasts = ref<ToastItem[]>([]);
let seedId = 1;

function dismiss(id: number) {
  toasts.value = toasts.value.filter((t) => t.id !== id);
}

function push(type: ToastType, message: string, title?: string, duration = 3000) {
  const id = seedId++;
  toasts.value.push({ id, type, message, title });
  if (duration > 0 && typeof window !== 'undefined') {
    window.setTimeout(() => dismiss(id), duration);
  }
  return id;
}

export function useToast() {
  return {
    toasts,
    dismiss,
    push,
    success: (message: string, title?: string) => push('success', message, title),
    warning: (message: string, title?: string) => push('warning', message, title),
    error: (message: string, title?: string) => push('error', message, title, 4000),
    info: (message: string, title?: string) => push('info', message, title),
  };
}
