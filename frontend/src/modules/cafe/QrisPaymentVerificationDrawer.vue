<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  QrCode,
  RefreshCw,
  CheckCircle2,
  XCircle,
  Eye,
  MapPin,
  User,
  Clock,
  ExternalLink,
  AlertTriangle,
  Receipt,
  X,
  CreditCard,
  Wallet,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { isCashSessionRequiredError, useCashSessionStore } from '../../stores/cashSession';
import { useAuthStore } from '../../stores/auth';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import { resolvePublicMediaUrl } from '../../utils/publicMenuUrl';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import OpenShiftModal from '../../components/finance/OpenShiftModal.vue';

export interface QrisVerificationRow {
  id: number;
  invoice_number: string;
  status: string;
  payment_choice: string;
  payment_verification_status: 'waiting_proof' | 'pending_verification' | 'verified' | 'rejected' | 'none';
  payment_proof_url: string | null;
  payment_sender_name: string | null;
  payment_rejection_reason: string | null;
  payment_verified_at: string | null;
  verified_by: { id: number; name: string } | null;
  customer_name: string | null;
  notes: string | null;
  subtotal: number;
  tax_amount: number;
  grand_total: number;
  table: { id: number; code: string; name: string; area: string | null; status: string } | null;
  ticket_number: string | null;
  kitchen_status: string | null;
  items: Array<{
    id: number;
    product_name: string;
    variant_name: string | null;
    quantity: number;
    unit_name: string | null;
    unit_price: number;
    modifiers: Array<{ name: string; price?: number }>;
    subtotal: number;
    notes: string | null;
  }>;
  created_at: string | null;
  updated_at: string | null;
}

const props = defineProps<{
  show: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'updated', payload: { pendingCount: number }): void;
}>();

const toast = useToast();
const router = useRouter();
const auth = useAuthStore();
const sync = useSyncStore();
const cashSession = useCashSessionStore();

const activeTab = ref<'pending_verification' | 'history_today'>('pending_verification');
const showQuickOpenShiftModal = ref(false);
const hasActiveShift = computed(() => !auth.can('cash_sessions.manage') || cashSession.hasActiveShift);
const loading = ref(false);
const items = ref<QrisVerificationRow[]>([]);
const pendingCount = ref(0);

// Inline confirm state untuk mencegah salah klik / double submit
const confirmingId = ref<number | null>(null);
const processingId = ref<number | null>(null);

// Lightbox bukti bayar
const lightboxOrder = ref<QrisVerificationRow | null>(null);

// Dialog tolak pembayaran
const rejectTarget = ref<QrisVerificationRow | null>(null);
const rejectReason = ref('');
const rejecting = ref(false);

const quickRejectReasons = [
  'Nominal tidak sesuai',
  'Mutasi belum masuk',
  'Bukti tidak terbaca',
  'Transfer bukan ke QRIS toko',
];

const formatIDR = (val: number | string | null | undefined) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

function formatClock(iso?: string | null): string {
  if (!iso) return '-';
  try {
    return new Intl.DateTimeFormat('id-ID', {
      hour: '2-digit',
      minute: '2-digit',
      day: '2-digit',
      month: 'short',
    }).format(new Date(iso));
  } catch {
    return iso;
  }
}

function relativeAge(iso?: string | null): string {
  if (!iso) return '';
  const diffSec = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
  if (diffSec < 60) return 'Baru saja';
  const mins = Math.floor(diffSec / 60);
  if (mins < 60) return `${mins} mnt lalu`;
  const hrs = Math.floor(mins / 60);
  return `${hrs} jam lalu`;
}

function proofUrl(row: QrisVerificationRow | null): string | null {
  return resolvePublicMediaUrl(row?.payment_proof_url);
}

const drawerSubtitle = computed(() =>
  activeTab.value === 'pending_verification'
    ? 'Periksa mutasi QRIS & bukti bayar sebelum meneruskan pesanan ke Dapur (KDS).'
    : 'Riwayat verifikasi QRIS statis hari ini (Lunas & Ditolak).'
);

async function loadVerifications() {
  loading.value = true;
  try {
    const { data } = await http.get('/modules/cafe/payment-verifications', {
      params: { status: activeTab.value },
    });
    items.value = (data.data ?? []) as QrisVerificationRow[];
    pendingCount.value = Number(data.pending_count ?? 0);
    emit('updated', { pendingCount: pendingCount.value });
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memuat daftar verifikasi QRIS.');
  } finally {
    loading.value = false;
  }
}

function switchTab(tab: 'pending_verification' | 'history_today') {
  if (activeTab.value === tab) return;
  activeTab.value = tab;
  confirmingId.value = null;
  void loadVerifications();
}

async function confirmVerify(row: QrisVerificationRow) {
  if (processingId.value !== null) return;
  if (!hasActiveShift.value) {
    toast.warning('Buka shift kasir terlebih dahulu sebelum mengonfirmasi pembayaran QRIS.');
    showQuickOpenShiftModal.value = true;
    return;
  }
  processingId.value = row.id;
  try {
    const { data } = await http.post(`/modules/cafe/orders/${row.id}/verify-payment`);
    const ticketNo = data.data?.ticket_number ? ` (Tiket ${data.data.ticket_number})` : '';
    toast.success(`Pembayaran ${row.invoice_number} dikonfirmasi lunas & dikirim ke Dapur${ticketNo}.`);
    confirmingId.value = null;
    if (lightboxOrder.value?.id === row.id) {
      lightboxOrder.value = null;
    }
    await loadVerifications();
  } catch (err: any) {
    if (isCashSessionRequiredError(err)) {
      cashSession.clearActiveSession();
      toast.warning(
        err.response?.data?.message || 'Shift kasir belum dibuka. Buka shift terlebih dahulu sebelum konfirmasi lunas.'
      );
      showQuickOpenShiftModal.value = true;
      return;
    }
    const errors = err.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    toast.error(String(firstErr || err.response?.data?.message || 'Gagal mengonfirmasi pembayaran.'));
    await loadVerifications();
  } finally {
    processingId.value = null;
  }
}

async function handleQuickSwitchCashier() {
  showQuickOpenShiftModal.value = false;
  emit('close');
  await auth.lockTerminal('/modules/cafe/tables');
  await router.push({ path: '/login', query: { mode: 'pin' } });
}

function openRejectDialog(row: QrisVerificationRow) {
  rejectTarget.value = row;
  rejectReason.value = '';
  confirmingId.value = null;
}

function closeRejectDialog() {
  if (rejecting.value) return;
  rejectTarget.value = null;
  rejectReason.value = '';
}

async function submitReject() {
  if (!rejectTarget.value || rejecting.value) return;
  const trimmed = rejectReason.value.trim();
  if (trimmed.length < 3) {
    toast.warning('Masukkan alasan penolakan minimal 3 karakter.');
    return;
  }
  rejecting.value = true;
  try {
    await http.post(`/modules/cafe/orders/${rejectTarget.value.id}/reject-payment`, {
      reason: trimmed,
    });
    toast.info(`Pembayaran ${rejectTarget.value.invoice_number} ditolak. Pelanggan dapat mengunggah ulang bukti.`);
    if (lightboxOrder.value?.id === rejectTarget.value.id) {
      lightboxOrder.value = null;
    }
    rejectTarget.value = null;
    rejectReason.value = '';
    await loadVerifications();
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    toast.error(String(firstErr || err.response?.data?.message || 'Gagal menolak pembayaran.'));
  } finally {
    rejecting.value = false;
  }
}

watch(
  () => props.show,
  (open) => {
    if (open) {
      confirmingId.value = null;
      void loadVerifications();
      if (auth.can('cash_sessions.manage')) {
        void cashSession.fetchActiveSession();
      }
    } else {
      lightboxOrder.value = null;
      rejectTarget.value = null;
      showQuickOpenShiftModal.value = false;
    }
  }
);
</script>

<template>
  <SlideOverDrawer
    :show="show"
    title="Verifikasi Pembayaran QRIS"
    :subtitle="drawerSubtitle"
    width="xl"
    @close="emit('close')"
  >
    <template #badge>
      <span
        v-if="pendingCount > 0"
        class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800 border border-amber-300 pos-num"
      >
        {{ pendingCount }} Menunggu
      </span>
    </template>

    <div class="space-y-4">
      <!-- Peringatan Shift Kasir Belum Terbuka -->
      <div
        v-if="!hasActiveShift"
        class="p-3.5 rounded-2xl bg-amber-50 border border-amber-300 text-amber-950 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-3"
      >
        <div class="flex items-start gap-2.5 min-w-0">
          <Wallet class="w-4 h-4 text-amber-700 shrink-0 mt-0.5" />
          <p class="leading-relaxed">
            <strong>Shift kasir belum dibuka.</strong> Buka shift dan masukkan modal awal laci terlebih dahulu sebelum menekan <strong>Konfirmasi Lunas</strong> agar omzet QRIS tercatat di laporan shift.
          </p>
        </div>
        <AppButton
          variant="primary"
          size="sm"
          class="shrink-0"
          @click="showQuickOpenShiftModal = true"
        >
          Buka Shift Kasir
        </AppButton>
      </div>

      <!-- Tabs & Refresh -->
      <div class="flex items-center justify-between gap-2 flex-wrap">
        <div class="inline-flex p-1 rounded-xl bg-slate-100 border border-slate-200/80">
          <button
            type="button"
            @click="switchTab('pending_verification')"
            class="px-3 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
            :class="
              activeTab === 'pending_verification'
                ? 'bg-white text-indigo-700 shadow-2xs'
                : 'text-slate-600 hover:text-slate-900'
            "
          >
            <span>Menunggu Verifikasi</span>
            <span
              v-if="pendingCount > 0"
              class="px-1.5 py-0.2 rounded-full text-[10px] font-bold pos-num"
              :class="activeTab === 'pending_verification' ? 'bg-amber-100 text-amber-800' : 'bg-amber-500 text-white'"
            >
              {{ pendingCount }}
            </span>
          </button>
          <button
            type="button"
            @click="switchTab('history_today')"
            class="px-3 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer"
            :class="
              activeTab === 'history_today'
                ? 'bg-white text-indigo-700 shadow-2xs'
                : 'text-slate-600 hover:text-slate-900'
            "
          >
            Riwayat Hari Ini
          </button>
        </div>

        <AppButton variant="secondary" size="sm" :disabled="loading" @click="loadVerifications">
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" /> Segarkan
        </AppButton>
      </div>

      <!-- Loading Skeleton -->
      <div v-if="loading && items.length === 0" class="space-y-3 animate-pulse">
        <div v-for="n in 3" :key="n" class="h-44 rounded-2xl bg-slate-100 border border-slate-200" />
      </div>

      <!-- Empty State -->
      <div
        v-else-if="items.length === 0"
        class="rounded-2xl border border-dashed border-slate-200 bg-slate-50/70 p-10 text-center space-y-2.5"
      >
        <div class="w-12 h-12 rounded-2xl bg-white border border-slate-200 text-slate-400 mx-auto flex items-center justify-center">
          <QrCode class="w-6 h-6" />
        </div>
        <p class="text-sm font-bold text-slate-800">
          {{ activeTab === 'pending_verification' ? 'Tidak ada pembayaran QRIS menunggu verifikasi' : 'Belum ada riwayat verifikasi hari ini' }}
        </p>
        <p class="text-xs text-slate-500 max-w-sm mx-auto leading-relaxed">
          {{
            activeTab === 'pending_verification'
              ? 'Saat pelanggan memindai QR meja, membayar via QRIS, dan mengunggah bukti transfer, pesanan akan muncul di sini.'
              : 'Pesanan QRIS yang sudah dikonfirmasi lunas atau ditolak hari ini akan tercatat di tab ini.'
          }}
        </p>
      </div>

      <!-- Verification Cards -->
      <div v-else class="space-y-3.5">
        <div
          v-for="row in items"
          :key="row.id"
          class="rounded-2xl border bg-white p-4 space-y-3.5 shadow-2xs transition-all"
          :class="
            row.payment_verification_status === 'pending_verification'
              ? 'border-amber-200 ring-1 ring-amber-100'
              : row.payment_verification_status === 'verified'
                ? 'border-green-200/80'
                : 'border-red-200/80'
          "
        >
          <!-- Header Row -->
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
              <div class="flex items-center gap-2 flex-wrap">
                <span class="font-mono text-xs font-bold text-slate-900">{{ row.invoice_number }}</span>
                <StatusBadge :status="row.payment_verification_status" />
              </div>
              <div class="flex items-center gap-2 flex-wrap text-xs text-slate-600">
                <span
                  v-if="row.table"
                  class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 font-semibold text-[11px]"
                >
                  <MapPin class="w-3 h-3" />
                  {{ row.table.code }} • {{ row.table.name }}
                </span>
                <span v-if="row.customer_name" class="inline-flex items-center gap-1 text-[11px] font-medium text-slate-700">
                  <User class="w-3 h-3 text-slate-400" />
                  {{ row.customer_name }}
                </span>
                <span class="inline-flex items-center gap-1 text-[11px] text-slate-400">
                  <Clock class="w-3 h-3" />
                  {{ formatClock(row.updated_at || row.created_at) }}
                  <span v-if="row.payment_verification_status === 'pending_verification'" class="font-semibold text-amber-700">
                    ({{ relativeAge(row.updated_at || row.created_at) }})
                  </span>
                </span>
              </div>
            </div>

            <div class="text-right shrink-0">
              <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Total Bayar</p>
              <p class="text-lg font-extrabold text-indigo-700 pos-num leading-tight">{{ formatIDR(row.grand_total) }}</p>
            </div>
          </div>

          <!-- Bukti Bayar + Pengirim -->
          <div class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 border border-slate-200/80">
            <button
              v-if="proofUrl(row)"
              type="button"
              @click="lightboxOrder = row"
              class="w-16 h-16 rounded-xl border border-slate-200 bg-white overflow-hidden shrink-0 relative group cursor-pointer"
              title="Klik untuk memperbesar bukti bayar"
            >
              <img :src="proofUrl(row)!" alt="Bukti bayar QRIS" class="w-full h-full object-cover" />
              <div class="absolute inset-0 bg-slate-900/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center text-white">
                <Eye class="w-4 h-4" />
              </div>
            </button>
            <div v-else class="w-16 h-16 rounded-xl border border-slate-200 bg-white flex items-center justify-center text-slate-300 shrink-0">
              <CreditCard class="w-6 h-6" />
            </div>

            <div class="flex-1 min-w-0 space-y-1">
              <p class="text-xs font-bold text-slate-800">
                Pengirim:
                <span class="font-semibold text-slate-700">{{ row.payment_sender_name || 'Tidak dicantumkan' }}</span>
              </p>
              <p class="text-[11px] text-slate-500">
                Cocokkan nominal <strong class="text-slate-800 pos-num">{{ formatIDR(row.grand_total) }}</strong> di mutasi e-Wallet/EDC/m-Banking toko Anda.
              </p>
              <button
                v-if="proofUrl(row)"
                type="button"
                @click="lightboxOrder = row"
                class="inline-flex items-center gap-1.5 text-xs font-bold text-indigo-600 hover:text-indigo-700 cursor-pointer pt-0.5"
              >
                <Eye class="w-3.5 h-3.5" /> Lihat Bukti Bayar Ukuran Penuh
              </button>
            </div>
          </div>

          <!-- Ringkasan Item -->
          <div class="rounded-xl border border-slate-100 bg-slate-50/50 px-3 py-2.5 space-y-1.5">
            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 flex items-center gap-1">
              <Receipt class="w-3 h-3" /> Daftar Pesanan ({{ row.items.length }} menu)
            </p>
            <div class="space-y-1">
              <div
                v-for="item in row.items"
                :key="item.id"
                class="flex items-start justify-between gap-2 text-xs"
              >
                <div class="min-w-0">
                  <p class="font-semibold text-slate-800">
                    <span class="pos-num text-indigo-700">{{ item.quantity }}x</span>
                    {{ item.product_name }}
                    <span v-if="item.variant_name" class="text-slate-500">({{ item.variant_name }})</span>
                  </p>
                  <p
                    v-if="item.modifiers && item.modifiers.length > 0"
                    class="text-[11px] text-slate-500 pl-3"
                  >
                    + {{ item.modifiers.map((m) => m.name).join(', ') }}
                  </p>
                  <p v-if="item.notes" class="text-[11px] italic text-amber-700 pl-3">* {{ item.notes }}</p>
                </div>
                <span class="text-slate-600 font-semibold pos-num shrink-0">{{ formatIDR(item.subtotal) }}</span>
              </div>
            </div>
            <p v-if="row.notes" class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200/70 rounded-lg px-2.5 py-1 mt-1">
              Catatan pesanan: {{ row.notes }}
            </p>
          </div>

          <!-- Info Hasil Verifikasi (Tab Riwayat) -->
          <div
            v-if="row.payment_verification_status === 'verified'"
            class="p-2.5 rounded-xl bg-green-50 border border-green-200 text-green-800 text-xs flex items-center justify-between gap-2 flex-wrap"
          >
            <span class="inline-flex items-center gap-1.5 font-semibold">
              <CheckCircle2 class="w-4 h-4 text-green-600 shrink-0" />
              Dikonfirmasi oleh {{ row.verified_by?.name || 'Kasir' }} ({{ formatClock(row.payment_verified_at) }})
            </span>
            <span v-if="row.ticket_number" class="font-mono font-bold px-2 py-0.5 rounded-lg bg-white border border-green-200 text-green-700">
              {{ row.ticket_number }}
            </span>
          </div>

          <div
            v-else-if="row.payment_verification_status === 'rejected'"
            class="p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-xs space-y-0.5"
          >
            <p class="font-semibold flex items-center gap-1.5">
              <XCircle class="w-4 h-4 text-red-600 shrink-0" />
              Ditolak oleh {{ row.verified_by?.name || 'Kasir' }} ({{ formatClock(row.payment_verified_at) }})
            </p>
            <p v-if="row.payment_rejection_reason" class="text-[11px] text-red-700 pl-5">
              Alasan: "{{ row.payment_rejection_reason }}"
            </p>
          </div>

          <!-- Action Bar (Khusus Menunggu Verifikasi) -->
          <div
            v-if="row.payment_verification_status === 'pending_verification'"
            class="pt-2 border-t border-slate-100"
          >
            <div
              v-if="confirmingId === row.id"
              class="p-3 rounded-xl bg-green-50 border border-green-200 space-y-2.5"
            >
              <p class="text-xs font-semibold text-green-900">
                Pastikan dana <strong class="pos-num">{{ formatIDR(row.grand_total) }}</strong> sudah masuk ke mutasi QRIS toko. Lanjutkan konfirmasi lunas & kirim ke Dapur (KDS)?
              </p>
              <div class="flex items-center justify-end gap-2">
                <AppButton
                  variant="secondary"
                  size="sm"
                  :disabled="processingId === row.id"
                  @click="confirmingId = null"
                >
                  Batal
                </AppButton>
                <AppButton
                  variant="success"
                  size="sm"
                  :loading="processingId === row.id"
                  @click="confirmVerify(row)"
                >
                  <CheckCircle2 class="w-3.5 h-3.5" /> Ya, Konfirmasi Lunas
                </AppButton>
              </div>
            </div>

            <div v-else class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
              <AppButton
                variant="success"
                size="sm"
                class="flex-1"
                :disabled="processingId !== null || !hasActiveShift"
                @click="confirmingId = row.id"
              >
                <CheckCircle2 class="w-4 h-4" /> Konfirmasi Lunas & Kirim ke Dapur
              </AppButton>
              <AppButton
                variant="danger"
                size="sm"
                :disabled="processingId !== null"
                @click="openRejectDialog(row)"
              >
                <XCircle class="w-4 h-4" /> Tolak Pembayaran
              </AppButton>
            </div>
          </div>
        </div>
      </div>
    </div>
  </SlideOverDrawer>

  <!-- LIGHTBOX BUKTI PEMBAYARAN -->
  <Teleport to="body">
    <div
      v-if="lightboxOrder && proofUrl(lightboxOrder)"
      @click.self="lightboxOrder = null"
      class="fixed inset-0 z-[60] bg-slate-950/80 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl max-w-2xl w-full max-h-[92vh] flex flex-col overflow-hidden shadow-2xl">
        <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between gap-3">
          <div class="min-w-0">
            <h3 class="text-sm font-bold text-slate-900 truncate">
              Bukti Bayar • {{ lightboxOrder.invoice_number }}
            </h3>
            <p class="text-xs text-slate-500 pos-num">
              Total: <strong class="text-indigo-700">{{ formatIDR(lightboxOrder.grand_total) }}</strong>
              <span v-if="lightboxOrder.payment_sender_name"> • Pengirim: {{ lightboxOrder.payment_sender_name }}</span>
            </p>
          </div>
          <div class="flex items-center gap-1.5 shrink-0">
            <a
              :href="proofUrl(lightboxOrder)!"
              target="_blank"
              rel="noopener noreferrer"
              class="p-2 rounded-xl text-slate-500 hover:text-indigo-600 hover:bg-slate-100"
              title="Buka gambar di tab baru"
            >
              <ExternalLink class="w-4 h-4" />
            </a>
            <button
              type="button"
              @click="lightboxOrder = null"
              class="p-2 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer"
            >
              <X class="w-5 h-5" />
            </button>
          </div>
        </div>

        <div class="flex-1 overflow-auto bg-slate-900/5 p-4 flex items-center justify-center">
          <img
            :src="proofUrl(lightboxOrder)!"
            alt="Bukti pembayaran QRIS ukuran penuh"
            class="max-h-[70vh] max-w-full object-contain rounded-xl shadow-md bg-white"
          />
        </div>

        <div
          v-if="lightboxOrder.payment_verification_status === 'pending_verification'"
          class="px-5 py-3.5 border-t border-slate-200 bg-slate-50 flex items-center justify-end gap-2"
        >
          <AppButton
            variant="danger"
            size="sm"
            :disabled="processingId !== null"
            @click="openRejectDialog(lightboxOrder)"
          >
            <XCircle class="w-4 h-4" /> Tolak Pembayaran
          </AppButton>
          <AppButton
            variant="success"
            size="sm"
            :loading="processingId === lightboxOrder.id"
            :disabled="!hasActiveShift"
            @click="confirmVerify(lightboxOrder)"
          >
            <CheckCircle2 class="w-4 h-4" /> Konfirmasi Lunas & Kirim ke Dapur
          </AppButton>
        </div>
      </div>
    </div>
  </Teleport>

  <!-- MODAL TOLAK PEMBAYARAN -->
  <Teleport to="body">
    <div
      v-if="rejectTarget"
      @click.self="closeRejectDialog"
      class="fixed inset-0 z-[70] bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-slate-200 space-y-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
            <AlertTriangle class="w-5 h-5" />
          </div>
          <div class="min-w-0">
            <h3 class="text-base font-bold text-slate-900">Tolak Pembayaran QRIS</h3>
            <p class="text-xs text-slate-500 mt-0.5">
              Pesanan <strong class="font-mono text-slate-800">{{ rejectTarget.invoice_number }}</strong> tidak akan dikirim ke dapur dan alasan penolakan akan tampil di HP pelanggan.
            </p>
          </div>
        </div>

        <div class="space-y-2">
          <p class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Pilih Alasan Cepat</p>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="preset in quickRejectReasons"
              :key="preset"
              type="button"
              @click="rejectReason = preset"
              class="px-2.5 py-1 rounded-full text-xs font-semibold border transition-all cursor-pointer"
              :class="
                rejectReason === preset
                  ? 'bg-red-600 text-white border-red-600'
                  : 'bg-slate-50 text-slate-700 border-slate-200 hover:border-red-300'
              "
            >
              {{ preset }}
            </button>
          </div>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alasan Penolakan *</label>
          <textarea
            v-model="rejectReason"
            rows="3"
            maxlength="255"
            placeholder="Jelaskan alasan penolakan agar pelanggan dapat memperbaiki..."
            class="field-input text-xs"
          />
        </div>

        <div class="flex justify-end gap-2 pt-1">
          <AppButton variant="secondary" size="sm" :disabled="rejecting" @click="closeRejectDialog">Batal</AppButton>
          <AppButton
            variant="danger"
            size="sm"
            :loading="rejecting"
            :disabled="rejectReason.trim().length < 3"
            @click="submitReject"
          >
            <XCircle class="w-4 h-4" /> Tolak Pembayaran
          </AppButton>
        </div>
      </div>
    </div>
  </Teleport>

  <!-- MODAL CEPAT BUKA SHIFT DARI DRAWER VERIFIKASI QRIS -->
  <OpenShiftModal
    :show="showQuickOpenShiftModal"
    :dismissible="true"
    :is-offline="!sync.isOnline"
    @opened="showQuickOpenShiftModal = false"
    @close="showQuickOpenShiftModal = false"
    @switch-cashier="handleQuickSwitchCashier"
  />
</template>
