<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  Printer,
  Eye,
  Ban,
  PlayCircle,
  Trash2,
  RotateCcw,
  ShieldAlert,
  Receipt,
  AlertTriangle,
  KeyRound,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import type { TransactionRecord } from '../../stores/pos';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';
import ConfirmPinModal from '../../components/ui/ConfirmPinModal.vue';
import ReceiptPrintModal from '../pos/ReceiptPrintModal.vue';
import ReturnModal from './ReturnModal.vue';

const auth = useAuthStore();
const router = useRouter();
const toast = useToast();

const activeTab = ref<'transactions' | 'returns'>('transactions');
const activeDatePreset = ref<'today' | '7d' | 'month' | 'all'>('all');

const loading = ref(true);
const transactions = ref<TransactionRecord[]>([]);
const pagination = reactive({ current_page: 1, last_page: 1, total: 0, per_page: 20 });

const loadingReturns = ref(false);
const returnsList = ref<any[]>([]);
const returnsPagination = reactive({ current_page: 1, last_page: 1, total: 0, per_page: 20 });
const returnFilters = reactive({ search: '', date_from: '', date_to: '', refund_method: '' });

const filterOptions = reactive({
  cashiers: [] as Array<{ id: number; name: string }>,
  payment_methods: [] as Array<{ id: number; code: string; name: string; type: string }>,
});

const filters = reactive({
  search: '',
  date_from: '',
  date_to: '',
  cashier_id: '',
  payment_method: '',
  status: '',
});

const selectedTx = ref<TransactionRecord | null>(null);
const loadingDetail = ref(false);

const showReceiptModal = ref(false);
const receiptTx = ref<TransactionRecord | null>(null);
const showReturnModal = ref(false);

// Void Flow (uses ConfirmPinModal when cashier lacks transactions.void)
const showVoidForm = ref(false);
const showVoidPinModal = ref(false);
const voidForm = reactive({
  reason: '',
  submitting: false,
  error: '',
});

// Delete Held Confirmation Modal
const deleteHoldTarget = ref<TransactionRecord | null>(null);
const deletingHold = ref(false);

const formatIDR = (val: string | number | undefined | null) =>
  new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: auth.user?.store?.currency || 'IDR',
    maximumFractionDigits: 0,
  }).format(Number(val) || 0);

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

const formatQty = (val: string | number) => {
  const num = Number(val) || 0;
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, '');
};

function refundMethodLabel(method: string) {
  const map: Record<string, string> = {
    cash: 'Tunai',
    transfer: 'Transfer Bank',
    qris: 'QRIS',
    card: 'Kartu',
    store_credit: 'Store Credit',
  };
  return map[method] || method;
}

function applyDatePreset(preset: 'today' | '7d' | 'month' | 'all') {
  activeDatePreset.value = preset;
  const now = new Date();
  const toStr = (d: Date) => d.toISOString().slice(0, 10);

  if (preset === 'today') {
    const t = toStr(now);
    filters.date_from = t;
    filters.date_to = t;
  } else if (preset === '7d') {
    const start = new Date(now);
    start.setDate(start.getDate() - 6);
    filters.date_from = toStr(start);
    filters.date_to = toStr(now);
  } else if (preset === 'month') {
    const start = new Date(now.getFullYear(), now.getMonth(), 1);
    filters.date_from = toStr(start);
    filters.date_to = toStr(now);
  } else {
    filters.date_from = '';
    filters.date_to = '';
  }
  loadTransactions(1);
}

async function loadFilterOptions() {
  try {
    const { data } = await http.get('/transactions/filters');
    filterOptions.cashiers = data.cashiers ?? [];
    filterOptions.payment_methods = data.payment_methods ?? [];
  } catch {
    // ignore
  }
}

async function loadTransactions(page = 1) {
  loading.value = true;
  try {
    const { data } = await http.get('/transactions', {
      params: {
        page,
        per_page: pagination.per_page,
        search: filters.search || undefined,
        date_from: filters.date_from || undefined,
        date_to: filters.date_to || undefined,
        cashier_id: filters.cashier_id || undefined,
        payment_method: filters.payment_method || undefined,
        status: filters.status || undefined,
      },
    });
    transactions.value = data.data ?? [];
    pagination.current_page = data.current_page ?? 1;
    pagination.last_page = data.last_page ?? 1;
    pagination.total = data.total ?? 0;
  } catch {
    toast.error('Gagal memuat riwayat transaksi.');
  } finally {
    loading.value = false;
  }
}

async function loadReturns(page = 1) {
  loadingReturns.value = true;
  try {
    const { data } = await http.get('/returns', {
      params: {
        page,
        per_page: returnsPagination.per_page,
        search: returnFilters.search || undefined,
        date_from: returnFilters.date_from || undefined,
        date_to: returnFilters.date_to || undefined,
        refund_method: returnFilters.refund_method || undefined,
      },
    });
    returnsList.value = data.data ?? [];
    returnsPagination.current_page = data.current_page ?? 1;
    returnsPagination.last_page = data.last_page ?? 1;
    returnsPagination.total = data.total ?? 0;
  } catch {
    toast.error('Gagal memuat riwayat retur.');
  } finally {
    loadingReturns.value = false;
  }
}

function switchTab(tab: 'transactions' | 'returns') {
  activeTab.value = tab;
  if (tab === 'returns' && returnsList.value.length === 0) {
    loadReturns(1);
  }
}

function resetFilters() {
  activeDatePreset.value = 'all';
  Object.assign(filters, {
    search: '',
    date_from: '',
    date_to: '',
    cashier_id: '',
    payment_method: '',
    status: '',
  });
  loadTransactions(1);
}

function resetReturnFilters() {
  Object.assign(returnFilters, { search: '', date_from: '', date_to: '', refund_method: '' });
  loadReturns(1);
}

async function openDetail(txId: number) {
  loadingDetail.value = true;
  showVoidForm.value = false;
  voidForm.reason = '';
  voidForm.error = '';

  try {
    const { data } = await http.get(`/transactions/${txId}`);
    selectedTx.value = data.data;
  } catch {
    toast.error('Gagal memuat detail transaksi.');
  } finally {
    loadingDetail.value = false;
  }
}

function openReprint(tx: TransactionRecord) {
  receiptTx.value = tx;
  showReceiptModal.value = true;
}

async function quickReprint(txId: number) {
  try {
    const { data } = await http.get(`/transactions/${txId}`);
    receiptTx.value = data.data;
    showReceiptModal.value = true;
  } catch {
    toast.error('Gagal memuat data struk.');
  }
}

function resumeHeldTransaction(txId: number) {
  router.push({ path: '/pos', query: { resume: String(txId) } });
}

async function confirmDeleteHold() {
  if (!deleteHoldTarget.value) return;
  deletingHold.value = true;
  try {
    await http.delete(`/transactions/${deleteHoldTarget.value.id}`);
    toast.success(`Transaksi hold ${deleteHoldTarget.value.invoice_number} dihapus.`);
    deleteHoldTarget.value = null;
    selectedTx.value = null;
    await loadTransactions(pagination.current_page);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus transaksi tertahan.');
  } finally {
    deletingHold.value = false;
  }
}

function handleVoidTrigger() {
  voidForm.error = '';
  if (voidForm.reason.trim().length < 3) {
    voidForm.error = 'Alasan pembatalan wajib diisi minimal 3 karakter.';
    return;
  }
  if (auth.can('transactions.void')) {
    executeVoid();
  } else {
    showVoidPinModal.value = true;
  }
}

async function executeVoid(supervisorPin?: string) {
  if (!selectedTx.value) return;
  voidForm.submitting = true;
  voidForm.error = '';
  try {
    const { data } = await http.post(`/transactions/${selectedTx.value.id}/void`, {
      reason: voidForm.reason.trim(),
      supervisor_pin: supervisorPin || undefined,
    });
    selectedTx.value = data.data;
    showVoidForm.value = false;
    showVoidPinModal.value = false;
    voidForm.reason = '';
    toast.success(`Transaksi ${data.data.invoice_number} dibatalkan (Void) & stok dikembalikan.`);
    await loadTransactions(pagination.current_page);
  } catch (err: any) {
    voidForm.error = err.response?.data?.message || 'Gagal membatalkan transaksi.';
    if (!showVoidPinModal.value) {
      toast.error(voidForm.error);
    }
  } finally {
    voidForm.submitting = false;
  }
}

async function handleReturnCompleted(salesReturn: any) {
  showReturnModal.value = false;
  toast.success(`Retur ${salesReturn.return_number} diproses (Refund ${formatIDR(salesReturn.total_refund)}).`);
  if (selectedTx.value) {
    await openDetail(selectedTx.value.id);
  }
  await Promise.all([loadTransactions(pagination.current_page), loadReturns(1)]);
}

onMounted(async () => {
  await Promise.all([loadFilterOptions(), loadTransactions(1)]);
});
</script>

<template>
  <div class="space-y-5">
    <!-- Tabs + Date Presets -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70">
        <button
          type="button"
          @click="switchTab('transactions')"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="activeTab === 'transactions' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <Receipt class="w-3.5 h-3.5" /> Riwayat Transaksi
        </button>
        <button
          type="button"
          @click="switchTab('returns')"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="activeTab === 'returns' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <RotateCcw class="w-3.5 h-3.5" /> Riwayat Retur
        </button>
      </div>

      <!-- Quick Date Presets -->
      <div v-if="activeTab === 'transactions'" class="flex items-center gap-1.5 flex-wrap">
        <button
          v-for="preset in [
            { key: 'today', label: 'Hari Ini' },
            { key: '7d', label: '7 Hari' },
            { key: 'month', label: 'Bulan Ini' },
            { key: 'all', label: 'Semua' },
          ]"
          :key="preset.key"
          type="button"
          @click="applyDatePreset(preset.key as any)"
          class="px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors cursor-pointer"
          :class="
            activeDatePreset === preset.key
              ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
              : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'
          "
        >
          {{ preset.label }}
        </button>
      </div>
    </div>

    <!-- TAB 1: RIWAYAT TRANSAKSI -->
    <DataTableShell
      v-if="activeTab === 'transactions'"
      v-model:search="filters.search"
      search-placeholder="Cari no. invoice atau nama pelanggan..."
      :loading="loading"
      :empty="transactions.length === 0"
      empty-title="Tidak ada transaksi ditemukan"
      empty-description="Ubah rentang tanggal atau kriteria filter untuk melihat riwayat transaksi."
      :page="pagination.current_page"
      :last-page="pagination.last_page"
      :total="pagination.total"
      @search="loadTransactions(1)"
      @page-change="loadTransactions"
    >
      <template #filters>
        <input
          v-model="filters.date_from"
          type="date"
          aria-label="Tanggal Mulai"
          @change="activeDatePreset = 'all'; loadTransactions(1)"
          class="field-input h-10 w-auto text-xs"
        />
        <input
          v-model="filters.date_to"
          type="date"
          aria-label="Tanggal Selesai"
          @change="activeDatePreset = 'all'; loadTransactions(1)"
          class="field-input h-10 w-auto text-xs"
        />
        <select v-model="filters.status" @change="loadTransactions(1)" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Status</option>
          <option value="completed">Selesai</option>
          <option value="held">Hold</option>
          <option value="partial_return">Retur Sebagian</option>
          <option value="returned">Diretur</option>
          <option value="voided">Void</option>
        </select>
        <select v-model="filters.payment_method" @change="loadTransactions(1)" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Pembayaran</option>
          <option v-for="m in filterOptions.payment_methods" :key="m.id" :value="m.code">{{ m.name }}</option>
        </select>
        <select v-model="filters.cashier_id" @change="loadTransactions(1)" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Kasir</option>
          <option v-for="c in filterOptions.cashiers" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
      </template>

      <template #actions>
        <AppButton variant="ghost" size="sm" @click="resetFilters">
          <RotateCcw class="w-3.5 h-3.5" /> Reset
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-slate-500 text-xs uppercase tracking-wider border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Invoice</th>
            <th class="px-4 py-3.5 font-semibold">Waktu</th>
            <th class="px-4 py-3.5 font-semibold">Kasir & Pelanggan</th>
            <th class="px-4 py-3.5 font-semibold">Pembayaran</th>
            <th class="px-4 py-3.5 font-semibold text-right">Total</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr
            v-for="tx in transactions"
            :key="tx.id"
            @click="openDetail(tx.id)"
            class="hover:bg-slate-50/80 transition-colors cursor-pointer"
          >
            <td class="px-4 py-3 whitespace-nowrap">
              <p class="font-mono font-bold text-slate-900">{{ tx.invoice_number }}</p>
              <p class="text-xs text-slate-400 pos-num">{{ tx.items?.length ?? 0 }} item</p>
            </td>
            <td class="px-4 py-3 text-slate-500 whitespace-nowrap text-xs pos-num">
              {{ formatDateTime(tx.completed_at || tx.created_at) }}
            </td>
            <td class="px-4 py-3">
              <p class="font-semibold text-slate-800">{{ tx.cashier?.name || '—' }}</p>
              <p class="text-xs text-slate-500">{{ tx.customer_name || tx.customer?.name || 'Pelanggan Umum' }}</p>
            </td>
            <td class="px-4 py-3">
              <div v-if="tx.payments && tx.payments.length > 0" class="flex flex-wrap gap-1">
                <span
                  v-for="p in tx.payments"
                  :key="p.id"
                  class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 text-xs font-medium"
                >
                  {{ p.method_name }}
                </span>
              </div>
              <span v-else class="text-xs text-slate-400">—</span>
            </td>
            <td class="px-4 py-3 text-right font-bold text-slate-900 whitespace-nowrap pos-num">
              {{ formatIDR(tx.grand_total) }}
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <StatusBadge :status="tx.status" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap" @click.stop>
              <div class="inline-flex items-center gap-1">
                <button
                  type="button"
                  @click="openDetail(tx.id)"
                  class="p-2 rounded-lg text-slate-500 hover:bg-indigo-50 hover:text-indigo-600 cursor-pointer"
                  title="Detail Transaksi"
                >
                  <Eye class="w-4 h-4" />
                </button>
                <button
                  v-if="tx.status !== 'held'"
                  type="button"
                  @click="quickReprint(tx.id)"
                  class="p-2 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900 cursor-pointer"
                  title="Cetak Ulang Struk"
                >
                  <Printer class="w-4 h-4" />
                </button>
                <button
                  v-if="tx.status === 'held' && auth.can('pos.access')"
                  type="button"
                  @click="resumeHeldTransaction(tx.id)"
                  class="p-2 rounded-lg text-amber-600 hover:bg-amber-50 cursor-pointer"
                  title="Lanjutkan di Kasir"
                >
                  <PlayCircle class="w-4 h-4" />
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- TAB 2: RIWAYAT RETUR -->
    <DataTableShell
      v-else
      v-model:search="returnFilters.search"
      search-placeholder="Cari nomor retur atau invoice..."
      :loading="loadingReturns"
      :empty="returnsList.length === 0"
      empty-title="Belum ada catatan retur"
      empty-description="Retur barang yang diproses dari detail transaksi akan tampil di sini."
      :page="returnsPagination.current_page"
      :last-page="returnsPagination.last_page"
      :total="returnsPagination.total"
      @search="loadReturns(1)"
      @page-change="loadReturns"
    >
      <template #filters>
        <input v-model="returnFilters.date_from" type="date" @change="loadReturns(1)" class="field-input h-10 w-auto text-xs" />
        <input v-model="returnFilters.date_to" type="date" @change="loadReturns(1)" class="field-input h-10 w-auto text-xs" />
        <select v-model="returnFilters.refund_method" @change="loadReturns(1)" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Metode Refund</option>
          <option value="cash">Tunai</option>
          <option value="transfer">Transfer Bank</option>
          <option value="qris">QRIS</option>
          <option value="card">Kartu</option>
          <option value="store_credit">Store Credit</option>
        </select>
      </template>

      <template #actions>
        <AppButton variant="ghost" size="sm" @click="resetReturnFilters">
          <RotateCcw class="w-3.5 h-3.5" /> Reset
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">No. Retur & Invoice</th>
            <th class="px-4 py-3.5 font-semibold">Waktu</th>
            <th class="px-4 py-3.5 font-semibold">Item Diretur</th>
            <th class="px-4 py-3.5 font-semibold">Alasan & Otorisasi</th>
            <th class="px-4 py-3.5 font-semibold">Metode</th>
            <th class="px-4 py-3.5 font-semibold text-right">Total Refund</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="ret in returnsList" :key="ret.id" class="hover:bg-slate-50/80">
            <td class="px-4 py-3 whitespace-nowrap">
              <p class="font-mono font-bold text-slate-900">{{ ret.return_number }}</p>
              <button
                v-if="ret.transaction"
                type="button"
                @click="openDetail(ret.transaction.id)"
                class="text-xs text-indigo-600 hover:underline font-mono cursor-pointer"
              >
                {{ ret.transaction.invoice_number }}
              </button>
            </td>
            <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">
              {{ formatDateTime(ret.returned_at) }}
            </td>
            <td class="px-4 py-3 text-xs space-y-1">
              <div v-for="item in ret.items" :key="item.id">
                <span class="font-semibold text-slate-800">
                  {{ item.transaction_item?.product_name || item.product?.name }}
                </span>
                <span class="text-slate-500">
                  ({{ formatQty(item.quantity) }} • {{ item.restock ? 'Restock' : 'Non-restock' }} • {{ item.condition }})
                </span>
              </div>
            </td>
            <td class="px-4 py-3 text-xs">
              <p class="font-semibold text-slate-800">{{ ret.reason }}</p>
              <p class="text-slate-500 mt-0.5">
                Diproses: {{ ret.processed_by?.name || '—' }} • Disetujui: {{ ret.approved_by?.name || '—' }}
              </p>
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <span class="px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-xs font-semibold">
                {{ refundMethodLabel(ret.refund_method) }}
              </span>
            </td>
            <td class="px-4 py-3 text-right font-bold text-red-600 whitespace-nowrap pos-num">
              -{{ formatIDR(ret.total_refund) }}
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- SLIDE-OVER DETAIL TRANSAKSI -->
    <SlideOverDrawer
      :show="Boolean(selectedTx || loadingDetail)"
      :title="selectedTx?.invoice_number || 'Detail Transaksi'"
      :subtitle="selectedTx ? `${formatDateTime(selectedTx.completed_at || selectedTx.created_at)} • Kasir: ${selectedTx.cashier?.name || '-'}` : 'Memuat data...'"
      width="xl"
      @close="selectedTx = null"
    >
      <template #badge>
        <StatusBadge v-if="selectedTx" :status="selectedTx.status" />
      </template>

      <div v-if="loadingDetail" class="space-y-3 animate-pulse">
        <div class="h-16 rounded-2xl bg-slate-100" />
        <div class="h-44 rounded-2xl bg-slate-100" />
        <div class="h-28 rounded-2xl bg-slate-100" />
      </div>

      <div v-else-if="selectedTx" class="space-y-5">
        <!-- Void Info Banner -->
        <div v-if="selectedTx.status === 'voided'" class="p-4 rounded-2xl bg-red-50 border border-red-200 text-xs text-red-800 space-y-1">
          <p class="font-bold">Transaksi Dibatalkan (Void)</p>
          <p>Alasan: {{ selectedTx.void_reason || '—' }}</p>
          <p>Diotorisasi oleh: {{ selectedTx.voided_by?.name || '—' }} • {{ formatDateTime(selectedTx.voided_at) }}</p>
        </div>

        <!-- Customer & Branch Metadata -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
          <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80">
            <p class="text-slate-500">Pelanggan</p>
            <p class="font-bold text-slate-900 mt-0.5">{{ selectedTx.customer_name || selectedTx.customer?.name || 'Pelanggan Umum' }}</p>
            <p v-if="selectedTx.customer?.phone" class="text-slate-500 pos-num mt-0.5">{{ selectedTx.customer.phone }}</p>
          </div>
          <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80">
            <p class="text-slate-500">Cabang</p>
            <p class="font-bold text-slate-900 mt-0.5">{{ selectedTx.branch?.name || '—' }}</p>
            <p v-if="selectedTx.notes" class="text-slate-500 mt-0.5">Catatan: {{ selectedTx.notes }}</p>
          </div>
        </div>

        <!-- Items Breakdown -->
        <div>
          <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500 mb-2">Rincian Item</h4>
          <div class="border border-slate-200/80 rounded-xl overflow-hidden">
            <table class="w-full text-xs text-left">
              <thead class="bg-slate-50 text-slate-500 border-b border-slate-200/80">
                <tr>
                  <th class="px-3 py-2.5 font-semibold">Item</th>
                  <th class="px-3 py-2.5 font-semibold text-right">Qty</th>
                  <th class="px-3 py-2.5 font-semibold text-right">Harga</th>
                  <th class="px-3 py-2.5 font-semibold text-right">Diskon</th>
                  <th class="px-3 py-2.5 font-semibold text-right">Subtotal</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="item in selectedTx.items" :key="item.id">
                  <td class="px-3 py-2.5">
                    <p class="font-semibold text-slate-900">
                      {{ item.product_name }}
                      <span v-if="item.variant_name" class="text-indigo-600">({{ item.variant_name }})</span>
                    </p>
                    <p class="text-[11px] text-slate-400 font-mono">
                      {{ item.sku }}
                      <span v-if="Number(item.conversion_factor) > 1" class="font-sans">
                        • {{ formatQty(item.base_quantity) }} satuan dasar
                      </span>
                    </p>
                    <p v-if="item.notes" class="text-[11px] italic text-slate-500">* {{ item.notes }}</p>
                  </td>
                  <td class="px-3 py-2.5 text-right whitespace-nowrap pos-num">
                    {{ formatQty(item.quantity) }} {{ item.unit_name || 'pcs' }}
                  </td>
                  <td class="px-3 py-2.5 text-right whitespace-nowrap pos-num">{{ formatIDR(item.unit_price) }}</td>
                  <td class="px-3 py-2.5 text-right whitespace-nowrap text-green-700 pos-num">
                    {{ Number(item.discount_amount) > 0 ? `-${formatIDR(item.discount_amount)}` : '—' }}
                  </td>
                  <td class="px-3 py-2.5 text-right font-bold text-slate-900 whitespace-nowrap pos-num">
                    {{ formatIDR(item.subtotal) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Riwayat Retur Pada Transaksi Ini -->
        <div v-if="selectedTx.returns && selectedTx.returns.length > 0" class="p-4 rounded-2xl bg-amber-50/70 border border-amber-200 space-y-2">
          <h4 class="text-xs font-bold uppercase tracking-wider text-amber-900">Riwayat Retur</h4>
          <div v-for="ret in selectedTx.returns" :key="ret.id" class="text-xs flex items-center justify-between gap-2 border-t border-amber-200/70 pt-2">
            <div>
              <p class="font-mono font-bold text-amber-950">{{ ret.return_number }} ({{ refundMethodLabel(ret.refund_method) }})</p>
              <p class="text-amber-800">{{ ret.reason }} • {{ formatDateTime(ret.returned_at) }}</p>
            </div>
            <span class="font-bold text-red-700 whitespace-nowrap pos-num">-{{ formatIDR(ret.total_refund) }}</span>
          </div>
        </div>

        <!-- Totals & Payments -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
          <div class="p-4 rounded-2xl border border-slate-200/80 space-y-2">
            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500">Pembayaran</h4>
            <div v-if="!selectedTx.payments?.length" class="text-xs text-slate-400">Belum ada pembayaran.</div>
            <div v-else class="space-y-1.5 text-xs">
              <div v-for="p in selectedTx.payments" :key="p.id" class="flex justify-between gap-2">
                <div>
                  <p class="font-semibold text-slate-800">{{ p.method_name }}</p>
                  <p v-if="p.reference_number" class="text-[11px] text-slate-400 font-mono">Ref: {{ p.reference_number }}</p>
                </div>
                <span class="font-bold text-slate-900 pos-num">{{ formatIDR(p.amount) }}</span>
              </div>
              <div class="pt-2 border-t border-slate-100 flex justify-between font-bold text-green-700 pos-num">
                <span>Kembalian</span>
                <span>{{ formatIDR(selectedTx.change_amount) }}</span>
              </div>
            </div>
          </div>

          <div class="p-4 rounded-2xl border border-slate-200/80 bg-slate-50/70 space-y-1.5 text-xs">
            <div class="flex justify-between text-slate-600 pos-num">
              <span>Subtotal</span>
              <span>{{ formatIDR(selectedTx.subtotal) }}</span>
            </div>
            <div v-if="Number(selectedTx.discount_amount) > 0" class="flex justify-between text-green-700 pos-num">
              <span>Diskon Transaksi</span>
              <span>-{{ formatIDR(selectedTx.discount_amount) }}</span>
            </div>
            <div v-if="Number(selectedTx.tax_amount) > 0" class="flex justify-between text-slate-600 pos-num">
              <span>
                {{ selectedTx.tax_label || 'Pajak' }} ({{ Number(selectedTx.tax_rate) }}%{{
                  selectedTx.tax_inclusive ? ' incl.' : ''
                }})
              </span>
              <span>{{ formatIDR(selectedTx.tax_amount) }}</span>
            </div>
            <div class="flex justify-between pt-2.5 border-t border-slate-200 text-base font-bold text-slate-900 pos-num">
              <span>Grand Total</span>
              <span class="text-indigo-600">{{ formatIDR(selectedTx.grand_total) }}</span>
            </div>
          </div>
        </div>

        <!-- Inline Void Reason Panel -->
        <form
          v-if="showVoidForm && selectedTx.status === 'completed'"
          @submit.prevent="handleVoidTrigger"
          class="p-4 rounded-2xl border border-red-200 bg-red-50/70 space-y-3"
        >
          <div class="flex items-center gap-2 text-red-800">
            <ShieldAlert class="w-4 h-4 shrink-0" />
            <h4 class="text-sm font-bold">Konfirmasi Pembatalan (Void Transaksi)</h4>
          </div>
          <p class="text-xs text-red-700">
            Stok produk otomatis dikembalikan ke cabang dan tercatat di audit log.
          </p>

          <div v-if="voidForm.error && !showVoidPinModal" class="p-2.5 rounded-xl bg-white border border-red-300 text-red-700 text-xs font-medium">
            {{ voidForm.error }}
          </div>

          <div>
            <label class="block text-xs font-semibold text-red-900 mb-1">Alasan Pembatalan *</label>
            <input
              v-model="voidForm.reason"
              required
              minlength="3"
              placeholder="Mis. Pelanggan batal / salah input item"
              class="field-input bg-white border-red-300 focus:border-red-500"
            />
          </div>

          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" size="sm" @click="showVoidForm = false">Batal</AppButton>
            <AppButton type="submit" variant="danger" size="sm" :loading="voidForm.submitting">
              <KeyRound v-if="!auth.can('transactions.void')" class="w-3.5 h-3.5" />
              {{ auth.can('transactions.void') ? 'Konfirmasi Void' : 'Otorisasi PIN Supervisor' }}
            </AppButton>
          </div>
        </form>
      </div>

      <template v-if="selectedTx" #footer>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex items-center gap-2 flex-wrap">
            <AppButton
              v-if="selectedTx.status === 'completed' && !showVoidForm && auth.can('pos.access')"
              variant="secondary"
              size="sm"
              class="!text-red-600 !border-red-200 hover:!bg-red-50"
              @click="showVoidForm = true"
            >
              <Ban class="w-3.5 h-3.5" /> Void
            </AppButton>

            <AppButton
              v-if="(selectedTx.status === 'completed' || selectedTx.status === 'partial_return') && auth.can('pos.access')"
              variant="secondary"
              size="sm"
              class="!text-amber-800 !border-amber-200 !bg-amber-50 hover:!bg-amber-100"
              @click="showReturnModal = true"
            >
              <RotateCcw class="w-3.5 h-3.5" /> Retur
            </AppButton>

            <AppButton
              v-if="selectedTx.status === 'held' && auth.can('pos.access')"
              variant="secondary"
              size="sm"
              class="!text-red-600 !border-red-200 hover:!bg-red-50"
              @click="deleteHoldTarget = selectedTx"
            >
              <Trash2 class="w-3.5 h-3.5" /> Hapus Hold
            </AppButton>
          </div>

          <div class="flex items-center gap-2">
            <AppButton
              v-if="selectedTx.status === 'held' && auth.can('pos.access')"
              variant="primary"
              size="sm"
              @click="resumeHeldTransaction(selectedTx.id)"
            >
              <PlayCircle class="w-3.5 h-3.5" /> Lanjutkan di Kasir
            </AppButton>

            <AppButton
              v-if="selectedTx.status !== 'held'"
              variant="primary"
              size="sm"
              @click="openReprint(selectedTx)"
            >
              <Printer class="w-3.5 h-3.5" /> Cetak Ulang Struk
            </AppButton>
          </div>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- PIN Supervisor Modal untuk Void -->
    <ConfirmPinModal
      :show="showVoidPinModal"
      title="PIN Supervisor — Void Transaksi"
      description="Masukkan PIN Owner atau Supervisor untuk menyetujui pembatalan transaksi ini."
      :max-length="6"
      :min-length="4"
      :loading="voidForm.submitting"
      :error="voidForm.error"
      @close="showVoidPinModal = false"
      @confirm="executeVoid"
    />

    <!-- Delete Hold Modal -->
    <Teleport to="body">
      <div
        v-if="deleteHoldTarget"
        @click.self="deleteHoldTarget = null"
        class="fixed inset-0 z-[60] bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Hapus Transaksi Hold?</h3>
              <p class="text-xs text-slate-500 mt-1">
                Draft <strong class="font-mono text-slate-800">{{ deleteHoldTarget.invoice_number }}</strong> akan dihapus permanen.
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-2">
            <AppButton variant="secondary" size="sm" @click="deleteHoldTarget = null">Batal</AppButton>
            <AppButton variant="danger" size="sm" :loading="deletingHold" @click="confirmDeleteHold">Ya, Hapus</AppButton>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Return Modal -->
    <ReturnModal
      :show="showReturnModal"
      :transaction="selectedTx"
      @close="showReturnModal = false"
      @returned="handleReturnCompleted"
    />

    <!-- Receipt Print Modal -->
    <ReceiptPrintModal
      :show="showReceiptModal"
      :transaction="receiptTx"
      @close="showReceiptModal = false"
    />
  </div>
</template>
