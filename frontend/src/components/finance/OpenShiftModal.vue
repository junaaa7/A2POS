<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Wallet, PlayCircle, LockKeyhole, History, WifiOff, AlertTriangle, X } from 'lucide-vue-next';
import { useAuthStore } from '../../stores/auth';
import { useCashSessionStore, type ActiveCashSession } from '../../stores/cashSession';
import { useToast } from '../../composables/useToast';
import AppButton from '../ui/AppButton.vue';

const props = withDefaults(
  defineProps<{
    show: boolean;
    dismissible?: boolean;
    isOffline?: boolean;
    reasonMessage?: string;
  }>(),
  {
    dismissible: false,
    isOffline: false,
    reasonMessage: '',
  }
);

const emit = defineEmits<{
  (e: 'opened', session: ActiveCashSession): void;
  (e: 'switch-cashier'): void;
  (e: 'close'): void;
}>();

const auth = useAuthStore();
const cashSession = useCashSessionStore();
const toast = useToast();

const amountInputRef = ref<HTMLInputElement | null>(null);
const openingCashDigits = ref('');
const notes = ref('');
const errorMessage = ref('');

const quickPresets = [200000, 300000, 500000, 1000000];

const parsedOpeningCash = computed<number>(() => {
  const clean = openingCashDigits.value.replace(/\D/g, '');
  return clean ? Number(clean) : 0;
});

const formattedOpeningCash = computed<string>(() => {
  if (!openingCashDigits.value) return '';
  const num = parsedOpeningCash.value;
  if (!Number.isFinite(num) || num <= 0) return '';
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(num);
});

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(val);

const cashierBranchLabel = computed(() => {
  const name = auth.user?.name || 'Kasir';
  const branch = auth.user?.branch?.name || 'Cabang Utama';
  return `${name} • ${branch}`;
});

const canSubmit = computed(() => !props.isOffline && parsedOpeningCash.value > 0 && !cashSession.opening);

function handleAmountInput(event: Event) {
  const input = event.target as HTMLInputElement;
  const digits = input.value.replace(/\D/g, '').slice(0, 12);
  openingCashDigits.value = digits.replace(/^0+/, '');
  errorMessage.value = '';
  // Sinkronkan tampilan terformat di input
  input.value = formattedOpeningCash.value;
}

function selectPreset(amount: number) {
  openingCashDigits.value = String(amount);
  errorMessage.value = '';
}

async function handleSubmit() {
  errorMessage.value = '';
  if (props.isOffline) {
    errorMessage.value = 'Koneksi internet diperlukan untuk membuka shift kasir baru.';
    return;
  }
  if (parsedOpeningCash.value <= 0) {
    errorMessage.value = 'Modal awal laci kasir wajib diisi dan lebih dari Rp 0.';
    amountInputRef.value?.focus();
    return;
  }

  try {
    const opened = await cashSession.openShift(parsedOpeningCash.value, notes.value);
    openingCashDigits.value = '';
    notes.value = '';
    toast.success(`Shift ${opened.session_number} dibuka dengan modal awal ${formatIDR(Number(opened.opening_cash))}.`);
    emit('opened', opened);
  } catch (err: any) {
    const errors = err?.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    errorMessage.value = String(firstErr || err?.response?.data?.message || 'Gagal membuka shift kasir.');
  }
}

function handleBackdropClick() {
  if (props.dismissible && !cashSession.opening) {
    emit('close');
  }
}

watch(
  () => props.show,
  async (open) => {
    if (open) {
      openingCashDigits.value = '';
      notes.value = '';
      errorMessage.value = '';
      await nextTick();
      amountInputRef.value?.focus();
    }
  },
  { immediate: true }
);
</script>

<template>
  <Teleport to="body">
    <div
      v-if="show"
      @click.self="handleBackdropClick"
      class="fixed inset-0 z-[55] bg-slate-900/60 backdrop-blur-[3px] flex items-center justify-center p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="open-shift-modal-title"
    >
      <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl border border-slate-200 overflow-hidden">
        <!-- Header -->
        <div class="px-6 pt-6 pb-4 border-b border-slate-100 flex items-start justify-between gap-3">
          <div class="flex items-start gap-3.5 min-w-0">
            <div class="w-11 h-11 rounded-2xl bg-indigo-50 text-indigo-600 border border-indigo-100 flex items-center justify-center shrink-0">
              <Wallet class="w-5 h-5" />
            </div>
            <div class="min-w-0">
              <h2 id="open-shift-modal-title" class="text-base font-bold text-slate-900 leading-snug">
                Buka Shift Kasir Terlebih Dahulu
              </h2>
              <p class="text-xs text-slate-500 mt-0.5 leading-relaxed">
                Masukkan modal awal laci kasir sebelum mulai melayani pembeli.
              </p>
            </div>
          </div>
          <button
            v-if="dismissible"
            type="button"
            @click="emit('close')"
            class="p-1.5 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer shrink-0"
            aria-label="Tutup"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Body -->
        <form @submit.prevent="handleSubmit" class="p-6 space-y-4">
          <!-- Info Kasir & Cabang Aktif -->
          <div class="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-200/80 flex items-center justify-between gap-2 text-xs">
            <span class="text-slate-500 font-medium">Kasir &amp; Cabang</span>
            <span class="font-bold text-slate-800 truncate">{{ cashierBranchLabel }}</span>
          </div>

          <!-- Offline Notice -->
          <div
            v-if="isOffline"
            class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5 leading-relaxed"
          >
            <WifiOff class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
            <span>
              Anda sedang <strong>Mode Offline</strong>. Pembukaan shift kasir baru memerlukan koneksi internet. Sambungkan jaringan lalu coba lagi.
            </span>
          </div>

          <!-- Reason Alert (mis. shift ditutup di perangkat lain) -->
          <div
            v-else-if="reasonMessage && !errorMessage"
            class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5 leading-relaxed"
          >
            <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
            <span>{{ reasonMessage }}</span>
          </div>

          <!-- Error Alert -->
          <div
            v-if="errorMessage"
            class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium"
          >
            {{ errorMessage }}
          </div>

          <!-- Input Modal Awal Laci -->
          <div class="space-y-2">
            <label class="block text-xs font-bold text-slate-700">Modal Awal Laci (Rp) *</label>
            <div class="relative">
              <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-sm font-bold text-slate-400 pointer-events-none z-10">
                Rp
              </span>
              <input
                ref="amountInputRef"
                :value="formattedOpeningCash"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                :disabled="isOffline || cashSession.opening"
                placeholder="Contoh: 500.000"
                class="field-input h-12 pl-11 pr-4 text-base font-extrabold text-slate-900 pos-num"
                @input="handleAmountInput"
              />
            </div>

            <!-- Preset Nominal Cepat -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5 pt-0.5">
              <button
                v-for="preset in quickPresets"
                :key="preset"
                type="button"
                :disabled="isOffline || cashSession.opening"
                @click="selectPreset(preset)"
                class="px-2 py-1.5 rounded-lg text-[11px] font-bold pos-num border transition-all cursor-pointer disabled:opacity-50"
                :class="
                  parsedOpeningCash === preset
                    ? 'bg-indigo-600 text-white border-indigo-600 shadow-2xs'
                    : 'bg-slate-50 text-slate-700 border-slate-200 hover:border-indigo-300 hover:bg-indigo-50/60'
                "
              >
                {{ formatIDR(preset) }}
              </button>
            </div>
          </div>

          <!-- Catatan Shift -->
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan Shift (Opsional)</label>
            <input
              v-model="notes"
              type="text"
              maxlength="500"
              :disabled="isOffline || cashSession.opening"
              placeholder="Mis. Shift Pagi / Kasir 1"
              class="field-input h-10 text-xs"
            />
          </div>

          <!-- Primary CTA -->
          <AppButton
            type="submit"
            variant="primary"
            size="lg"
            block
            :loading="cashSession.opening"
            :disabled="!canSubmit"
          >
            <PlayCircle v-if="!cashSession.opening" class="w-4 h-4" />
            <span>{{ cashSession.opening ? 'Membuka Shift...' : 'Buka Shift & Mulai Layani' }}</span>
          </AppButton>

          <!-- Footer Secondary Actions -->
          <div class="pt-3 border-t border-slate-100 flex items-center justify-between gap-2 text-xs">
            <button
              type="button"
              :disabled="cashSession.opening"
              @click="emit('switch-cashier')"
              class="inline-flex items-center gap-1.5 font-semibold text-indigo-600 hover:text-indigo-700 cursor-pointer disabled:opacity-50"
            >
              <LockKeyhole class="w-3.5 h-3.5" />
              <span>Ganti Kasir</span>
            </button>

            <RouterLink
              to="/cash-sessions"
              class="inline-flex items-center gap-1.5 font-semibold text-slate-500 hover:text-slate-800"
            >
              <History class="w-3.5 h-3.5" />
              <span>Lihat Riwayat Shift</span>
            </RouterLink>
          </div>
        </form>
      </div>
    </div>
  </Teleport>
</template>
