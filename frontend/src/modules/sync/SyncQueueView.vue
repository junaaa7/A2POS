<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  RefreshCw,
  Wifi,
  WifiOff,
  CheckCircle2,
  AlertTriangle,
  XCircle,
  Clock,
  RotateCcw,
  Trash2,
  Printer,
  Smartphone,
  Server,
  HardDrive,
  Check,
} from 'lucide-vue-next';
import { useAuthStore } from '../../stores/auth';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import type { TransactionRecord } from '../../stores/pos';
import type { OutboxItemRecord } from '../../db/database';
import { listOutboxItems } from '../../services/sync/SyncEngine';
import { http } from '../../services/api/http';
import AppButton from '../../components/ui/AppButton.vue';
import KpiCard from '../../components/ui/KpiCard.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import ReceiptPrintModal from '../pos/ReceiptPrintModal.vue';

const auth = useAuthStore();
const sync = useSyncStore();
const toast = useToast();

const tab = ref<'outbox' | 'logs' | 'devices'>('outbox');
const outboxFilter = ref<'all' | 'pending' | 'synced' | 'failed'>('all');
const outboxItems = ref<OutboxItemRecord[]>([]);
const loadingOutbox = ref(true);

const logsFilter = ref<'all' | 'unresolved' | 'failed'>('all');
const serverLogs = ref<any[]>([]);
const loadingLogs = ref(false);

const devices = ref<any[]>([]);
const loadingDevices = ref(false);

const showReceiptModal = ref(false);
const receiptTx = ref<TransactionRecord | null>(null);
const showClearConfirm = ref(false);

const canViewLogs = computed(() => auth.can('transactions.view') || auth.can('inventory.manage'));
const canResolveConflicts = computed(() => auth.can('inventory.manage'));
const canViewDevices = computed(() => auth.can('settings.view'));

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

const filteredOutbox = computed(() => {
  if (outboxFilter.value === 'all') return outboxItems.value;
  return outboxItems.value.filter((i) => i.status === outboxFilter.value);
});

async function loadOutbox() {
  loadingOutbox.value = true;
  try {
    const tenantId = auth.user?.tenant?.id;
    outboxItems.value = tenantId ? await listOutboxItems(tenantId) : [];
    await sync.refreshStats();
  } finally {
    loadingOutbox.value = false;
  }
}

async function loadServerLogs() {
  if (!canViewLogs.value || !sync.isOnline) return;
  loadingLogs.value = true;
  try {
    const params: Record<string, any> = { per_page: 50 };
    if (logsFilter.value === 'unresolved') params.unresolved_only = 1;
    if (logsFilter.value === 'failed') params.status = 'failed';
    const { data } = await http.get('/sync/logs', { params });
    serverLogs.value = data.data ?? [];
  } catch {
    serverLogs.value = [];
  } finally {
    loadingLogs.value = false;
  }
}

async function loadDevices() {
  if (!canViewDevices.value || !sync.isOnline) return;
  loadingDevices.value = true;
  try {
    const { data } = await http.get('/sync/devices');
    devices.value = data.data ?? [];
  } catch {
    devices.value = [];
  } finally {
    loadingDevices.value = false;
  }
}

async function handleSyncNow(forceFullPull = false) {
  if (!sync.isOnline) {
    toast.warning('Perangkat masih offline. Hubungkan ke internet untuk menjalankan sinkronisasi.');
    return;
  }
  await sync.syncNow(forceFullPull);
  await loadOutbox();
  if (tab.value === 'logs') await loadServerLogs();
  if (tab.value === 'devices') await loadDevices();

  toast.success(
    forceFullPull
      ? 'Katalog lokal disegarkan penuh dari server.'
      : 'Sinkronisasi antrean offline & katalog selesai.'
  );
}

async function handleRetryItem(item: OutboxItemRecord) {
  if (!item.id) return;
  await sync.retryItem(item.id);
  await loadOutbox();
  toast.info(`Mencoba ulang sinkronisasi ${item.local_invoice_number || item.client_uuid.slice(0, 8)}.`);
}

async function executeClearSynced() {
  await sync.clearSynced();
  showClearConfirm.value = false;
  await loadOutbox();
  toast.success('Riwayat lokal yang sudah tersinkronisasi dibersihkan.');
}

async function handleResolveConflict(logId: number) {
  try {
    await http.post(`/sync/logs/${logId}/resolve`);
    toast.success('Konflik stok ditandai selesai direkonsiliasi.');
    await loadServerLogs();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menandai rekonsiliasi konflik.');
  }
}

function openLocalReceipt(item: OutboxItemRecord) {
  if (!item.receipt_preview) return;
  receiptTx.value = {
    ...item.receipt_preview,
    invoice_number: item.server_invoice_number || item.local_invoice_number || item.receipt_preview.invoice_number,
  };
  showReceiptModal.value = true;
}

function switchTab(next: 'outbox' | 'logs' | 'devices') {
  tab.value = next;
  if (next === 'logs') void loadServerLogs();
  if (next === 'devices') void loadDevices();
}

onMounted(loadOutbox);
</script>

<template>
  <div class="space-y-5">
    <!-- Top Status & Action Bar -->
    <div class="card-surface p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
      <div class="flex items-center gap-3.5">
        <div
          class="w-11 h-11 rounded-2xl flex items-center justify-center shrink-0"
          :class="sync.isOnline ? 'bg-green-50 text-green-600' : 'bg-amber-50 text-amber-600'"
        >
          <Wifi v-if="sync.isOnline" class="w-5 h-5" />
          <WifiOff v-else class="w-5 h-5" />
        </div>
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h2 class="text-base font-bold text-slate-900">
              {{ sync.isOnline ? 'Perangkat Online' : 'Perangkat Sedang Offline' }}
            </h2>
            <StatusBadge
              :status="sync.isOnline ? 'online' : 'offline'"
              :label="sync.isSyncing ? 'Menyinkronkan...' : sync.isOnline ? 'Siap Sync' : 'Mode Offline'"
            />
          </div>
          <p class="text-xs text-slate-500 mt-0.5 pos-num">
            Sinkronisasi terakhir: {{ formatDateTime(sync.lastSyncedAt) }}
          </p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <AppButton
          variant="primary"
          size="md"
          :loading="sync.isSyncing"
          :disabled="!sync.isOnline"
          @click="handleSyncNow(false)"
        >
          <RefreshCw class="w-4 h-4" /> Sinkronkan Sekarang
        </AppButton>
        <AppButton
          variant="secondary"
          size="md"
          :disabled="!sync.isOnline || sync.isSyncing"
          @click="handleSyncNow(true)"
        >
          <HardDrive class="w-4 h-4" /> Segarkan Katalog Offline
        </AppButton>
      </div>
    </div>

    <!-- Outbox KPI Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <KpiCard label="Menunggu Sync" :value="String(sync.pendingCount)" :icon="Clock" tone="amber" />
      <KpiCard label="Tersinkronisasi" :value="String(sync.syncedCount)" :icon="CheckCircle2" tone="green" />
      <KpiCard label="Gagal Sync" :value="String(sync.failedCount)" :icon="XCircle" tone="red" />
      <KpiCard label="Konflik Stok (Lokal)" :value="String(sync.conflictCount)" :icon="AlertTriangle" tone="amber" />
    </div>

    <!-- Pill Tabs -->
    <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70 overflow-x-auto max-w-full">
      <button
        type="button"
        @click="switchTab('outbox')"
        :class="tab === 'outbox' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        class="px-4 py-2 rounded-lg text-xs font-semibold whitespace-nowrap inline-flex items-center gap-1.5 cursor-pointer"
      >
        <HardDrive class="w-3.5 h-3.5" /> Antrean Perangkat (Outbox)
      </button>
      <button
        v-if="canViewLogs"
        type="button"
        @click="switchTab('logs')"
        :class="tab === 'logs' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        class="px-4 py-2 rounded-lg text-xs font-semibold whitespace-nowrap inline-flex items-center gap-1.5 cursor-pointer"
      >
        <Server class="w-3.5 h-3.5" /> Log Server & Konflik Stok
      </button>
      <button
        v-if="canViewDevices"
        type="button"
        @click="switchTab('devices')"
        :class="tab === 'devices' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        class="px-4 py-2 rounded-lg text-xs font-semibold whitespace-nowrap inline-flex items-center gap-1.5 cursor-pointer"
      >
        <Smartphone class="w-3.5 h-3.5" /> Perangkat Terdaftar
      </button>
    </div>

    <!-- TAB 1: INDEXEDDB OUTBOX -->
    <template v-if="tab === 'outbox'">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex gap-1.5 flex-wrap">
          <button
            v-for="f in [
              { key: 'all', label: 'Semua' },
              { key: 'pending', label: 'Pending' },
              { key: 'synced', label: 'Synced' },
              { key: 'failed', label: 'Gagal' },
            ]"
            :key="f.key"
            type="button"
            @click="outboxFilter = f.key as any"
            :class="
              outboxFilter === f.key
                ? 'bg-indigo-600 text-white border-indigo-600'
                : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
            "
            class="px-3.5 py-1.5 rounded-full border text-xs font-semibold cursor-pointer"
          >
            {{ f.label }}
          </button>
        </div>

        <AppButton v-if="sync.syncedCount > 0" variant="secondary" size="sm" @click="showClearConfirm = true">
          <Trash2 class="w-3.5 h-3.5" /> Bersihkan Yang Sudah Sync
        </AppButton>
      </div>

      <div class="card-surface overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Ref Lokal & Server</th>
              <th class="px-4 py-3.5 font-semibold">Waktu Dibuat</th>
              <th class="px-4 py-3.5 font-semibold text-right">Total</th>
              <th class="px-4 py-3.5 font-semibold">Status</th>
              <th class="px-4 py-3.5 font-semibold">Keterangan</th>
              <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-if="loadingOutbox">
              <td colspan="6" class="px-4 py-10 text-center text-slate-400 text-xs">Memuat antrean perangkat...</td>
            </tr>
            <tr v-else-if="!filteredOutbox.length">
              <td colspan="6" class="px-4 py-10 text-center text-slate-400 text-xs">Tidak ada transaksi offline pada filter ini.</td>
            </tr>
            <tr v-for="item in filteredOutbox" :key="item.client_uuid" class="hover:bg-slate-50/80">
              <td class="px-4 py-3 whitespace-nowrap">
                <p class="font-mono font-bold text-slate-900">{{ item.local_invoice_number || item.client_uuid.slice(0, 8) }}</p>
                <p v-if="item.server_invoice_number" class="text-xs text-green-700 font-mono font-semibold">
                  Server: {{ item.server_invoice_number }}
                </p>
                <p class="text-[10px] text-slate-400 font-mono">{{ item.client_uuid }}</p>
              </td>
              <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">
                <p>{{ formatDateTime(item.created_at) }}</p>
                <p v-if="item.synced_at" class="text-slate-400">Sync: {{ formatDateTime(item.synced_at) }}</p>
              </td>
              <td class="px-4 py-3 text-right font-bold text-slate-900 whitespace-nowrap pos-num">
                {{ formatIDR(item.receipt_preview?.grand_total) }}
              </td>
              <td class="px-4 py-3 whitespace-nowrap">
                <div class="flex flex-col items-start gap-1">
                  <StatusBadge :status="item.status" />
                  <StatusBadge v-if="item.has_stock_conflict" status="conflict" />
                </div>
              </td>
              <td class="px-4 py-3 text-xs max-w-xs">
                <p v-if="item.error_message" class="text-red-600 font-semibold">{{ item.error_message }}</p>
                <p v-else-if="item.has_stock_conflict" class="text-amber-800">
                  Diterima server dengan selisih stok ({{ item.conflict_details?.length ?? 1 }} item).
                </p>
                <p v-else-if="item.status === 'synced'" class="text-green-700">Terkonfirmasi aman di server.</p>
                <p v-else class="text-slate-500">Menunggu koneksi untuk sinkronisasi otomatis.</p>
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <div class="inline-flex items-center gap-1">
                  <button
                    v-if="item.receipt_preview"
                    type="button"
                    @click="openLocalReceipt(item)"
                    class="p-2 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900 cursor-pointer"
                    title="Cetak Struk"
                  >
                    <Printer class="w-4 h-4" />
                  </button>
                  <AppButton v-if="item.status === 'failed'" variant="primary" size="sm" @click="handleRetryItem(item)">
                    <RotateCcw class="w-3.5 h-3.5" /> Coba Ulang
                  </AppButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <!-- TAB 2: LOG SERVER & KONFLIK STOK -->
    <template v-else-if="tab === 'logs'">
      <div v-if="!sync.isOnline" class="p-6 bg-amber-50 border border-amber-200 rounded-2xl text-sm text-amber-800">
        Log server hanya dapat dilihat saat perangkat terhubung ke internet.
      </div>
      <template v-else>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex gap-1.5 flex-wrap">
            <button
              v-for="f in [
                { key: 'all', label: 'Semua Log' },
                { key: 'unresolved', label: 'Konflik Belum Selesai' },
                { key: 'failed', label: 'Gagal' },
              ]"
              :key="f.key"
              type="button"
              @click="logsFilter = f.key as any; loadServerLogs()"
              :class="
                logsFilter === f.key
                  ? 'bg-indigo-600 text-white border-indigo-600'
                  : 'bg-white text-slate-600 border-slate-200'
              "
              class="px-3.5 py-1.5 rounded-full border text-xs font-semibold cursor-pointer"
            >
              {{ f.label }}
            </button>
          </div>
          <AppButton variant="secondary" size="sm" @click="loadServerLogs">
            <RefreshCw class="w-3.5 h-3.5" /> Muat Ulang
          </AppButton>
        </div>

        <div class="card-surface overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3.5 font-semibold">UUID & Perangkat</th>
                <th class="px-4 py-3.5 font-semibold">Waktu</th>
                <th class="px-4 py-3.5 font-semibold">Status</th>
                <th class="px-4 py-3.5 font-semibold">Detail Konflik / Error</th>
                <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="loadingLogs">
                <td colspan="5" class="px-4 py-10 text-center text-slate-400 text-xs">Memuat log server...</td>
              </tr>
              <tr v-else-if="!serverLogs.length">
                <td colspan="5" class="px-4 py-10 text-center text-slate-400 text-xs">Belum ada log sinkronisasi server.</td>
              </tr>
              <tr
                v-for="log in serverLogs"
                :key="log.id"
                :class="log.has_stock_conflict && !log.conflict_resolved_at ? 'bg-amber-50/40' : ''"
              >
                <td class="px-4 py-3">
                  <p class="font-mono text-xs font-bold text-slate-900">{{ log.client_uuid }}</p>
                  <p class="text-xs text-slate-500">{{ log.device?.device_name || 'Perangkat' }} • {{ log.user?.name || '—' }}</p>
                </td>
                <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">
                  {{ formatDateTime(log.synced_at || log.created_at) }}
                </td>
                <td class="px-4 py-3 whitespace-nowrap">
                  <StatusBadge :status="log.status" />
                </td>
                <td class="px-4 py-3 text-xs space-y-1.5">
                  <p v-if="log.error_message" class="text-red-600 font-semibold">{{ log.error_message }}</p>
                  <template v-else-if="log.has_stock_conflict && log.conflict_details?.length">
                    <div
                      v-for="(c, idx) in log.conflict_details"
                      :key="idx"
                      class="p-2.5 rounded-xl bg-white border border-amber-200 text-amber-950 pos-num"
                    >
                      <strong>{{ c.product_name }}</strong> ({{ c.sku }}): Stok
                      <span class="font-bold">{{ c.before_qty }}</span> →
                      <span class="font-bold text-red-600">{{ c.after_qty }}</span>
                      (dijual {{ c.requested_base_qty }})
                    </div>
                    <p v-if="log.conflict_resolved_at" class="text-green-700 font-semibold">
                      Direkonsiliasi oleh {{ log.resolved_by?.name || 'Admin' }} • {{ formatDateTime(log.conflict_resolved_at) }}
                    </p>
                  </template>
                  <span v-else class="text-slate-500">Sinkronisasi normal</span>
                </td>
                <td class="px-4 py-3 text-right whitespace-nowrap">
                  <AppButton
                    v-if="log.has_stock_conflict && !log.conflict_resolved_at && canResolveConflicts"
                    variant="success"
                    size="sm"
                    @click="handleResolveConflict(log.id)"
                  >
                    <Check class="w-3.5 h-3.5" /> Selesai Rekonsiliasi
                  </AppButton>
                  <span v-else-if="log.conflict_resolved_at" class="text-xs text-green-700 font-bold">Terselesaikan</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </template>

    <!-- TAB 3: PERANGKAT TERDAFTAR -->
    <template v-else-if="tab === 'devices'">
      <div v-if="!sync.isOnline" class="p-6 bg-amber-50 border border-amber-200 rounded-2xl text-sm text-amber-800">
        Daftar perangkat terdaftar hanya dapat dilihat saat online.
      </div>
      <div v-else class="card-surface overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Perangkat</th>
              <th class="px-4 py-3.5 font-semibold">Cabang & Pengguna</th>
              <th class="px-4 py-3.5 font-semibold">Pull Terakhir</th>
              <th class="px-4 py-3.5 font-semibold">Push Terakhir</th>
              <th class="px-4 py-3.5 font-semibold">Aktif Terakhir</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-if="loadingDevices">
              <td colspan="5" class="px-4 py-10 text-center text-slate-400 text-xs">Memuat daftar perangkat...</td>
            </tr>
            <tr v-else-if="!devices.length">
              <td colspan="5" class="px-4 py-10 text-center text-slate-400 text-xs">Belum ada perangkat tersinkronisasi.</td>
            </tr>
            <tr v-for="d in devices" :key="d.id" class="hover:bg-slate-50/80">
              <td class="px-4 py-3">
                <p class="font-bold text-slate-900">{{ d.device_name || d.device_uuid }}</p>
                <p class="text-xs text-slate-500">{{ d.platform || 'web-pwa' }} • v{{ d.app_version || '1.0.0' }}</p>
              </td>
              <td class="px-4 py-3 text-xs">
                <p class="font-semibold text-slate-800">{{ d.branch?.name || '—' }}</p>
                <p class="text-slate-500">{{ d.user?.name || '—' }}</p>
              </td>
              <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">{{ formatDateTime(d.last_pulled_at) }}</td>
              <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">{{ formatDateTime(d.last_pushed_at) }}</td>
              <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">{{ formatDateTime(d.last_seen_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <!-- Confirm Clear Synced Modal -->
    <Teleport to="body">
      <div v-if="showClearConfirm" @click.self="showClearConfirm = false" class="fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
              <Trash2 class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Bersihkan Outbox Tersinkronisasi?</h3>
              <p class="text-xs text-slate-500 mt-1">
                Hanya riwayat lokal yang sudah terkonfirmasi <strong>Synced</strong> yang akan dihapus dari browser. Data di server tetap utuh.
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" size="sm" @click="showClearConfirm = false">Batal</AppButton>
            <AppButton variant="primary" size="sm" @click="executeClearSynced">Bersihkan</AppButton>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Local Receipt Reprint Modal -->
    <ReceiptPrintModal :show="showReceiptModal" :transaction="receiptTx" @close="showReceiptModal = false" />
  </div>
</template>
