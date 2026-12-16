<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ArrowDownLeft,
  ArrowUpRight,
  SlidersHorizontal,
  ArrowLeftRight,
  ClipboardCheck,
  Package,
  RefreshCw,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

const sync = useSyncStore();
const toast = useToast();

const tab = ref<'stocks' | 'movements' | 'opname'>('stocks');
const stocks = ref<any[]>([]);
const movements = ref<any[]>([]);
const movementsPage = ref(1);
const movementsLastPage = ref(1);
const movementsTotal = ref(0);
const products = ref<any[]>([]);
const branches = ref<any[]>([]);
const opnameHistory = ref<any[]>([]);

const loading = ref(false);
const searchStock = ref('');
const statusFilter = ref<'' | 'safe' | 'low' | 'out'>('');

// Quick Action Movement Drawer
const showMoveDrawer = ref(false);
const moveSaving = ref(false);
const moveError = ref('');
const moveForm = reactive({
  action: 'in' as 'in' | 'out' | 'adjustment' | 'transfer',
  product_id: '' as string | number,
  product_variant_id: '' as string | number,
  quantity: 1,
  to_branch_id: '' as string | number,
  notes: '',
});

// Stock Opname state (table keyed by stock row id)
const opnameInputs = reactive<Record<number, { physical_qty: number | ''; notes: string }>>({});
const opnameNotes = ref('');
const opnameSaving = ref(false);

const selectedProductForMove = computed(() =>
  products.value.find((p) => Number(p.id) === Number(moveForm.product_id))
);

function getStockStatus(s: any): 'safe' | 'low' | 'out' {
  const qty = Number(s.quantity || 0);
  const min = Number(s.variant?.min_stock ?? s.product?.min_stock ?? 0);
  if (qty <= 0) return 'out';
  if (qty <= min) return 'low';
  return 'safe';
}

function getStockPercent(s: any): number {
  const qty = Math.max(0, Number(s.quantity || 0));
  const min = Math.max(1, Number(s.variant?.min_stock ?? s.product?.min_stock ?? 5));
  return Math.min(100, Math.round((qty / (min * 2)) * 100));
}

const filteredStocks = computed(() => {
  const q = searchStock.value.trim().toLowerCase();
  return stocks.value.filter((s) => {
    const st = getStockStatus(s);
    if (statusFilter.value && st !== statusFilter.value) return false;
    if (!q) return true;
    const name = `${s.product?.name || ''} ${s.variant?.name || ''}`.toLowerCase();
    const sku = (s.variant?.sku ?? s.product?.sku ?? '').toLowerCase();
    return name.includes(q) || sku.includes(q);
  });
});

const opnameChangedItems = computed(() => {
  return stocks.value
    .map((s) => {
      const entry = opnameInputs[s.id];
      if (!entry || entry.physical_qty === '' || entry.physical_qty === null) return null;
      const sys = Number(s.quantity || 0);
      const phys = Number(entry.physical_qty);
      const diff = Number((phys - sys).toFixed(4));
      return {
        stock_id: s.id,
        product_id: s.product_id,
        product_variant_id: s.product_variant_id || null,
        system_qty: sys,
        physical_qty: phys,
        diff,
        notes: entry.notes || undefined,
      };
    })
    .filter((item): item is NonNullable<typeof item> => item !== null && item.diff !== 0);
});

const actionMeta: Record<string, { title: string; subtitle: string; btnLabel: string }> = {
  in: { title: 'Catat Stok Masuk', subtitle: 'Tambah stok barang ke cabang aktif', btnLabel: 'Simpan Stok Masuk' },
  out: { title: 'Catat Stok Keluar', subtitle: 'Kurangi stok karena rusak, dipakai internal, atau hilang', btnLabel: 'Simpan Stok Keluar' },
  adjustment: { title: 'Penyesuaian Stok (+/-)', subtitle: 'Masukkan angka positif untuk menambah atau negatif untuk mengurangi', btnLabel: 'Simpan Penyesuaian' },
  transfer: { title: 'Transfer Antar Cabang', subtitle: 'Pindahkan stok dari cabang aktif ke cabang tujuan', btnLabel: 'Proses Transfer' },
};

const formatDateTime = (val?: string | null) => {
  if (!val) return '—';
  return new Date(val).toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

async function loadAll(mPage = 1) {
  loading.value = true;
  try {
    const [s, m, p, b, op] = await Promise.all([
      http.get('/inventory/stocks'),
      http.get('/inventory/movements', { params: { page: mPage } }),
      http.get('/products', { params: { per_page: 200 } }),
      http.get('/branches').catch(() => ({ data: { data: [] } })),
      http.get('/inventory/stock-opnames').catch(() => ({ data: { data: [] } })),
    ]);
    stocks.value = s.data.data ?? [];
    movements.value = m.data.data ?? [];
    movementsPage.value = m.data.current_page ?? 1;
    movementsLastPage.value = m.data.last_page ?? 1;
    movementsTotal.value = m.data.total ?? movements.value.length;
    products.value = (p.data.data ?? []).filter((item: any) => item.track_stock);
    branches.value = b.data.data ?? [];
    opnameHistory.value = op.data.data ?? [];

    // Initialize opname inputs with current system quantity
    for (const row of stocks.value) {
      opnameInputs[row.id] = {
        physical_qty: Number(row.quantity || 0),
        notes: '',
      };
    }
  } catch {
    toast.error('Gagal memuat data inventori.');
  } finally {
    loading.value = false;
  }
}

function openQuickMove(
  action: 'in' | 'out' | 'adjustment' | 'transfer',
  prefill?: { product_id?: number; product_variant_id?: number | null }
) {
  moveError.value = '';
  moveForm.action = action;
  moveForm.product_id = prefill?.product_id ?? '';
  moveForm.product_variant_id = prefill?.product_variant_id ?? '';
  moveForm.quantity = 1;
  moveForm.to_branch_id = '';
  moveForm.notes = '';
  showMoveDrawer.value = true;
}

async function submitMovement() {
  moveSaving.value = true;
  moveError.value = '';
  try {
    await http.post('/inventory/movements', {
      action: moveForm.action,
      product_id: Number(moveForm.product_id),
      product_variant_id: moveForm.product_variant_id ? Number(moveForm.product_variant_id) : null,
      quantity: moveForm.quantity,
      to_branch_id: moveForm.action === 'transfer' ? Number(moveForm.to_branch_id) : undefined,
      notes: moveForm.notes || undefined,
    });
    toast.success('Mutasi stok berhasil dicatat.');
    showMoveDrawer.value = false;
    sync.markCatalogDirty(true);
    await loadAll(1);
  } catch (err: any) {
    moveError.value = err.response?.data?.message || 'Gagal mencatat mutasi stok.';
    toast.error(moveError.value);
  } finally {
    moveSaving.value = false;
  }
}

async function submitOpname() {
  if (opnameChangedItems.value.length === 0) {
    toast.warning('Belum ada perubahan jumlah fisik dibanding stok sistem.');
    return;
  }
  opnameSaving.value = true;
  try {
    await http.post('/inventory/stock-opnames', {
      finalize: true,
      notes: opnameNotes.value || 'Stock opname berkala',
      items: opnameChangedItems.value.map((i) => ({
        product_id: i.product_id,
        product_variant_id: i.product_variant_id,
        physical_qty: i.physical_qty,
        notes: i.notes,
      })),
    });
    toast.success(`Stock opname selesai untuk ${opnameChangedItems.value.length} item.`);
    opnameNotes.value = '';
    sync.markCatalogDirty(true);
    await loadAll(1);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memfinalisasi stock opname.');
  } finally {
    opnameSaving.value = false;
  }
}

function movementTypeLabel(t: string): string {
  const map: Record<string, string> = {
    in: 'Stok Masuk',
    out: 'Stok Keluar',
    sale: 'Penjualan',
    purchase: 'Pembelian (PO)',
    adjustment: 'Penyesuaian',
    opname: 'Stock Opname',
    return: 'Retur',
    transfer_in: 'Transfer Masuk',
    transfer_out: 'Transfer Keluar',
  };
  return map[t] || t;
}

onMounted(() => loadAll(1));
</script>

<template>
  <div class="space-y-5">
    <!-- 4 Quick Action Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
      <button
        type="button"
        @click="openQuickMove('in')"
        class="card-surface p-4 text-left hover:border-green-300 hover:shadow-sm transition-all active:scale-[0.98] flex items-center gap-3.5 cursor-pointer"
      >
        <div class="w-11 h-11 rounded-xl bg-green-50 text-green-600 flex items-center justify-center shrink-0">
          <ArrowDownLeft class="w-5 h-5" />
        </div>
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-900 truncate">Stok Masuk</p>
          <p class="text-xs text-slate-500 truncate">Tambah stok baru</p>
        </div>
      </button>

      <button
        type="button"
        @click="openQuickMove('out')"
        class="card-surface p-4 text-left hover:border-red-300 hover:shadow-sm transition-all active:scale-[0.98] flex items-center gap-3.5 cursor-pointer"
      >
        <div class="w-11 h-11 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
          <ArrowUpRight class="w-5 h-5" />
        </div>
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-900 truncate">Stok Keluar</p>
          <p class="text-xs text-slate-500 truncate">Rusak / pemakaian</p>
        </div>
      </button>

      <button
        type="button"
        @click="openQuickMove('adjustment')"
        class="card-surface p-4 text-left hover:border-amber-300 hover:shadow-sm transition-all active:scale-[0.98] flex items-center gap-3.5 cursor-pointer"
      >
        <div class="w-11 h-11 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
          <SlidersHorizontal class="w-5 h-5" />
        </div>
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-900 truncate">Penyesuaian</p>
          <p class="text-xs text-slate-500 truncate">Koreksi +/- cepat</p>
        </div>
      </button>

      <button
        type="button"
        @click="openQuickMove('transfer')"
        class="card-surface p-4 text-left hover:border-indigo-300 hover:shadow-sm transition-all active:scale-[0.98] flex items-center gap-3.5 cursor-pointer"
      >
        <div class="w-11 h-11 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
          <ArrowLeftRight class="w-5 h-5" />
        </div>
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-900 truncate">Transfer Cabang</p>
          <p class="text-xs text-slate-500 truncate">Kirim ke cabang lain</p>
        </div>
      </button>
    </div>

    <!-- Tabs -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70">
        <button
          type="button"
          @click="tab = 'stocks'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer"
          :class="tab === 'stocks' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          Stok Cabang ({{ stocks.length }})
        </button>
        <button
          type="button"
          @click="tab = 'movements'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer"
          :class="tab === 'movements' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          Riwayat Pergerakan
        </button>
        <button
          type="button"
          @click="tab = 'opname'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="tab === 'opname' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <ClipboardCheck class="w-3.5 h-3.5" /> Stock Opname
        </button>
      </div>

      <AppButton variant="secondary" size="sm" @click="loadAll(movementsPage)">
        <RefreshCw class="w-3.5 h-3.5" /> Segarkan
      </AppButton>
    </div>

    <!-- TAB 1: Stok Cabang -->
    <DataTableShell
      v-if="tab === 'stocks'"
      v-model:search="searchStock"
      search-placeholder="Cari nama produk, varian, atau SKU..."
      :loading="loading"
      :empty="filteredStocks.length === 0"
      empty-title="Data stok kosong"
      empty-description="Belum ada item inventori yang cocok dengan pencarian atau filter Anda."
    >
      <template #filters>
        <select v-model="statusFilter" class="field-input h-10 w-auto min-w-[140px]">
          <option value="">Semua Kondisi</option>
          <option value="safe">Stok Aman</option>
          <option value="low">Stok Menipis</option>
          <option value="out">Stok Habis</option>
        </select>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Produk</th>
            <th class="px-4 py-3.5 font-semibold">SKU</th>
            <th class="px-4 py-3.5 font-semibold w-48">Level Stok</th>
            <th class="px-4 py-3.5 font-semibold text-right">Qty</th>
            <th class="px-4 py-3.5 font-semibold text-right">Minimum</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="s in filteredStocks" :key="s.id" class="hover:bg-slate-50/80">
            <td class="px-4 py-3">
              <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-slate-100 text-slate-500 flex items-center justify-center shrink-0">
                  <Package class="w-4 h-4" />
                </div>
                <div>
                  <p class="font-semibold text-slate-900">{{ s.product?.name }}</p>
                  <p v-if="s.variant" class="text-xs text-indigo-600 font-medium">{{ s.variant.name }}</p>
                </div>
              </div>
            </td>
            <td class="px-4 py-3 font-mono text-xs text-slate-500">{{ s.variant?.sku ?? s.product?.sku }}</td>
            <td class="px-4 py-3">
              <div class="w-full h-2 rounded-full bg-slate-100 overflow-hidden">
                <div
                  class="h-full rounded-full transition-all"
                  :class="{
                    'bg-green-500': getStockStatus(s) === 'safe',
                    'bg-amber-500': getStockStatus(s) === 'low',
                    'bg-red-500': getStockStatus(s) === 'out',
                  }"
                  :style="{ width: `${getStockPercent(s)}%` }"
                />
              </div>
            </td>
            <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num whitespace-nowrap">
              {{ Number(s.quantity) }} <span class="font-normal text-xs text-slate-500">{{ s.product?.base_unit?.short_name }}</span>
            </td>
            <td class="px-4 py-3 text-right text-slate-500 pos-num">
              {{ Number(s.variant?.min_stock ?? s.product?.min_stock ?? 0) }}
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <StatusBadge :status="getStockStatus(s)" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <AppButton
                variant="secondary"
                size="sm"
                @click="openQuickMove('in', { product_id: s.product_id, product_variant_id: s.product_variant_id })"
              >
                + Tambah
              </AppButton>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- TAB 2: Riwayat Pergerakan -->
    <DataTableShell
      v-else-if="tab === 'movements'"
      hide-search
      :loading="loading"
      :empty="movements.length === 0"
      empty-title="Belum ada pergerakan stok"
      empty-description="Setiap penjualan, pembelian, stok masuk, dan opname akan terekam di sini."
      :page="movementsPage"
      :last-page="movementsLastPage"
      :total="movementsTotal"
      @page-change="loadAll"
    >
      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Waktu</th>
            <th class="px-4 py-3.5 font-semibold">Produk</th>
            <th class="px-4 py-3.5 font-semibold">Jenis</th>
            <th class="px-4 py-3.5 font-semibold text-right">Sebelum</th>
            <th class="px-4 py-3.5 font-semibold text-right">Perubahan</th>
            <th class="px-4 py-3.5 font-semibold text-right">Sesudah</th>
            <th class="px-4 py-3.5 font-semibold">Catatan / Petugas</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="m in movements" :key="m.id" class="hover:bg-slate-50/80">
            <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">{{ formatDateTime(m.created_at) }}</td>
            <td class="px-4 py-3">
              <p class="font-semibold text-slate-900">{{ m.product?.name }}</p>
              <p v-if="m.variant" class="text-xs text-slate-500">{{ m.variant.name }}</p>
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-slate-100 text-slate-700">
                {{ movementTypeLabel(m.type) }}
              </span>
            </td>
            <td class="px-4 py-3 text-right text-slate-500 pos-num">{{ Number(m.before_qty) }}</td>
            <td
              class="px-4 py-3 text-right font-bold pos-num"
              :class="Number(m.change_qty) >= 0 ? 'text-green-600' : 'text-red-600'"
            >
              {{ Number(m.change_qty) > 0 ? `+${Number(m.change_qty)}` : Number(m.change_qty) }}
            </td>
            <td class="px-4 py-3 text-right font-semibold text-slate-900 pos-num">{{ Number(m.after_qty) }}</td>
            <td class="px-4 py-3 text-xs text-slate-500 max-w-xs truncate">
              <span>{{ m.notes || '—' }}</span>
              <span v-if="m.user?.name" class="text-slate-400"> • {{ m.user.name }}</span>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- TAB 3: Stock Opname -->
    <div v-else class="space-y-5">
      <div class="card-surface overflow-hidden">
        <div class="p-4 border-b border-slate-100 flex flex-col md:flex-row md:items-center justify-between gap-3">
          <div>
            <h3 class="text-sm font-bold text-slate-900">Hitung Fisik Stok (Stock Opname)</h3>
            <p class="text-xs text-slate-500 mt-0.5">
              Ubah kolom <strong>Qty Fisik</strong> pada item yang berbeda. Selisih dihitung otomatis dan disesuaikan saat finalisasi.
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-2.5">
            <input
              v-model="opnameNotes"
              placeholder="Catatan sesi opname (opsional)"
              class="field-input h-10 w-56 text-xs"
            />
            <AppButton
              variant="primary"
              size="md"
              :loading="opnameSaving"
              :disabled="opnameChangedItems.length === 0"
              @click="submitOpname"
            >
              <ClipboardCheck class="w-4 h-4" />
              Finalisasi ({{ opnameChangedItems.length }} Selisih)
            </AppButton>
          </div>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3 font-semibold">Produk / Varian</th>
                <th class="px-4 py-3 font-semibold text-right">Stok Sistem</th>
                <th class="px-4 py-3 font-semibold text-right w-36">Qty Fisik</th>
                <th class="px-4 py-3 font-semibold text-right">Selisih</th>
                <th class="px-4 py-3 font-semibold">Catatan Item</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr
                v-for="s in stocks"
                :key="s.id"
                :class="
                  opnameInputs[s.id] && Number(opnameInputs[s.id].physical_qty) !== Number(s.quantity)
                    ? 'bg-indigo-50/40'
                    : 'hover:bg-slate-50/70'
                "
              >
                <td class="px-4 py-2.5">
                  <p class="font-semibold text-slate-900">{{ s.product?.name }}</p>
                  <p class="text-xs text-slate-500 font-mono">
                    {{ s.variant?.sku ?? s.product?.sku }}
                    <span v-if="s.variant" class="font-sans text-indigo-600"> • {{ s.variant.name }}</span>
                  </p>
                </td>
                <td class="px-4 py-2.5 text-right font-semibold text-slate-700 pos-num">
                  {{ Number(s.quantity) }} {{ s.product?.base_unit?.short_name }}
                </td>
                <td class="px-4 py-2.5 text-right">
                  <input
                    v-if="opnameInputs[s.id]"
                    v-model.number="opnameInputs[s.id].physical_qty"
                    type="number"
                    min="0"
                    step="any"
                    class="field-input h-9 text-right pos-num w-28 ml-auto"
                  />
                </td>
                <td class="px-4 py-2.5 text-right pos-num font-bold">
                  <template v-if="opnameInputs[s.id]">
                    <span
                      v-if="Number(opnameInputs[s.id].physical_qty) - Number(s.quantity) > 0"
                      class="text-green-600"
                    >
                      +{{ Number((Number(opnameInputs[s.id].physical_qty) - Number(s.quantity)).toFixed(2)) }}
                    </span>
                    <span
                      v-else-if="Number(opnameInputs[s.id].physical_qty) - Number(s.quantity) < 0"
                      class="text-red-600"
                    >
                      {{ Number((Number(opnameInputs[s.id].physical_qty) - Number(s.quantity)).toFixed(2)) }}
                    </span>
                    <span v-else class="text-slate-400 font-normal">0</span>
                  </template>
                </td>
                <td class="px-4 py-2.5">
                  <input
                    v-if="opnameInputs[s.id]"
                    v-model="opnameInputs[s.id].notes"
                    placeholder="Alasan selisih..."
                    class="field-input h-9 text-xs"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Riwayat Opname Terbaru -->
      <div v-if="opnameHistory.length > 0" class="card-surface p-5 space-y-3">
        <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500">Riwayat Stock Opname Terbaru</h4>
        <div class="divide-y divide-slate-100">
          <div v-for="op in opnameHistory.slice(0, 6)" :key="op.id" class="py-2.5 flex items-center justify-between gap-3 text-xs">
            <div>
              <p class="font-semibold text-slate-800">{{ op.reference_number || `OPN-${op.id}` }} — {{ op.notes || 'Opname rutin' }}</p>
              <p class="text-slate-500 mt-0.5">{{ formatDateTime(op.created_at) }} • {{ op.items?.length ?? 0 }} item diperiksa</p>
            </div>
            <StatusBadge :status="op.status === 'finalized' ? 'completed' : 'draft'" :label="op.status === 'finalized' ? 'Final' : op.status" />
          </div>
        </div>
      </div>
    </div>

    <!-- Slide-Over Drawer Mutasi Stok -->
    <SlideOverDrawer
      :show="showMoveDrawer"
      :title="actionMeta[moveForm.action].title"
      :subtitle="actionMeta[moveForm.action].subtitle"
      width="md"
      @close="showMoveDrawer = false"
    >
      <div v-if="moveError" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ moveError }}
      </div>

      <form id="inventory-move-form" @submit.prevent="submitMovement" class="space-y-4">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Jenis Aksi</label>
          <select v-model="moveForm.action" class="field-input">
            <option value="in">Stok Masuk (+)</option>
            <option value="out">Stok Keluar (-)</option>
            <option value="adjustment">Penyesuaian (+/-)</option>
            <option value="transfer">Transfer Antar Cabang</option>
          </select>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Produk *</label>
          <select
            v-model="moveForm.product_id"
            required
            @change="moveForm.product_variant_id = ''"
            class="field-input"
          >
            <option value="">-- Pilih Produk --</option>
            <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} ({{ p.sku }})</option>
          </select>
        </div>

        <div v-if="selectedProductForMove?.variants?.length">
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Varian *</label>
          <select v-model="moveForm.product_variant_id" required class="field-input">
            <option value="">-- Pilih Varian --</option>
            <option v-for="v in selectedProductForMove.variants" :key="v.id" :value="v.id">
              {{ v.name }} ({{ v.sku }})
            </option>
          </select>
        </div>

        <div v-if="moveForm.action === 'transfer'">
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Cabang Tujuan *</label>
          <select v-model="moveForm.to_branch_id" required class="field-input">
            <option value="">-- Pilih Cabang Tujuan --</option>
            <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kuantitas *</label>
          <input
            v-model.number="moveForm.quantity"
            type="number"
            step="any"
            required
            class="field-input pos-num"
          />
          <p v-if="moveForm.action === 'adjustment'" class="text-[11px] text-slate-500 mt-1">
            Gunakan angka negatif (mis. -3) untuk mengurangi, atau positif (mis. 5) untuk menambah.
          </p>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan</label>
          <textarea v-model="moveForm.notes" rows="2" placeholder="Alasan mutasi stok (opsional)..." class="field-input" />
        </div>
      </form>

      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showMoveDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="inventory-move-form" variant="primary" :loading="moveSaving">
            {{ actionMeta[moveForm.action].btnLabel }}
          </AppButton>
        </div>
      </template>
    </SlideOverDrawer>
  </div>
</template>
