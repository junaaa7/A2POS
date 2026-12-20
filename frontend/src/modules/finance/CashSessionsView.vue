<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  Wallet,
  PlayCircle,
  StopCircle,
  ArrowDownCircle,
  ArrowUpCircle,
  X,
  RefreshCw,
  QrCode,
  Building2,
  CreditCard,
  Info,
  FileText,
  ReceiptText,
  Clock,
  ShieldCheck,
  Banknote,
  Layers,
  ShoppingCart,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useCashSessionStore } from '../../stores/cashSession';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

interface PaymentBreakdownItem {
  method_code: string;
  method_name: string;
  method_type: 'cash' | 'qris' | 'transfer' | 'card' | 'other';
  transaction_count: number;
  gross_amount: number;
  change_amount: number;
  net_amount: number;
}

interface NonCashBreakdown {
  qris_total: number;
  transfer_total: number;
  card_total: number;
  other_non_cash_total: number;
  qris_count: number;
  transfer_count: number;
  card_count: number;
  other_non_cash_count: number;
}

interface ShiftSummary {
  cash_sales_total: number;
  cash_in_total: number;
  cash_out_total: number;
  cash_refund_total: number;
  expected_cash: number;
  payment_breakdown: PaymentBreakdownItem[];
  non_cash_breakdown: NonCashBreakdown;
  non_cash_sales_total: number;
  non_cash_refund_total: number;
  total_sales_gross: number;
  total_sales_net: number;
  transaction_count: number;
}

const emptySummary = (): ShiftSummary => ({
  cash_sales_total: 0,
  cash_in_total: 0,
  cash_out_total: 0,
  cash_refund_total: 0,
  expected_cash: 0,
  payment_breakdown: [],
  non_cash_breakdown: {
    qris_total: 0,
    transfer_total: 0,
    card_total: 0,
    other_non_cash_total: 0,
    qris_count: 0,
    transfer_count: 0,
    card_count: 0,
    other_non_cash_count: 0,
  },
  non_cash_sales_total: 0,
  non_cash_refund_total: 0,
  total_sales_gross: 0,
  total_sales_net: 0,
  transaction_count: 0,
});

const toast = useToast();
const cashSessionStore = useCashSessionStore();

const loading = ref(true);
const activeSession = ref<any>(null);
const sessions = ref<any[]>([]);
const pagination = reactive({ current_page: 1, last_page: 1, total: 0 });

const openQuickPresets = [200000, 300000, 500000, 1000000];
const openForm = reactive({
  opening_cash_digits: '',
  notes: '',
  submitting: false,
  error: '',
});

const parsedOpeningCash = computed(() => {
  const digits = openForm.opening_cash_digits.replace(/\D/g, '');
  return digits ? Number(digits) : 0;
});

const formattedOpeningCash = computed(() => {
  if (!openForm.opening_cash_digits) return '';
  const num = parsedOpeningCash.value;
  if (!Number.isFinite(num) || num <= 0) return '';
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(num);
});

function handleOpeningCashInput(event: Event) {
  const input = event.target as HTMLInputElement;
  const digits = input.value.replace(/\D/g, '').slice(0, 12);
  openForm.opening_cash_digits = digits.replace(/^0+/, '');
  openForm.error = '';
  input.value = formattedOpeningCash.value;
}

function selectOpeningPreset(amount: number) {
  openForm.opening_cash_digits = String(amount);
  openForm.error = '';
}

const moveForm = reactive({
  type: 'cash_in' as 'cash_in' | 'cash_out',
  amount: 0,
  category: '',
  notes: '',
  submitting: false,
  error: '',
});

const showCloseModal = ref(false);
const closeForm = reactive({
  actual_cash: 0,
  notes: '',
  submitting: false,
  error: '',
});

// Detail Z-Report SlideOverDrawer
const showDetailDrawer = ref(false);
const detailLoading = ref(false);
const detailSession = ref<any>(null);
const detailMovements = ref<any[]>([]);
const detailSummary = ref<ShiftSummary>(emptySummary());

const formatIDR = (val: string | number | null | undefined) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

const formatDateTime = (raw: string | null | undefined) => {
  if (!raw) return '—';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
};

const methodTypeLabel = (type: string): string => {
  switch (type) {
    case 'cash':
      return 'Tunai';
    case 'qris':
      return 'QRIS';
    case 'transfer':
      return 'Transfer';
    case 'card':
      return 'Kartu';
    default:
      return 'Lainnya';
  }
};

const activeSummary = computed<ShiftSummary>(() => {
  const raw = activeSession.value?.summary;
  if (!raw) return emptySummary();
  return {
    ...emptySummary(),
    ...raw,
    non_cash_breakdown: {
      ...emptySummary().non_cash_breakdown,
      ...(raw.non_cash_breakdown ?? {}),
    },
    payment_breakdown: Array.isArray(raw.payment_breakdown) ? raw.payment_breakdown : [],
  };
});

const otherNonCashItems = computed(() =>
  activeSummary.value.payment_breakdown.filter((item) => item.method_type === 'other')
);

const liveVariance = computed(() => {
  if (!activeSession.value) return 0;
  return Math.round((Number(closeForm.actual_cash || 0) - Number(activeSession.value.expected_cash || 0)) * 100) / 100;
});

async function openDetailDrawer(sessionId: number) {
  showDetailDrawer.value = true;
  detailLoading.value = true;
  detailSession.value = null;
  detailMovements.value = [];
  detailSummary.value = emptySummary();
  try {
    const { data } = await http.get(`/cash-sessions/${sessionId}`);
    const payload = data.data ?? {};
    detailSession.value = payload.session ?? null;
    detailMovements.value = payload.movements ?? [];
    const rawSum = payload.summary ?? payload.session?.summary ?? {};
    detailSummary.value = {
      ...emptySummary(),
      ...rawSum,
      non_cash_breakdown: {
        ...emptySummary().non_cash_breakdown,
        ...(rawSum.non_cash_breakdown ?? {}),
      },
      payment_breakdown: Array.isArray(rawSum.payment_breakdown) ? rawSum.payment_breakdown : [],
    };
  } catch {
    toast.error('Gagal memuat detail Z-Report shift kasir.');
    showDetailDrawer.value = false;
  } finally {
    detailLoading.value = false;
  }
}

async function loadAll(page = 1) {
  loading.value = true;
  try {
    const [activeRes, listRes] = await Promise.all([
      http.get('/cash-sessions/active'),
      http.get('/cash-sessions', { params: { page, per_page: 15 } }),
    ]);
    activeSession.value = activeRes.data.data;
    cashSessionStore.setActiveSession(activeSession.value ?? null);
    sessions.value = listRes.data.data ?? [];
    pagination.current_page = listRes.data.current_page ?? 1;
    pagination.last_page = listRes.data.last_page ?? 1;
    pagination.total = listRes.data.total ?? 0;
  } catch {
    toast.error('Gagal memuat data shift kasir.');
  } finally {
    loading.value = false;
  }
}

async function handleOpenShift() {
  openForm.error = '';
  if (parsedOpeningCash.value <= 0) {
    openForm.error = 'Modal awal laci kasir wajib diisi dan harus lebih dari Rp 0.';
    return;
  }
  openForm.submitting = true;
  try {
    const opened = await cashSessionStore.openShift(parsedOpeningCash.value, openForm.notes);
    openForm.opening_cash_digits = '';
    openForm.notes = '';
    toast.success(`Shift ${opened.session_number} dibuka. Silakan lanjut melayani pembeli di Kasir (POS).`);
    await loadAll(1);
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    openForm.error = String(firstErr || err.response?.data?.message || 'Gagal membuka shift kasir.');
    toast.error(openForm.error);
  } finally {
    openForm.submitting = false;
  }
}

async function handleAddMovement() {
  if (!activeSession.value) return;
  moveForm.error = '';
  moveForm.submitting = true;
  try {
    await http.post(`/cash-sessions/${activeSession.value.id}/movements`, {
      type: moveForm.type,
      amount: Number(moveForm.amount) || 0,
      category: moveForm.category.trim() || null,
      notes: moveForm.notes.trim() || null,
    });
    const isIn = moveForm.type === 'cash_in';
    moveForm.amount = 0;
    moveForm.category = '';
    moveForm.notes = '';
    toast.success(isIn ? 'Kas masuk berhasil dicatat.' : 'Kas keluar berhasil dicatat.');
    await loadAll(pagination.current_page);
  } catch (err: any) {
    moveForm.error = err.response?.data?.message || 'Gagal mencatat pergerakan kas.';
    toast.error(moveForm.error);
  } finally {
    moveForm.submitting = false;
  }
}

function openCloseShiftModal() {
  if (!activeSession.value) return;
  closeForm.actual_cash = Number(activeSession.value.expected_cash) || 0;
  closeForm.notes = '';
  closeForm.error = '';
  showCloseModal.value = true;
}

async function handleCloseShift() {
  if (!activeSession.value) return;
  closeForm.error = '';
  closeForm.submitting = true;
  try {
    const { data } = await http.post(`/cash-sessions/${activeSession.value.id}/close`, {
      actual_cash: Number(closeForm.actual_cash) || 0,
      notes: closeForm.notes.trim() || null,
    });
    showCloseModal.value = false;
    cashSessionStore.clearActiveSession();
    toast.success(`Shift ${data.data.session_number} ditutup. Selisih kas: ${formatIDR(data.data.variance)}.`);
    await loadAll(1);
  } catch (err: any) {
    closeForm.error = err.response?.data?.message || 'Gagal menutup shift kasir.';
    toast.error(closeForm.error);
  } finally {
    closeForm.submitting = false;
  }
}

onMounted(() => loadAll(1));
</script>

<template>
  <div class="space-y-6">
    <!-- Loading -->
    <div v-if="loading && !activeSession && sessions.length === 0" class="card-surface p-6 animate-pulse space-y-4">
      <div class="h-8 bg-slate-100 rounded-xl w-1/3" />
      <div class="grid grid-cols-2 lg:grid-cols-6 gap-3">
        <div v-for="n in 6" :key="n" class="h-20 rounded-xl bg-slate-100" />
      </div>
    </div>

    <!-- BELUM ADA SHIFT AKTIF -->
    <section v-else-if="!activeSession" class="card-surface p-6">
      <div class="max-w-xl space-y-5">
        <div class="flex items-start gap-3.5">
          <div class="w-12 h-12 rounded-2xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
            <Wallet class="w-6 h-6" />
          </div>
          <div>
            <h2 class="text-base font-bold text-slate-900">Belum Ada Shift Kasir Terbuka</h2>
            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
              Buka shift dengan memasukkan jumlah uang tunai awal di laci kasir. Semua transaksi tunai, pengeluaran laci, dan retur tunai akan terekam otomatis.
            </p>
          </div>
        </div>

        <div v-if="openForm.error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
          {{ openForm.error }}
        </div>

        <form @submit.prevent="handleOpenShift" class="space-y-4">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Modal Awal Laci (Rp) *</label>
              <div class="relative">
                <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-xs font-bold text-slate-400 pointer-events-none z-10">
                  Rp
                </span>
                <input
                  :value="formattedOpeningCash"
                  type="text"
                  inputmode="numeric"
                  autocomplete="off"
                  placeholder="Contoh: 500.000"
                  required
                  class="field-input pl-11 pr-4 font-bold pos-num"
                  @input="handleOpeningCashInput"
                />
              </div>
              <div class="flex flex-wrap gap-1.5 mt-2">
                <button
                  v-for="preset in openQuickPresets"
                  :key="preset"
                  type="button"
                  @click="selectOpeningPreset(preset)"
                  class="px-2.5 py-1 rounded-lg text-[11px] font-bold pos-num border transition-colors cursor-pointer"
                  :class="
                    parsedOpeningCash === preset
                      ? 'bg-indigo-600 text-white border-indigo-600'
                      : 'bg-slate-50 text-slate-700 border-slate-200 hover:border-indigo-300'
                  "
                >
                  {{ formatIDR(preset) }}
                </button>
              </div>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan Shift (Opsional)</label>
              <input
                v-model="openForm.notes"
                type="text"
                placeholder="Mis. Shift Pagi / Kasir 1"
                class="field-input"
              />
            </div>
          </div>
          <div class="pt-1">
            <AppButton
              type="submit"
              variant="primary"
              size="lg"
              :loading="openForm.submitting"
              :disabled="parsedOpeningCash <= 0 || openForm.submitting"
            >
              <PlayCircle class="w-4 h-4" /> Buka Shift Kasir Sekarang
            </AppButton>
          </div>
        </form>
      </div>
    </section>

    <!-- SHIFT AKTIF HERO CARD -->
    <section v-else class="space-y-5">
      <div class="card-surface overflow-hidden">
        <!-- Hero Header -->
        <div class="p-5 bg-gradient-to-r from-indigo-600 to-indigo-700 text-white flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div class="flex items-center gap-3.5">
            <div class="w-11 h-11 rounded-2xl bg-white/15 backdrop-blur flex items-center justify-center shrink-0">
              <Wallet class="w-5 h-5" />
            </div>
            <div>
              <div class="flex items-center gap-2 flex-wrap">
                <h2 class="text-base font-bold font-mono">{{ activeSession.session_number }}</h2>
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-green-400/20 text-green-100 border border-green-300/30">
                  SHIFT AKTIF
                </span>
              </div>
              <p class="text-xs text-indigo-100 mt-0.5">
                Kasir: {{ activeSession.user?.name }} • Dibuka {{ formatDateTime(activeSession.opened_at) }}
              </p>
            </div>
          </div>

          <div class="flex items-center gap-2 flex-wrap">
            <RouterLink
              to="/pos"
              class="h-10 px-4 rounded-xl bg-emerald-500 hover:bg-emerald-400 text-white text-xs font-bold inline-flex items-center gap-1.5 shadow-xs transition-all active:scale-[0.98]"
            >
              <ShoppingCart class="w-4 h-4" /> Lanjut ke Kasir (POS)
            </RouterLink>
            <button
              type="button"
              @click="loadAll(pagination.current_page)"
              class="h-10 w-10 rounded-xl bg-white/15 hover:bg-white/25 text-white flex items-center justify-center transition-colors cursor-pointer"
              title="Segarkan ringkasan"
            >
              <RefreshCw class="w-4 h-4" />
            </button>
            <button
              type="button"
              @click="openCloseShiftModal"
              class="h-10 px-4 rounded-xl bg-white text-red-600 hover:bg-red-50 text-xs font-bold inline-flex items-center gap-1.5 shadow-xs transition-all active:scale-[0.98] cursor-pointer"
            >
              <StopCircle class="w-4 h-4" /> Tutup Shift & Hitung Kas
            </button>
          </div>
        </div>

        <!-- Visual Cash Formula -->
        <div class="p-5 space-y-5">
          <!-- Visual Cash Formula -->
          <div>
            <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400 mb-3">
              Formula Transparan Kas Laci (Tunai)
            </p>
            <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
              <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80">
                <p class="text-[11px] font-medium text-slate-500">Modal Awal</p>
                <p class="text-base font-bold text-slate-900 mt-1 pos-num">{{ formatIDR(activeSession.opening_cash) }}</p>
              </div>
              <div class="p-3.5 rounded-2xl bg-green-50/60 border border-green-200/70">
                <p class="text-[11px] font-medium text-green-700">+ Penjualan Tunai</p>
                <p class="text-base font-bold text-green-700 mt-1 pos-num">+{{ formatIDR(activeSession.cash_sales_total) }}</p>
              </div>
              <div class="p-3.5 rounded-2xl bg-green-50/60 border border-green-200/70">
                <p class="text-[11px] font-medium text-green-700">+ Kas Masuk</p>
                <p class="text-base font-bold text-green-700 mt-1 pos-num">+{{ formatIDR(activeSession.cash_in_total) }}</p>
              </div>
              <div class="p-3.5 rounded-2xl bg-red-50/60 border border-red-200/70">
                <p class="text-[11px] font-medium text-red-700">− Kas Keluar</p>
                <p class="text-base font-bold text-red-600 mt-1 pos-num">-{{ formatIDR(activeSession.cash_out_total) }}</p>
              </div>
              <div class="p-3.5 rounded-2xl bg-red-50/60 border border-red-200/70">
                <p class="text-[11px] font-medium text-red-700">− Retur Tunai</p>
                <p class="text-base font-bold text-red-600 mt-1 pos-num">-{{ formatIDR(activeSession.cash_refund_total) }}</p>
              </div>
              <div class="p-3.5 rounded-2xl bg-indigo-50 border-2 border-indigo-200">
                <p class="text-[11px] font-bold text-indigo-700">= Estimasi Kas Laci</p>
                <p class="text-lg font-extrabold text-indigo-700 mt-1 pos-num">{{ formatIDR(activeSession.expected_cash) }}</p>
              </div>
            </div>
          </div>

          <!-- Ringkasan Penjualan Non-Tunai & Total Omzet Shift -->
          <div class="pt-4 border-t border-slate-100 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                Ringkasan Non-Tunai &amp; Omzet Shift Ini
              </p>
              <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-slate-100 text-slate-600 text-[11px] font-medium">
                <Info class="w-3.5 h-3.5 text-slate-400 shrink-0" />
                Masuk ke rekening / EDC — tidak dihitung ke fisik laci tunai
              </span>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
              <!-- QRIS -->
              <div class="p-3.5 rounded-2xl bg-white border border-slate-200/80 flex items-start gap-3">
                <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                  <QrCode class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <p class="text-[11px] font-semibold text-slate-500">QRIS</p>
                  <p class="text-base font-bold text-slate-900 mt-0.5 pos-num">
                    {{ formatIDR(activeSummary.non_cash_breakdown.qris_total) }}
                  </p>
                  <p class="text-[11px] text-slate-400 mt-0.5 pos-num">
                    {{ activeSummary.non_cash_breakdown.qris_count }} transaksi
                  </p>
                </div>
              </div>

              <!-- Transfer Bank -->
              <div class="p-3.5 rounded-2xl bg-white border border-slate-200/80 flex items-start gap-3">
                <div class="w-9 h-9 rounded-xl bg-sky-50 text-sky-600 flex items-center justify-center shrink-0">
                  <Building2 class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <p class="text-[11px] font-semibold text-slate-500">Transfer Bank</p>
                  <p class="text-base font-bold text-slate-900 mt-0.5 pos-num">
                    {{ formatIDR(activeSummary.non_cash_breakdown.transfer_total) }}
                  </p>
                  <p class="text-[11px] text-slate-400 mt-0.5 pos-num">
                    {{ activeSummary.non_cash_breakdown.transfer_count }} transaksi
                  </p>
                </div>
              </div>

              <!-- Kartu Debit/Kredit -->
              <div class="p-3.5 rounded-2xl bg-white border border-slate-200/80 flex items-start gap-3">
                <div class="w-9 h-9 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center shrink-0">
                  <CreditCard class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <p class="text-[11px] font-semibold text-slate-500">Kartu Debit/Kredit</p>
                  <p class="text-base font-bold text-slate-900 mt-0.5 pos-num">
                    {{ formatIDR(activeSummary.non_cash_breakdown.card_total) }}
                  </p>
                  <p class="text-[11px] text-slate-400 mt-0.5 pos-num">
                    {{ activeSummary.non_cash_breakdown.card_count }} transaksi
                  </p>
                </div>
              </div>

              <!-- Total Omzet Shift -->
              <div class="p-3.5 rounded-2xl bg-indigo-50/70 border border-indigo-200 flex items-start gap-3">
                <div class="w-9 h-9 rounded-xl bg-indigo-600 text-white flex items-center justify-center shrink-0">
                  <Wallet class="w-4 h-4" />
                </div>
                <div class="min-w-0">
                  <p class="text-[11px] font-bold text-indigo-700">Total Omzet Shift</p>
                  <p class="text-base font-extrabold text-indigo-700 mt-0.5 pos-num">
                    {{ formatIDR(activeSummary.total_sales_net) }}
                  </p>
                  <p class="text-[11px] text-indigo-700/80 mt-0.5 leading-snug pos-num">
                    {{ activeSummary.transaction_count }} transaksi • Tunai {{ formatIDR(activeSummary.cash_sales_total) }} + Non-Tunai {{ formatIDR(activeSummary.non_cash_sales_total) }}
                  </p>
                  <p
                    v-if="activeSummary.non_cash_refund_total > 0"
                    class="text-[11px] font-semibold text-red-600 mt-0.5 pos-num"
                  >
                    − Retur Non-Tunai {{ formatIDR(activeSummary.non_cash_refund_total) }}
                  </p>
                </div>
              </div>
            </div>

            <!-- Metode Pembayaran Lainnya (otomatis tampil bila ada tipe 'other') -->
            <div
              v-if="otherNonCashItems.length > 0 || activeSummary.non_cash_breakdown.other_non_cash_total > 0"
              class="flex flex-wrap items-center gap-2 pt-1"
            >
              <span class="text-[11px] font-semibold text-slate-500 inline-flex items-center gap-1">
                <Layers class="w-3.5 h-3.5 text-slate-400" /> Metode Lainnya:
              </span>
              <span
                v-for="item in otherNonCashItems"
                :key="item.method_code"
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-slate-100 border border-slate-200/80 text-xs text-slate-700 pos-num"
              >
                <span class="font-semibold">{{ item.method_name }}</span>
                <span class="font-bold text-slate-900">{{ formatIDR(item.net_amount) }}</span>
                <span class="text-slate-400">({{ item.transaction_count }} trx)</span>
              </span>
            </div>
          </div>

          <!-- Quick Cash Movement + Log -->
          <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 pt-2 border-t border-slate-100">
            <form @submit.prevent="handleAddMovement" class="lg:col-span-5 p-4 rounded-2xl bg-slate-50/80 border border-slate-200/80 space-y-3.5">
              <h3 class="text-xs font-bold uppercase tracking-wider text-slate-600">Catat Kas Masuk / Keluar Manual</h3>

              <div v-if="moveForm.error" class="p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs">
                {{ moveForm.error }}
              </div>

              <div class="grid grid-cols-2 gap-2">
                <button
                  type="button"
                  @click="moveForm.type = 'cash_in'"
                  :class="
                    moveForm.type === 'cash_in'
                      ? 'bg-green-600 text-white border-green-600 shadow-xs'
                      : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
                  "
                  class="h-10 px-3 rounded-xl border text-xs font-semibold inline-flex items-center justify-center gap-1.5 cursor-pointer transition-all"
                >
                  <ArrowDownCircle class="w-4 h-4" /> Kas Masuk
                </button>
                <button
                  type="button"
                  @click="moveForm.type = 'cash_out'"
                  :class="
                    moveForm.type === 'cash_out'
                      ? 'bg-red-600 text-white border-red-600 shadow-xs'
                      : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
                  "
                  class="h-10 px-3 rounded-xl border text-xs font-semibold inline-flex items-center justify-center gap-1.5 cursor-pointer transition-all"
                >
                  <ArrowUpCircle class="w-4 h-4" /> Kas Keluar
                </button>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Nominal (Rp) *</label>
                <input
                  v-model.number="moveForm.amount"
                  type="number"
                  min="1"
                  step="1"
                  required
                  class="field-input bg-white font-bold pos-num"
                />
              </div>

              <div class="grid grid-cols-2 gap-2.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Kategori</label>
                  <input v-model="moveForm.category" type="text" placeholder="Uang Pecahan" class="field-input bg-white text-xs" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Keterangan</label>
                  <input v-model="moveForm.notes" type="text" placeholder="Catatan singkat..." class="field-input bg-white text-xs" />
                </div>
              </div>

              <AppButton type="submit" variant="primary" size="md" block :loading="moveForm.submitting">
                Simpan Mutasi Kas
              </AppButton>
            </form>

            <!-- Log Mutasi Kas Shift Aktif -->
            <div class="lg:col-span-7 p-4 rounded-2xl border border-slate-200/80 space-y-3">
              <div class="flex items-center justify-between">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-600">
                  Mutasi Kas Shift Ini
                </h3>
                <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[11px] font-semibold pos-num">
                  {{ activeSession.movements?.length ?? 0 }} catatan
                </span>
              </div>
              <div v-if="!activeSession.movements?.length" class="py-10 text-center text-xs text-slate-400">
                Belum ada mutasi kas manual atau pengeluaran dari laci pada shift ini.
              </div>
              <ul v-else class="divide-y divide-slate-100 max-h-60 overflow-y-auto pr-1">
                <li
                  v-for="m in activeSession.movements"
                  :key="m.id"
                  class="py-2.5 flex items-center justify-between gap-3 text-xs"
                >
                  <div class="min-w-0">
                    <p class="font-semibold text-slate-800 truncate">
                      {{ m.category || (m.type === 'cash_in' ? 'Kas Masuk' : 'Kas Keluar') }}
                    </p>
                    <p class="text-slate-500 mt-0.5 truncate">{{ m.notes || '—' }} • {{ formatDateTime(m.created_at) }}</p>
                  </div>
                  <span
                    class="font-bold whitespace-nowrap pos-num"
                    :class="m.type === 'cash_in' ? 'text-green-600' : 'text-red-600'"
                  >
                    {{ m.type === 'cash_in' ? '+' : '-' }}{{ formatIDR(m.amount) }}
                  </span>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- Shift History Table -->
    <div class="space-y-3">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-bold text-slate-900">Riwayat Shift Kasir</h3>
        <span class="text-xs text-slate-500 pos-num">Total {{ pagination.total }} shift</span>
      </div>

      <DataTableShell
        hide-search
        :loading="loading"
        :empty="sessions.length === 0"
        empty-title="Belum ada riwayat shift"
        empty-description="Riwayat buka dan tutup shift kasir akan tercatat otomatis di sini."
        :page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @page-change="loadAll"
      >
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">No. Shift</th>
              <th class="px-4 py-3.5 font-semibold">Kasir</th>
              <th class="px-4 py-3.5 font-semibold">Waktu Buka / Tutup</th>
              <th class="px-4 py-3.5 font-semibold text-right">Modal</th>
              <th class="px-4 py-3.5 font-semibold text-right">Ekspektasi</th>
              <th class="px-4 py-3.5 font-semibold text-right">Non-Tunai</th>
              <th class="px-4 py-3.5 font-semibold text-right">Total Omzet</th>
              <th class="px-4 py-3.5 font-semibold text-right">Aktual</th>
              <th class="px-4 py-3.5 font-semibold text-right">Selisih</th>
              <th class="px-4 py-3.5 font-semibold">Status</th>
              <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr
              v-for="s in sessions"
              :key="s.id"
              @click="openDetailDrawer(s.id)"
              class="hover:bg-slate-50/80 cursor-pointer transition-colors"
            >
              <td class="px-4 py-3 font-mono font-bold text-slate-900 whitespace-nowrap">{{ s.session_number }}</td>
              <td class="px-4 py-3">
                <p class="font-semibold text-slate-800">{{ s.user?.name || '—' }}</p>
                <p class="text-xs text-slate-500">{{ s.branch?.name || '—' }}</p>
              </td>
              <td class="px-4 py-3 text-xs text-slate-600 whitespace-nowrap pos-num">
                <p>Buka: {{ formatDateTime(s.opened_at) }}</p>
                <p v-if="s.closed_at" class="text-slate-400">Tutup: {{ formatDateTime(s.closed_at) }}</p>
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap pos-num">{{ formatIDR(s.opening_cash) }}</td>
              <td class="px-4 py-3 text-right font-semibold whitespace-nowrap pos-num">{{ formatIDR(s.expected_cash) }}</td>
              <td class="px-4 py-3 text-right font-semibold text-indigo-700 whitespace-nowrap pos-num">
                {{ formatIDR(s.non_cash_sales_total ?? 0) }}
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap pos-num">
                <p class="font-bold text-slate-900">{{ formatIDR(s.total_sales_net ?? 0) }}</p>
                <p class="text-[11px] text-slate-400">{{ s.transaction_count ?? 0 }} trx</p>
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap pos-num">
                {{ s.actual_cash !== null ? formatIDR(s.actual_cash) : '—' }}
              </td>
              <td class="px-4 py-3 text-right font-bold whitespace-nowrap pos-num">
                <span v-if="s.variance === null" class="text-slate-400 font-normal">—</span>
                <span
                  v-else
                  :class="
                    Number(s.variance) === 0
                      ? 'text-green-600'
                      : Number(s.variance) > 0
                        ? 'text-amber-600'
                        : 'text-red-600'
                  "
                >
                  {{ Number(s.variance) > 0 ? '+' : '' }}{{ formatIDR(s.variance) }}
                </span>
              </td>
              <td class="px-4 py-3 whitespace-nowrap">
                <StatusBadge :status="s.status" />
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap" @click.stop>
                <button
                  type="button"
                  @click="openDetailDrawer(s.id)"
                  class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-semibold text-indigo-600 hover:bg-indigo-50 transition-colors cursor-pointer"
                  title="Lihat Z-Report Shift"
                >
                  <FileText class="w-3.5 h-3.5" /> Detail
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </DataTableShell>
    </div>

    <!-- SLIDE-OVER DETAIL Z-REPORT SHIFT -->
    <SlideOverDrawer
      :show="showDetailDrawer"
      :title="detailSession?.session_number || 'Detail Z-Report Shift'"
      :subtitle="detailSession ? `${detailSession.branch?.name || 'Cabang'} • Kasir: ${detailSession.user?.name || '—'}` : 'Memuat laporan shift...'"
      width="xl"
      @close="showDetailDrawer = false"
    >
      <template #badge>
        <StatusBadge v-if="detailSession" :status="detailSession.status" />
      </template>

      <div v-if="detailLoading" class="space-y-4 animate-pulse">
        <div class="h-24 rounded-2xl bg-slate-100" />
        <div class="h-40 rounded-2xl bg-slate-100" />
        <div class="h-36 rounded-2xl bg-slate-100" />
      </div>

      <div v-else-if="detailSession" class="space-y-6">
        <!-- Info Waktu & Kasir -->
        <div class="grid grid-cols-2 gap-3 p-4 rounded-2xl bg-slate-50 border border-slate-200/80 text-xs">
          <div>
            <p class="text-slate-400 font-medium flex items-center gap-1"><Clock class="w-3.5 h-3.5" /> Dibuka</p>
            <p class="font-semibold text-slate-800 mt-0.5 pos-num">{{ formatDateTime(detailSession.opened_at) }}</p>
            <p class="text-[11px] text-slate-500">Oleh {{ detailSession.user?.name || '—' }}</p>
          </div>
          <div>
            <p class="text-slate-400 font-medium flex items-center gap-1"><Clock class="w-3.5 h-3.5" /> Ditutup</p>
            <p class="font-semibold text-slate-800 mt-0.5 pos-num">
              {{ detailSession.closed_at ? formatDateTime(detailSession.closed_at) : 'Masih Berjalan' }}
            </p>
            <p v-if="detailSession.closed_by" class="text-[11px] text-slate-500">
              Oleh {{ detailSession.closed_by?.name || detailSession.closedBy?.name || '—' }}
            </p>
          </div>
          <div v-if="detailSession.notes" class="col-span-2 pt-2 border-t border-slate-200/70">
            <p class="text-slate-400 font-medium">Catatan Shift</p>
            <p class="text-slate-700 mt-0.5 whitespace-pre-line">{{ detailSession.notes }}</p>
          </div>
        </div>

        <!-- Bagian 1: Rekonsiliasi Kas Tunai Laci -->
        <div class="space-y-2.5">
          <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
            <Banknote class="w-3.5 h-3.5 text-green-600" /> Rekonsiliasi Kas Tunai Laci
          </h4>
          <div class="rounded-2xl border border-slate-200/80 divide-y divide-slate-100 bg-white text-xs">
            <div class="px-4 py-2.5 flex items-center justify-between">
              <span class="text-slate-600">Modal Awal Laci</span>
              <span class="font-semibold text-slate-900 pos-num">{{ formatIDR(detailSession.opening_cash) }}</span>
            </div>
            <div class="px-4 py-2.5 flex items-center justify-between">
              <span class="text-slate-600">+ Penjualan Tunai (Neto)</span>
              <span class="font-semibold text-green-600 pos-num">+{{ formatIDR(detailSession.cash_sales_total) }}</span>
            </div>
            <div class="px-4 py-2.5 flex items-center justify-between">
              <span class="text-slate-600">+ Kas Masuk Manual</span>
              <span class="font-semibold text-green-600 pos-num">+{{ formatIDR(detailSession.cash_in_total) }}</span>
            </div>
            <div class="px-4 py-2.5 flex items-center justify-between">
              <span class="text-slate-600">− Kas Keluar / Pengeluaran Laci</span>
              <span class="font-semibold text-red-600 pos-num">-{{ formatIDR(detailSession.cash_out_total) }}</span>
            </div>
            <div class="px-4 py-2.5 flex items-center justify-between">
              <span class="text-slate-600">− Retur Tunai</span>
              <span class="font-semibold text-red-600 pos-num">-{{ formatIDR(detailSession.cash_refund_total) }}</span>
            </div>
            <div class="px-4 py-3 flex items-center justify-between bg-indigo-50/60">
              <span class="font-bold text-indigo-800">= Estimasi Kas di Laci</span>
              <span class="text-sm font-extrabold text-indigo-700 pos-num">{{ formatIDR(detailSession.expected_cash) }}</span>
            </div>
            <div v-if="detailSession.actual_cash !== null" class="px-4 py-2.5 flex items-center justify-between">
              <span class="font-semibold text-slate-700">Kas Fisik Aktual</span>
              <span class="font-bold text-slate-900 pos-num">{{ formatIDR(detailSession.actual_cash) }}</span>
            </div>
            <div v-if="detailSession.variance !== null" class="px-4 py-2.5 flex items-center justify-between">
              <span class="font-semibold text-slate-700">Selisih Kas Laci</span>
              <span
                class="font-extrabold pos-num"
                :class="
                  Number(detailSession.variance) === 0
                    ? 'text-green-600'
                    : Number(detailSession.variance) > 0
                      ? 'text-amber-600'
                      : 'text-red-600'
                "
              >
                {{ Number(detailSession.variance) > 0 ? '+' : '' }}{{ formatIDR(detailSession.variance) }}
              </span>
            </div>
          </div>
        </div>

        <!-- Bagian 2: Rincian Per Metode Pembayaran (Z-Report) -->
        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
              <ReceiptText class="w-3.5 h-3.5 text-indigo-600" /> Rincian Metode Pembayaran
            </h4>
            <span class="text-[11px] font-semibold text-slate-500 pos-num">
              {{ detailSummary.transaction_count }} transaksi valid
            </span>
          </div>

          <div v-if="detailSummary.payment_breakdown.length === 0" class="p-5 rounded-2xl bg-slate-50 border border-dashed border-slate-200 text-center text-xs text-slate-400">
            Belum ada transaksi pembayaran pada shift ini.
          </div>
          <div v-else class="rounded-2xl border border-slate-200/80 overflow-hidden bg-white">
            <table class="w-full text-xs text-left">
              <thead class="bg-slate-50 text-[11px] uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
                <tr>
                  <th class="px-3.5 py-2.5 font-semibold">Metode</th>
                  <th class="px-3 py-2.5 font-semibold text-center">Trx</th>
                  <th class="px-3 py-2.5 font-semibold text-right">Bruto</th>
                  <th class="px-3 py-2.5 font-semibold text-right">Kembali</th>
                  <th class="px-3.5 py-2.5 font-semibold text-right">Neto</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="item in detailSummary.payment_breakdown" :key="`${item.method_type}-${item.method_code}`">
                  <td class="px-3.5 py-2.5">
                    <p class="font-semibold text-slate-800">{{ item.method_name }}</p>
                    <p class="text-[10px] uppercase text-slate-400">{{ methodTypeLabel(item.method_type) }}</p>
                  </td>
                  <td class="px-3 py-2.5 text-center font-semibold text-slate-600 pos-num">{{ item.transaction_count }}</td>
                  <td class="px-3 py-2.5 text-right text-slate-600 pos-num">{{ formatIDR(item.gross_amount) }}</td>
                  <td class="px-3 py-2.5 text-right text-slate-500 pos-num">
                    {{ item.change_amount > 0 ? `-${formatIDR(item.change_amount)}` : '—' }}
                  </td>
                  <td class="px-3.5 py-2.5 text-right font-bold text-slate-900 pos-num">{{ formatIDR(item.net_amount) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Total Omzet Gabungan Z-Report -->
          <div class="rounded-2xl border border-indigo-200 bg-indigo-50/70 p-4 space-y-2 text-xs">
            <div class="flex items-center justify-between text-slate-700">
              <span>Penjualan Tunai (Neto)</span>
              <span class="font-semibold pos-num">{{ formatIDR(detailSummary.cash_sales_total) }}</span>
            </div>
            <div class="flex items-center justify-between text-slate-700">
              <span>Penjualan Non-Tunai (QRIS, Transfer, Kartu)</span>
              <span class="font-semibold text-indigo-700 pos-num">{{ formatIDR(detailSummary.non_cash_sales_total) }}</span>
            </div>
            <div class="flex items-center justify-between text-slate-700 pt-1.5 border-t border-indigo-200/70">
              <span class="font-semibold">Total Penjualan Bruto Shift</span>
              <span class="font-bold text-slate-900 pos-num">{{ formatIDR(detailSummary.total_sales_gross) }}</span>
            </div>
            <div v-if="detailSummary.cash_refund_total > 0" class="flex items-center justify-between text-red-600">
              <span>− Retur Tunai</span>
              <span class="font-semibold pos-num">-{{ formatIDR(detailSummary.cash_refund_total) }}</span>
            </div>
            <div v-if="detailSummary.non_cash_refund_total > 0" class="flex items-center justify-between text-red-600">
              <span>− Retur Non-Tunai</span>
              <span class="font-semibold pos-num">-{{ formatIDR(detailSummary.non_cash_refund_total) }}</span>
            </div>
            <div class="flex items-center justify-between pt-2 border-t border-indigo-200 text-sm">
              <span class="font-bold text-indigo-900">Total Omzet Bersih Shift</span>
              <span class="font-extrabold text-indigo-700 pos-num">{{ formatIDR(detailSummary.total_sales_net) }}</span>
            </div>
          </div>
        </div>

        <!-- Bagian 3: Riwayat Mutasi Kas Manual -->
        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500">Mutasi Kas Manual</h4>
            <span class="text-[11px] font-semibold text-slate-500 pos-num">{{ detailMovements.length }} catatan</span>
          </div>
          <div v-if="detailMovements.length === 0" class="p-5 rounded-2xl bg-slate-50 border border-dashed border-slate-200 text-center text-xs text-slate-400">
            Tidak ada mutasi kas masuk/keluar manual pada shift ini.
          </div>
          <ul v-else class="divide-y divide-slate-100 border border-slate-200/80 rounded-2xl bg-white overflow-hidden">
            <li v-for="m in detailMovements" :key="m.id" class="px-4 py-3 flex items-center justify-between gap-3 text-xs">
              <div class="min-w-0">
                <p class="font-semibold text-slate-800 truncate">
                  {{ m.category || (m.type === 'cash_in' ? 'Kas Masuk' : 'Kas Keluar') }}
                </p>
                <p class="text-[11px] text-slate-500 truncate mt-0.5">
                  {{ m.notes || '—' }} • {{ m.user?.name || 'Kasir' }} • {{ formatDateTime(m.created_at) }}
                </p>
              </div>
              <span
                class="font-bold whitespace-nowrap pos-num"
                :class="m.type === 'cash_in' ? 'text-green-600' : 'text-red-600'"
              >
                {{ m.type === 'cash_in' ? '+' : '-' }}{{ formatIDR(m.amount) }}
              </span>
            </li>
          </ul>
        </div>
      </div>

      <template #footer>
        <div class="flex justify-end">
          <AppButton variant="primary" size="sm" @click="showDetailDrawer = false">Tutup Z-Report</AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- MODAL TUTUP SHIFT (Z-REPORT MINI) -->
    <Teleport to="body">
      <div
        v-if="showCloseModal && activeSession"
        @click.self="showCloseModal = false"
        class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <form
          @submit.prevent="handleCloseShift"
          class="bg-white rounded-2xl max-w-lg w-full max-h-[92vh] flex flex-col border border-slate-200 shadow-2xl overflow-hidden"
        >
          <div class="px-5 py-4 border-b border-slate-200/80 flex items-center justify-between shrink-0">
            <div>
              <h3 class="text-base font-bold text-slate-900">Tutup Shift &amp; Z-Report Mini</h3>
              <p class="text-xs text-slate-500 font-mono">{{ activeSession.session_number }}</p>
            </div>
            <button type="button" @click="showCloseModal = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer">
              <X class="w-5 h-5" />
            </button>
          </div>

          <div class="p-5 space-y-5 overflow-y-auto flex-1">
            <div v-if="closeForm.error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
              {{ closeForm.error }}
            </div>

            <!-- Bagian 1: Rekonsiliasi Kas Tunai Laci -->
            <div class="space-y-3">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                <Banknote class="w-3.5 h-3.5 text-green-600" /> 1. Rekonsiliasi Kas Tunai Laci
              </p>

              <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80 flex items-center justify-between text-sm">
                <span class="text-slate-600">Estimasi Kas di Laci</span>
                <span class="font-bold text-slate-900 pos-num">{{ formatIDR(activeSession.expected_cash) }}</span>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kas Fisik Aktual Hasil Hitung (Rp) *</label>
                <input
                  v-model.number="closeForm.actual_cash"
                  type="number"
                  min="0"
                  step="1"
                  required
                  class="field-input text-lg font-bold pos-num"
                />
              </div>

              <!-- Realtime Variance Box -->
              <div
                class="p-3.5 rounded-2xl border flex items-center justify-between text-sm font-bold"
                :class="
                  liveVariance === 0
                    ? 'bg-green-50 border-green-200 text-green-700'
                    : liveVariance > 0
                      ? 'bg-amber-50 border-amber-200 text-amber-800'
                      : 'bg-red-50 border-red-200 text-red-700'
                "
              >
                <span>
                  Selisih Kas ({{ liveVariance === 0 ? 'Pas' : liveVariance > 0 ? 'Lebih' : 'Kurang' }})
                </span>
                <span class="text-base pos-num">{{ liveVariance > 0 ? '+' : '' }}{{ formatIDR(liveVariance) }}</span>
              </div>
            </div>

            <!-- Bagian 2: Verifikasi Non-Tunai (EDC & QRIS) -->
            <div class="space-y-2.5 pt-4 border-t border-slate-100">
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                <QrCode class="w-3.5 h-3.5 text-indigo-600" /> 2. Verifikasi Non-Tunai (EDC &amp; QRIS)
              </p>

              <div class="rounded-2xl border border-slate-200/80 bg-slate-50/70 p-3.5 space-y-2 text-xs">
                <div class="flex items-center justify-between">
                  <span class="text-slate-600 flex items-center gap-1.5">
                    <QrCode class="w-3.5 h-3.5 text-indigo-500" /> QRIS
                    <span class="text-[11px] text-slate-400 pos-num">({{ activeSummary.non_cash_breakdown.qris_count }} trx)</span>
                  </span>
                  <span class="font-bold text-slate-900 pos-num">{{ formatIDR(activeSummary.non_cash_breakdown.qris_total) }}</span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-600 flex items-center gap-1.5">
                    <Building2 class="w-3.5 h-3.5 text-sky-500" /> Transfer Bank
                    <span class="text-[11px] text-slate-400 pos-num">({{ activeSummary.non_cash_breakdown.transfer_count }} trx)</span>
                  </span>
                  <span class="font-bold text-slate-900 pos-num">{{ formatIDR(activeSummary.non_cash_breakdown.transfer_total) }}</span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-600 flex items-center gap-1.5">
                    <CreditCard class="w-3.5 h-3.5 text-violet-500" /> Kartu Debit/Kredit
                    <span class="text-[11px] text-slate-400 pos-num">({{ activeSummary.non_cash_breakdown.card_count }} trx)</span>
                  </span>
                  <span class="font-bold text-slate-900 pos-num">{{ formatIDR(activeSummary.non_cash_breakdown.card_total) }}</span>
                </div>
                <div
                  v-if="activeSummary.non_cash_breakdown.other_non_cash_total > 0"
                  class="flex items-center justify-between"
                >
                  <span class="text-slate-600 flex items-center gap-1.5">
                    <Layers class="w-3.5 h-3.5 text-slate-500" /> Non-Tunai Lainnya
                    <span class="text-[11px] text-slate-400 pos-num">({{ activeSummary.non_cash_breakdown.other_non_cash_count }} trx)</span>
                  </span>
                  <span class="font-bold text-slate-900 pos-num">{{ formatIDR(activeSummary.non_cash_breakdown.other_non_cash_total) }}</span>
                </div>
                <div
                  v-if="activeSummary.non_cash_refund_total > 0"
                  class="flex items-center justify-between text-red-600"
                >
                  <span>− Retur Non-Tunai</span>
                  <span class="font-bold pos-num">-{{ formatIDR(activeSummary.non_cash_refund_total) }}</span>
                </div>
                <div class="flex items-center justify-between pt-2 border-t border-slate-200/80">
                  <span class="font-semibold text-slate-700">Subtotal Non-Tunai</span>
                  <span class="font-bold text-slate-900 pos-num">{{ formatIDR(activeSummary.non_cash_sales_total) }}</span>
                </div>
                <div class="flex items-center justify-between pt-2 border-t border-slate-200/80 text-sm">
                  <span class="font-bold text-indigo-800">
                    Total Omzet Shift
                    <span class="text-[11px] font-medium text-indigo-600 pos-num">({{ activeSummary.transaction_count }} trx)</span>
                  </span>
                  <span class="font-extrabold text-indigo-700 pos-num">{{ formatIDR(activeSummary.total_sales_net) }}</span>
                </div>
              </div>

              <div class="flex items-start gap-2 p-2.5 rounded-xl bg-amber-50/90 border border-amber-200/80 text-amber-800 text-[11px] leading-relaxed">
                <ShieldCheck class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                <span>Pastikan total settlement mesin EDC &amp; notifikasi QRIS sesuai dengan angka di atas sebelum menutup shift.</span>
              </div>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan Penutupan (Opsional)</label>
              <textarea
                v-model="closeForm.notes"
                rows="2"
                placeholder="Catatan selisih atau serah terima..."
                class="field-input"
              />
            </div>
          </div>

          <div class="px-5 py-3.5 border-t border-slate-200/80 bg-slate-50/80 flex justify-end gap-2 shrink-0">
            <AppButton variant="secondary" @click="showCloseModal = false">Batal</AppButton>
            <AppButton type="submit" variant="danger" :loading="closeForm.submitting">
              Finalisasi Tutup Shift
            </AppButton>
          </div>
        </form>
      </div>
    </Teleport>
  </div>
</template>
