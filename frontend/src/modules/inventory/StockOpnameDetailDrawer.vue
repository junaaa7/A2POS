<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  AlertTriangle,
  CheckCircle2,
  Download,
  EyeOff,
  FileText,
  Loader2,
  Printer,
  Trash2,
  XCircle,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';
import {
  QUICK_DISCREPANCY_REASONS,
  exportStockOpnameCsv,
  formatOpnameDateTime,
  formatQty,
  formatRp,
  formatSignedQty,
  printBeritaAcara,
  type StockOpnameDetail,
} from '../../utils/stockOpnamePrint';

const props = defineProps<{
  show: boolean;
  opnameId: number | null;
  isOwner: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'updated'): void;
  (e: 'stock-applied'): void;
  (e: 'open-draft', id: number): void;
}>();

const auth = useAuthStore();
const toast = useToast();

const loading = ref(false);
const detail = ref<StockOpnameDetail | null>(null);
const itemFilter = ref<'all' | 'counted' | 'discrepancy'>('all');

// Owner inline notes editing during pending_approval review (useful for Blind Count)
const ownerItemNotes = reactive<Record<number, string>>({});

// Modals
const showApproveModal = ref(false);
const showRejectModal = ref(false);
const showCancelModal = ref(false);
const rejectionReason = ref('');
const actionBusy = ref(false);
const actionError = ref('');

const canOwnerReview = computed(
  () => props.isOwner && detail.value?.status === 'pending_approval'
);

const scopeLabel = computed(() => {
  if (!detail.value) return '—';
  if (detail.value.scope_type === 'category' && detail.value.category?.name) {
    return `Kategori: ${detail.value.category.name}`;
  }
  return 'Semua Produk Cabang';
});

const filteredItems = computed(() => {
  if (!detail.value) return [];
  return detail.value.items.filter((item) => {
    if (itemFilter.value === 'counted') {
      return item.physical_qty !== null;
    }
    if (itemFilter.value === 'discrepancy') {
      return item.difference_qty !== null && Number(item.difference_qty) !== 0;
    }
    return true;
  });
});

async function loadDetail() {
  if (!props.opnameId) return;
  loading.value = true;
  actionError.value = '';
  itemFilter.value = 'all';
  try {
    const { data } = await http.get(`/inventory/stock-opnames/${props.opnameId}`);
    detail.value = data.data as StockOpnameDetail;
    for (const k of Object.keys(ownerItemNotes)) {
      delete ownerItemNotes[Number(k)];
    }
    for (const item of detail.value.items) {
      ownerItemNotes[item.id] = item.notes ?? '';
    }
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memuat detail Stock Opname.');
    emit('close');
  } finally {
    loading.value = false;
  }
}

watch(
  () => [props.show, props.opnameId] as const,
  ([isOpen, id]) => {
    if (isOpen && id) {
      showApproveModal.value = false;
      showRejectModal.value = false;
      showCancelModal.value = false;
      rejectionReason.value = '';
      void loadDetail();
    } else if (!isOpen) {
      detail.value = null;
    }
  },
  { immediate: true }
);

function handlePrintBeritaAcara() {
  if (!detail.value || detail.value.blind_masked) return;
  const storeName = auth.user?.store?.name || auth.user?.tenant?.name || 'Toko';
  const storeAddress = auth.user?.store?.address || '';
  const branchName = detail.value.branch?.name || auth.user?.branch?.name || 'Cabang Utama';
  const ok = printBeritaAcara(detail.value, storeName, storeAddress, branchName);
  if (!ok) {
    toast.warning('Popup cetak diblokir browser. Izinkan popup untuk mencetak Berita Acara.');
  }
}

function handleExportCsv() {
  if (!detail.value || detail.value.blind_masked) return;
  exportStockOpnameCsv(detail.value);
  toast.success(`File CSV ${detail.value.opname_number} berhasil diunduh.`);
}

async function confirmApprove() {
  if (!detail.value) return;
  actionBusy.value = true;
  actionError.value = '';
  try {
    const itemNotesPayload = detail.value.items
      .filter((item) => item.difference_qty !== null && Number(item.difference_qty) !== 0)
      .map((item) => ({
        id: item.id,
        notes: (ownerItemNotes[item.id] ?? '').trim() || null,
      }));

    const { data } = await http.post(`/inventory/stock-opnames/${detail.value.id}/approve`, {
      item_notes: itemNotesPayload,
    });
    detail.value = data.data as StockOpnameDetail;
    showApproveModal.value = false;
    toast.success(`Stock Opname ${detail.value.opname_number} disetujui & stok cabang diperbarui.`);
    emit('updated');
    emit('stock-applied');
  } catch (err: any) {
    actionError.value = err.response?.data?.message || 'Gagal menyetujui Stock Opname.';
    toast.error(actionError.value);
  } finally {
    actionBusy.value = false;
  }
}

async function confirmReject() {
  if (!detail.value) return;
  if (rejectionReason.value.trim().length < 3) {
    actionError.value = 'Alasan penolakan minimal 3 karakter.';
    return;
  }
  actionBusy.value = true;
  actionError.value = '';
  try {
    const { data } = await http.post(`/inventory/stock-opnames/${detail.value.id}/reject`, {
      rejection_reason: rejectionReason.value.trim(),
    });
    detail.value = data.data as StockOpnameDetail;
    showRejectModal.value = false;
    rejectionReason.value = '';
    toast.success(`Sesi ${detail.value.opname_number} ditolak dan dikembalikan ke Draft.`);
    emit('updated');
  } catch (err: any) {
    actionError.value = err.response?.data?.message || 'Gagal menolak Stock Opname.';
    toast.error(actionError.value);
  } finally {
    actionBusy.value = false;
  }
}

async function confirmCancel() {
  if (!detail.value) return;
  actionBusy.value = true;
  actionError.value = '';
  try {
    const { data } = await http.post(`/inventory/stock-opnames/${detail.value.id}/cancel`);
    detail.value = data.data as StockOpnameDetail;
    showCancelModal.value = false;
    toast.success(`Sesi ${detail.value.opname_number} berhasil dibatalkan.`);
    emit('updated');
  } catch (err: any) {
    actionError.value = err.response?.data?.message || 'Gagal membatalkan sesi.';
    toast.error(actionError.value);
  } finally {
    actionBusy.value = false;
  }
}
</script>

<template>
  <SlideOverDrawer
    :show="show"
    :title="detail ? `Berita Acara — ${detail.opname_number}` : 'Detail Stock Opname'"
    :subtitle="detail ? `${scopeLabel} • Cabang ${detail.branch?.name || auth.user?.branch?.name || ''}` : 'Memuat data...'"
    width="3xl"
    @close="emit('close')"
  >
    <template #badge>
      <StatusBadge v-if="detail" :status="detail.status" />
      <span
        v-if="detail?.is_blind_count"
        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200/80"
      >
        <EyeOff class="w-3 h-3" /> Blind Count
      </span>
    </template>

    <div v-if="loading" class="py-16 flex flex-col items-center justify-center text-slate-400 gap-2">
      <Loader2 class="w-7 h-7 animate-spin text-indigo-600" />
      <p class="text-xs font-medium">Memuat detail Berita Acara Stock Opname...</p>
    </div>

    <div v-else-if="detail" class="space-y-5">
      <!-- Warning shift aktif saat Owner akan approve -->
      <div
        v-if="detail.has_open_cash_session && detail.status === 'pending_approval'"
        class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 flex items-start gap-2.5 text-xs"
      >
        <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
        <div>
          <p class="font-bold">Perhatian: Shift Kasir Sedang Aktif</p>
          <p class="text-amber-800 mt-0.5">
            Saat Anda menyetujui opname ini, sistem akan mengunci stok cabang live saat ini dan menghitung selisih terhadap hasil hitung fisik agar buku besar stok tetap akurat.
          </p>
        </div>
      </div>

      <!-- Alasan penolakan jika ada -->
      <div
        v-if="detail.rejection_reason"
        class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-800 flex items-start gap-2.5 text-xs"
      >
        <XCircle class="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
        <div>
          <p class="font-bold">Catatan Penolakan Sebelumnya</p>
          <p class="mt-0.5">{{ detail.rejection_reason }}</p>
        </div>
      </div>

      <!-- Info Blind Count Masked -->
      <div
        v-if="detail.blind_masked"
        class="p-3.5 rounded-xl bg-indigo-50 border border-indigo-200 text-indigo-900 flex items-start gap-2.5 text-xs"
      >
        <EyeOff class="w-4 h-4 text-indigo-600 shrink-0 mt-0.5" />
        <div>
          <p class="font-bold">Mode Blind Count Aktif</p>
          <p class="text-indigo-800 mt-0.5">
            Stok sistem, selisih kuantitas, dan dampak nilai rupiah disembunyikan hingga sesi ini diperiksa dan disetujui oleh Pemilik Toko (Owner).
          </p>
        </div>
      </div>

      <!-- Metadata Grid -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 p-4 rounded-2xl bg-slate-50 border border-slate-200/80 text-xs">
        <div>
          <p class="text-slate-500">Dibuat Oleh</p>
          <p class="font-semibold text-slate-900 mt-0.5">{{ detail.creator?.name || '—' }}</p>
          <p class="text-[11px] text-slate-500 pos-num">{{ formatOpnameDateTime(detail.created_at) }}</p>
        </div>
        <div>
          <p class="text-slate-500">Diajukan (Submit)</p>
          <p class="font-semibold text-slate-900 mt-0.5">{{ detail.submitter?.name || '—' }}</p>
          <p class="text-[11px] text-slate-500 pos-num">{{ formatOpnameDateTime(detail.submitted_at) }}</p>
        </div>
        <div>
          <p class="text-slate-500">{{ detail.status === 'cancelled' ? 'Dibatalkan Oleh' : 'Disetujui Oleh (Owner)' }}</p>
          <p class="font-semibold text-slate-900 mt-0.5">
            {{ detail.status === 'cancelled' ? (detail.canceller?.name || '—') : (detail.approver?.name || '—') }}
          </p>
          <p class="text-[11px] text-slate-500 pos-num">
            {{ formatOpnameDateTime(detail.status === 'cancelled' ? detail.cancelled_at : (detail.approved_at || detail.completed_at)) }}
          </p>
        </div>
        <div v-if="detail.notes" class="sm:col-span-2 lg:col-span-3 pt-2 border-t border-slate-200/70">
          <p class="text-slate-500">Catatan Sesi</p>
          <p class="font-medium text-slate-800 mt-0.5">{{ detail.notes }}</p>
        </div>
      </div>

      <!-- KPI Summary -->
      <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-white">
          <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Total Item</p>
          <p class="text-xl font-bold text-slate-900 pos-num mt-1">{{ detail.total_items }}</p>
        </div>
        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-white">
          <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Item Dihitung</p>
          <p class="text-xl font-bold text-indigo-600 pos-num mt-1">
            {{ detail.counted_items }}
            <span class="text-xs font-normal text-slate-400">/ {{ detail.total_items }}</span>
          </p>
        </div>
        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-white">
          <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Item Berselisih</p>
          <p v-if="detail.blind_masked" class="text-sm font-semibold text-slate-400 mt-1.5">Disembunyikan</p>
          <p
            v-else
            class="text-xl font-bold pos-num mt-1"
            :class="(detail.discrepancy_items ?? 0) > 0 ? 'text-amber-600' : 'text-green-600'"
          >
            {{ detail.discrepancy_items ?? 0 }}
          </p>
        </div>
        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-white">
          <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Nilai Selisih (HPP)</p>
          <p v-if="detail.blind_masked" class="text-sm font-semibold text-slate-400 mt-1.5">Disembunyikan</p>
          <p
            v-else
            class="text-lg font-bold pos-num mt-1"
            :class="
              (detail.total_variance_value ?? 0) < 0
                ? 'text-red-600'
                : (detail.total_variance_value ?? 0) > 0
                  ? 'text-green-600'
                  : 'text-slate-800'
            "
          >
            {{ formatRp(detail.total_variance_value ?? 0, true) }}
          </p>
        </div>
      </div>

      <!-- Filter & Export Toolbar -->
      <div class="flex flex-wrap items-center justify-between gap-2.5">
        <div class="inline-flex items-center p-1 rounded-xl bg-slate-100 text-xs">
          <button
            type="button"
            @click="itemFilter = 'all'"
            class="px-3 py-1.5 rounded-lg font-semibold transition cursor-pointer"
            :class="itemFilter === 'all' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
          >
            Semua ({{ detail.items.length }})
          </button>
          <button
            type="button"
            @click="itemFilter = 'counted'"
            class="px-3 py-1.5 rounded-lg font-semibold transition cursor-pointer"
            :class="itemFilter === 'counted' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
          >
            Dihitung ({{ detail.counted_items }})
          </button>
          <button
            v-if="!detail.blind_masked"
            type="button"
            @click="itemFilter = 'discrepancy'"
            class="px-3 py-1.5 rounded-lg font-semibold transition cursor-pointer"
            :class="itemFilter === 'discrepancy' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
          >
            Ada Selisih ({{ detail.discrepancy_items ?? 0 }})
          </button>
        </div>

        <div v-if="!detail.blind_masked" class="flex items-center gap-2">
          <AppButton variant="secondary" size="sm" @click="handleExportCsv">
            <Download class="w-3.5 h-3.5" /> Ekspor CSV
          </AppButton>
          <AppButton variant="secondary" size="sm" @click="handlePrintBeritaAcara">
            <Printer class="w-3.5 h-3.5" /> Cetak Berita Acara
          </AppButton>
        </div>
      </div>

      <!-- Table Breakdown -->
      <div class="rounded-2xl border border-slate-200/80 overflow-hidden bg-white">
        <div class="overflow-x-auto">
          <table class="w-full text-xs text-left">
            <thead class="bg-slate-50 text-[11px] uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-3.5 py-2.5 font-semibold">Produk / SKU</th>
                <th v-if="!detail.blind_masked" class="px-3 py-2.5 font-semibold text-right">Stok Sistem</th>
                <th class="px-3 py-2.5 font-semibold text-right">Qty Fisik</th>
                <th v-if="!detail.blind_masked" class="px-3 py-2.5 font-semibold text-right">Selisih</th>
                <th v-if="!detail.blind_masked" class="px-3 py-2.5 font-semibold text-right">HPP</th>
                <th v-if="!detail.blind_masked" class="px-3 py-2.5 font-semibold text-right">Nilai Selisih</th>
                <th class="px-3.5 py-2.5 font-semibold">Alasan / Catatan</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr
                v-for="item in filteredItems"
                :key="item.id"
                :class="
                  !detail.blind_masked && item.difference_qty !== null && Number(item.difference_qty) !== 0
                    ? 'bg-amber-50/40'
                    : 'hover:bg-slate-50/60'
                "
              >
                <td class="px-3.5 py-2.5">
                  <p class="font-semibold text-slate-900">{{ item.product_name }}</p>
                  <p class="text-[11px] text-slate-500 font-mono">
                    {{ item.sku }}
                    <span v-if="item.variant_name" class="font-sans text-indigo-600"> • {{ item.variant_name }}</span>
                  </p>
                </td>
                <td v-if="!detail.blind_masked" class="px-3 py-2.5 text-right text-slate-600 pos-num whitespace-nowrap">
                  {{ formatQty(item.system_qty) }} <span class="text-slate-400">{{ item.unit_short }}</span>
                </td>
                <td class="px-3 py-2.5 text-right font-bold pos-num whitespace-nowrap">
                  <span v-if="item.physical_qty !== null" class="text-slate-900">
                    {{ formatQty(item.physical_qty) }} <span class="font-normal text-slate-400">{{ item.unit_short }}</span>
                  </span>
                  <span v-else class="text-slate-400 font-normal italic">Belum dihitung</span>
                </td>
                <td v-if="!detail.blind_masked" class="px-3 py-2.5 text-right font-bold pos-num whitespace-nowrap">
                  <span
                    v-if="item.difference_qty !== null && Number(item.difference_qty) < 0"
                    class="text-red-600"
                  >
                    {{ formatSignedQty(item.difference_qty) }}
                  </span>
                  <span
                    v-else-if="item.difference_qty !== null && Number(item.difference_qty) > 0"
                    class="text-green-600"
                  >
                    {{ formatSignedQty(item.difference_qty) }}
                  </span>
                  <span v-else class="text-slate-400 font-normal">{{ item.physical_qty !== null ? '0' : '—' }}</span>
                </td>
                <td v-if="!detail.blind_masked" class="px-3 py-2.5 text-right text-slate-500 pos-num whitespace-nowrap">
                  {{ formatRp(item.unit_cost) }}
                </td>
                <td v-if="!detail.blind_masked" class="px-3 py-2.5 text-right font-semibold pos-num whitespace-nowrap">
                  <span
                    v-if="item.variance_value !== null && Number(item.variance_value) < 0"
                    class="text-red-600"
                  >
                    {{ formatRp(item.variance_value, true) }}
                  </span>
                  <span
                    v-else-if="item.variance_value !== null && Number(item.variance_value) > 0"
                    class="text-green-600"
                  >
                    {{ formatRp(item.variance_value, true) }}
                  </span>
                  <span v-else class="text-slate-400 font-normal">{{ item.physical_qty !== null ? 'Rp 0' : '—' }}</span>
                </td>
                <td class="px-3.5 py-2.5 min-w-[180px]">
                  <template v-if="canOwnerReview && item.difference_qty !== null && Number(item.difference_qty) !== 0">
                    <input
                      v-model="ownerItemNotes[item.id]"
                      type="text"
                      maxlength="255"
                      placeholder="Catatan / alasan selisih..."
                      class="field-input h-8 text-xs py-1"
                    />
                    <div v-if="detail.is_blind_count && !ownerItemNotes[item.id]" class="flex flex-wrap gap-1 mt-1">
                      <button
                        v-for="reason in QUICK_DISCREPANCY_REASONS"
                        :key="reason"
                        type="button"
                        @click="ownerItemNotes[item.id] = reason"
                        class="px-1.5 py-0.5 rounded bg-slate-100 hover:bg-indigo-50 hover:text-indigo-700 text-[10px] font-medium text-slate-600 transition cursor-pointer"
                      >
                        {{ reason }}
                      </button>
                    </div>
                  </template>
                  <span v-else class="text-slate-600">{{ item.notes || '—' }}</span>
                </td>
              </tr>
              <tr v-if="filteredItems.length === 0">
                <td :colspan="detail.blind_masked ? 3 : 7" class="px-4 py-8 text-center text-slate-400">
                  Tidak ada item pada filter ini.
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-if="actionError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ actionError }}
      </div>
    </div>

    <template #footer>
      <div v-if="detail" class="flex flex-wrap items-center justify-between gap-2.5">
        <!-- Pending Approval: Owner Actions -->
        <template v-if="canOwnerReview">
          <AppButton variant="ghost" size="sm" @click="showCancelModal = true">
            <Trash2 class="w-3.5 h-3.5 text-red-500" />
            <span class="text-red-600">Batalkan Sesi</span>
          </AppButton>

          <div class="flex flex-wrap items-center gap-2">
            <AppButton variant="danger" size="md" @click="showRejectModal = true">
              <XCircle class="w-4 h-4" /> Tolak & Minta Hitung Ulang
            </AppButton>
            <AppButton variant="success" size="md" @click="showApproveModal = true">
              <CheckCircle2 class="w-4 h-4" /> Setujui & Terapkan Stok
            </AppButton>
          </div>
        </template>

        <!-- Draft: Quick Resume -->
        <template v-else-if="detail.status === 'draft'">
          <AppButton variant="secondary" @click="emit('close')">Tutup</AppButton>
          <AppButton
            variant="primary"
            @click="() => { if (detail) { emit('open-draft', detail.id); emit('close'); } }"
          >
            <FileText class="w-4 h-4" /> Lanjutkan Hitung Draft
          </AppButton>
        </template>

        <!-- Completed / Cancelled / Admin viewing Pending -->
        <template v-else>
          <div class="flex items-center gap-2">
            <AppButton v-if="!detail.blind_masked" variant="secondary" size="sm" @click="handleExportCsv">
              <Download class="w-3.5 h-3.5" /> CSV
            </AppButton>
            <AppButton v-if="!detail.blind_masked" variant="primary" size="sm" @click="handlePrintBeritaAcara">
              <Printer class="w-3.5 h-3.5" /> Cetak Berita Acara
            </AppButton>
          </div>
          <AppButton variant="secondary" @click="emit('close')">Tutup</AppButton>
        </template>
      </div>
    </template>
  </SlideOverDrawer>

  <!-- Modal Konfirmasi Approve Owner -->
  <Teleport to="body">
    <div
      v-if="showApproveModal && detail"
      @click.self="showApproveModal = false"
      class="fixed inset-0 z-[60] bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-5 space-y-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-xl bg-green-50 text-green-600 flex items-center justify-center shrink-0">
            <CheckCircle2 class="w-5 h-5" />
          </div>
          <div>
            <h4 class="text-base font-bold text-slate-900">Setujui & Terapkan Penyesuaian Stok?</h4>
            <p class="text-xs text-slate-500 mt-0.5">
              Setelah disetujui, stok cabang akan langsung diperbarui dan sesi <strong>{{ detail.opname_number }}</strong> terkunci permanen.
            </p>
          </div>
        </div>

        <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 space-y-2 text-xs">
          <div class="flex justify-between">
            <span class="text-slate-500">Item Dihitung</span>
            <span class="font-bold text-slate-900 pos-num">{{ detail.counted_items }} / {{ detail.total_items }} item</span>
          </div>
          <div class="flex justify-between">
            <span class="text-slate-500">Item Berselisih</span>
            <span class="font-bold text-amber-600 pos-num">{{ detail.discrepancy_items ?? 0 }} item</span>
          </div>
          <div class="flex justify-between">
            <span class="text-slate-500">Total Selisih Kuantitas</span>
            <span class="font-bold text-slate-900 pos-num">{{ formatSignedQty(detail.total_variance_qty ?? 0) }}</span>
          </div>
          <div class="flex justify-between pt-2 border-t border-slate-200">
            <span class="font-semibold text-slate-700">Total Nilai Selisih (HPP)</span>
            <span
              class="font-bold pos-num text-sm"
              :class="
                (detail.total_variance_value ?? 0) < 0
                  ? 'text-red-600'
                  : (detail.total_variance_value ?? 0) > 0
                    ? 'text-green-600'
                    : 'text-slate-900'
              "
            >
              {{ formatRp(detail.total_variance_value ?? 0, true) }}
            </span>
          </div>
        </div>

        <div class="flex justify-end gap-2 pt-1">
          <AppButton variant="secondary" :disabled="actionBusy" @click="showApproveModal = false">Batal</AppButton>
          <AppButton variant="success" :loading="actionBusy" @click="confirmApprove">
            Ya, Setujui & Terapkan Stok
          </AppButton>
        </div>
      </div>
    </div>
  </Teleport>

  <!-- Modal Tolak (Reject) Owner -->
  <Teleport to="body">
    <div
      v-if="showRejectModal && detail"
      @click.self="showRejectModal = false"
      class="fixed inset-0 z-[60] bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-5 space-y-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
            <XCircle class="w-5 h-5" />
          </div>
          <div>
            <h4 class="text-base font-bold text-slate-900">Tolak & Minta Hitung Ulang</h4>
            <p class="text-xs text-slate-500 mt-0.5">
              Sesi <strong>{{ detail.opname_number }}</strong> akan dikembalikan ke status <strong>Draft</strong> agar Admin dapat menghitung ulang.
            </p>
          </div>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alasan Penolakan *</label>
          <textarea
            v-model="rejectionReason"
            rows="3"
            maxlength="500"
            placeholder="Contoh: Selisih stok minuman terlalu besar, mohon hitung ulang rak gudang belakang."
            class="field-input text-xs"
          />
        </div>

        <div class="flex justify-end gap-2 pt-1">
          <AppButton variant="secondary" :disabled="actionBusy" @click="showRejectModal = false">Batal</AppButton>
          <AppButton
            variant="danger"
            :loading="actionBusy"
            :disabled="rejectionReason.trim().length < 3"
            @click="confirmReject"
          >
            Kembalikan ke Draft
          </AppButton>
        </div>
      </div>
    </div>
  </Teleport>

  <!-- Modal Konfirmasi Batalkan Sesi -->
  <Teleport to="body">
    <div
      v-if="showCancelModal && detail"
      @click.self="showCancelModal = false"
      class="fixed inset-0 z-[60] bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-5 space-y-4">
        <h4 class="text-base font-bold text-slate-900">Batalkan Sesi Stock Opname?</h4>
        <p class="text-xs text-slate-600">
          Sesi <strong>{{ detail.opname_number }}</strong> akan ditandai sebagai <strong>Dibatalkan</strong>. Tidak ada perubahan stok cabang yang diterapkan.
        </p>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" :disabled="actionBusy" @click="showCancelModal = false">Kembali</AppButton>
          <AppButton variant="danger" :loading="actionBusy" @click="confirmCancel">Ya, Batalkan Sesi</AppButton>
        </div>
      </div>
    </div>
  </Teleport>
</template>
