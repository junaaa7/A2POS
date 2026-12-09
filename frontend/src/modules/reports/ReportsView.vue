<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  FileText,
  FileSpreadsheet,
  TrendingUp,
  DollarSign,
  Award,
  Boxes,
  WalletCards,
  CreditCard,
  Filter,
  Loader2,
  Receipt,
  RotateCcw,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import KpiCard from '../../components/ui/KpiCard.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const toast = useToast();

type ReportTab = 'sales' | 'gross-profit' | 'top-products' | 'inventory' | 'expenses' | 'payments';

const tabs: Array<{ key: ReportTab; label: string; slug: string; icon: any }> = [
  { key: 'sales', label: 'Penjualan', slug: 'Laporan-Penjualan', icon: TrendingUp },
  { key: 'gross-profit', label: 'Laba Kotor', slug: 'Laporan-Laba-Kotor', icon: DollarSign },
  { key: 'top-products', label: 'Produk Terlaris', slug: 'Laporan-Produk-Terlaris', icon: Award },
  { key: 'inventory', label: 'Stok & Valuasi', slug: 'Laporan-Stok-Inventori', icon: Boxes },
  { key: 'expenses', label: 'Pengeluaran', slug: 'Laporan-Pengeluaran', icon: WalletCards },
  { key: 'payments', label: 'Metode Pembayaran', slug: 'Laporan-Metode-Pembayaran', icon: CreditCard },
];

const activeTab = ref<ReportTab>('sales');
const loading = ref(true);
const exporting = ref<'pdf' | 'xlsx' | null>(null);
const report = ref<any>(null);
const availableBranches = ref<Array<{ id: number; code: string; name: string }>>([]);
const hoveredBarIdx = ref<number | null>(null);

const today = new Date();
const firstDay = new Date(today.getFullYear(), today.getMonth(), 1).toISOString().slice(0, 10);
const todayStr = today.toISOString().slice(0, 10);

const filters = reactive({
  date_from: firstDay,
  date_to: todayStr,
  period: 'daily' as 'daily' | 'weekly' | 'monthly' | 'yearly',
  branch_id: '' as string | number,
});

const formatIDR = (val: string | number | null | undefined) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

const formatNum = (val: string | number | null | undefined) => {
  const num = Number(val) || 0;
  return Number.isInteger(num) ? num.toLocaleString('id-ID') : num.toLocaleString('id-ID', { maximumFractionDigits: 2 });
};

const salesChartMax = computed(() => {
  const list = report.value?.series ?? [];
  const maxVal = Math.max(...list.map((r: any) => Number(r.net_sales || 0)), 1);
  return maxVal;
});

const topProductMax = computed(() => {
  const list = report.value?.items ?? [];
  return Math.max(...list.map((r: any) => Number(r.net_revenue || 0)), 1);
});

const paymentTotalNet = computed(() => {
  const list = report.value?.items ?? [];
  return Math.max(
    list.reduce((s: number, r: any) => s + Math.max(0, Number(r.net_amount || 0)), 0),
    1
  );
});

async function fetchReport() {
  loading.value = true;
  try {
    const { data } = await http.get(`/reports/${activeTab.value}`, {
      params: {
        date_from: filters.date_from || undefined,
        date_to: filters.date_to || undefined,
        period: activeTab.value === 'sales' ? filters.period : undefined,
        branch_id: filters.branch_id !== '' ? filters.branch_id : undefined,
      },
    });
    report.value = data;
    if (Array.isArray(data.available_branches)) {
      availableBranches.value = data.available_branches;
    }
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memuat laporan.');
  } finally {
    loading.value = false;
  }
}

function selectTab(key: ReportTab) {
  activeTab.value = key;
  hoveredBarIdx.value = null;
  fetchReport();
}

async function exportReport(format: 'pdf' | 'xlsx') {
  exporting.value = format;
  try {
    const response = await http.post(
      `/reports/${activeTab.value}/export`,
      {
        format,
        date_from: filters.date_from || undefined,
        date_to: filters.date_to || undefined,
        period: activeTab.value === 'sales' ? filters.period : undefined,
        branch_id: filters.branch_id !== '' ? filters.branch_id : undefined,
      },
      { responseType: 'blob' }
    );

    const tabMeta = tabs.find((t) => t.key === activeTab.value);
    const defaultName = `A2POS-${tabMeta?.slug || 'Laporan'}-${new Date().toISOString().slice(0, 10)}.${format}`;

    const contentDisposition = response.headers['content-disposition'] as string | undefined;
    let filename = defaultName;
    if (contentDisposition) {
      const match = contentDisposition.match(/filename="?([^"]+)"?/i);
      if (match?.[1]) filename = match[1];
    }

    const blob = new Blob([response.data], {
      type:
        format === 'pdf'
          ? 'application/pdf'
          : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    });
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
    toast.success(`Laporan berhasil diekspor (${filename}).`);
  } catch (err: any) {
    toast.error(err.response?.data?.message || `Gagal mengekspor laporan ke ${format.toUpperCase()}.`);
  } finally {
    exporting.value = null;
  }
}

onMounted(fetchReport);
</script>

<template>
  <div class="space-y-5">
    <!-- Pill Tabs -->
    <div class="flex gap-1.5 overflow-x-auto no-scrollbar pb-1">
      <button
        v-for="t in tabs"
        :key="t.key"
        type="button"
        @click="selectTab(t.key)"
        :class="
          activeTab === t.key
            ? 'bg-indigo-600 text-white shadow-xs border-indigo-600'
            : 'bg-white text-slate-600 border-slate-200/90 hover:border-slate-300 hover:text-slate-900'
        "
        class="px-3.5 py-2.5 text-xs sm:text-sm font-semibold border rounded-xl whitespace-nowrap inline-flex items-center gap-2 transition-all cursor-pointer"
      >
        <component :is="t.icon" class="w-4 h-4 shrink-0" />
        <span>{{ t.label }}</span>
      </button>
    </div>

    <!-- Sticky Filter & Export Bar -->
    <form
      @submit.prevent="fetchReport"
      class="sticky top-16 z-10 card-surface p-4 flex flex-col xl:flex-row xl:items-end justify-between gap-3 bg-white/95 backdrop-blur"
    >
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:flex lg:flex-wrap items-end gap-3">
        <div v-if="activeTab !== 'inventory'">
          <label class="block text-[11px] font-semibold text-slate-500 mb-1">Tanggal Mulai</label>
          <input v-model="filters.date_from" type="date" class="field-input h-10 text-xs" />
        </div>
        <div v-if="activeTab !== 'inventory'">
          <label class="block text-[11px] font-semibold text-slate-500 mb-1">Tanggal Selesai</label>
          <input v-model="filters.date_to" type="date" class="field-input h-10 text-xs" />
        </div>
        <div v-if="activeTab === 'sales'">
          <label class="block text-[11px] font-semibold text-slate-500 mb-1">Periode</label>
          <select v-model="filters.period" class="field-input h-10 text-xs">
            <option value="daily">Harian</option>
            <option value="weekly">Mingguan</option>
            <option value="monthly">Bulanan</option>
            <option value="yearly">Tahunan</option>
          </select>
        </div>
        <div v-if="availableBranches.length > 0">
          <label class="block text-[11px] font-semibold text-slate-500 mb-1">Cabang</label>
          <select v-model="filters.branch_id" class="field-input h-10 text-xs min-w-[160px]">
            <option value="">Cabang Aktif</option>
            <option value="all">Semua Cabang</option>
            <option v-for="b in availableBranches" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
        </div>
        <AppButton type="submit" variant="primary" size="md">
          <Filter class="w-3.5 h-3.5" /> Tampilkan
        </AppButton>
      </div>

      <!-- Export Buttons -->
      <div class="flex items-center gap-2 shrink-0">
        <button
          type="button"
          :disabled="loading || exporting !== null"
          @click="exportReport('pdf')"
          class="h-10 px-3.5 rounded-xl border border-red-200 bg-red-50 hover:bg-red-100 disabled:opacity-50 text-red-700 text-xs font-semibold inline-flex items-center gap-1.5 cursor-pointer transition-colors"
        >
          <Loader2 v-if="exporting === 'pdf'" class="w-4 h-4 animate-spin" />
          <FileText v-else class="w-4 h-4" />
          <span>Export PDF</span>
        </button>
        <button
          type="button"
          :disabled="loading || exporting !== null"
          @click="exportReport('xlsx')"
          class="h-10 px-3.5 rounded-xl border border-green-200 bg-green-50 hover:bg-green-100 disabled:opacity-50 text-green-700 text-xs font-semibold inline-flex items-center gap-1.5 cursor-pointer transition-colors"
        >
          <Loader2 v-if="exporting === 'xlsx'" class="w-4 h-4 animate-spin" />
          <FileSpreadsheet v-else class="w-4 h-4" />
          <span>Export Excel (.xlsx)</span>
        </button>
      </div>
    </form>

    <!-- Loading Skeleton -->
    <div v-if="loading" class="space-y-4 animate-pulse">
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div v-for="n in 4" :key="n" class="h-28 rounded-2xl bg-white border border-slate-200/80" />
      </div>
      <div class="h-64 rounded-2xl bg-white border border-slate-200/80" />
    </div>

    <template v-else-if="report">
      <!-- 1. SALES REPORT -->
      <template v-if="activeTab === 'sales' && report.type === 'sales'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KpiCard
            label="Penjualan Neto"
            :value="formatIDR(report.summary.net_sales)"
            :subtext="`${report.summary.transaction_count} transaksi selesai`"
            :icon="TrendingUp"
            tone="indigo"
          />
          <KpiCard
            label="Penjualan Bruto"
            :value="formatIDR(report.summary.gross_sales)"
            :subtext="`Rata-rata ${formatIDR(report.summary.average_order_value)} / struk`"
            :icon="Receipt"
            tone="slate"
          />
          <KpiCard
            label="Diskon & Pajak"
            :value="formatIDR(report.summary.total_discounts)"
            :subtext="`Pajak terkumpul: ${formatIDR(report.summary.total_tax)}`"
            :icon="DollarSign"
            tone="amber"
          />
          <KpiCard
            label="Total Retur / Refund"
            :value="formatIDR(report.summary.total_refunds)"
            subtext="Pengembalian dana periode ini"
            :icon="RotateCcw"
            tone="red"
          />
        </div>

        <!-- Visual Bar Chart Tren Penjualan -->
        <div v-if="report.series?.length" class="card-surface p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-sm font-bold text-slate-900">Grafik Tren Penjualan Neto</h3>
              <p class="text-xs text-slate-500">Arahkan kursor pada batang untuk melihat detail nilai rupiah</p>
            </div>
            <span class="text-xs font-semibold text-indigo-600 pos-num">
              {{ report.series.length }} titik periode
            </span>
          </div>
          <div class="h-48 flex items-end gap-2 pt-6 overflow-x-auto no-scrollbar">
            <div
              v-for="(row, idx) in report.series.slice(-24)"
              :key="row.period_key"
              @mouseenter="hoveredBarIdx = Number(idx)"
              @mouseleave="hoveredBarIdx = null"
              class="flex-1 min-w-[28px] h-full flex flex-col justify-end items-center relative group"
            >
              <div
                v-if="hoveredBarIdx === Number(idx)"
                class="absolute -top-8 z-10 px-2.5 py-1 rounded-lg bg-slate-900 text-white text-[11px] font-semibold whitespace-nowrap shadow-lg pos-num"
              >
                {{ row.label }}: {{ formatIDR(row.net_sales) }}
              </div>
              <div
                class="w-full max-w-[36px] rounded-t-lg transition-all duration-200"
                :class="hoveredBarIdx === Number(idx) ? 'bg-indigo-600' : 'bg-indigo-500/80 hover:bg-indigo-600'"
                :style="{ height: `${Math.max(4, Math.round((Math.max(0, Number(row.net_sales || 0)) / salesChartMax) * 100))}%` }"
              />
              <span class="text-[10px] text-slate-400 mt-1.5 truncate max-w-full pos-num">
                {{ String(row.label).slice(-5) }}
              </span>
            </div>
          </div>
        </div>

        <div class="card-surface overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3.5 font-semibold">Periode</th>
                <th class="px-4 py-3.5 font-semibold text-right">Transaksi</th>
                <th class="px-4 py-3.5 font-semibold text-right">Bruto</th>
                <th class="px-4 py-3.5 font-semibold text-right">Diskon</th>
                <th class="px-4 py-3.5 font-semibold text-right">Pajak</th>
                <th class="px-4 py-3.5 font-semibold text-right">Retur</th>
                <th class="px-4 py-3.5 font-semibold text-right">Neto</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="!report.series?.length">
                <td colspan="7" class="px-4 py-10 text-center text-slate-400 text-xs">Tidak ada data penjualan pada periode ini.</td>
              </tr>
              <tr v-for="row in report.series" :key="row.period_key" class="hover:bg-slate-50/80">
                <td class="px-4 py-3 font-semibold text-slate-900">{{ row.label }}</td>
                <td class="px-4 py-3 text-right pos-num">{{ row.transaction_count }}</td>
                <td class="px-4 py-3 text-right pos-num">{{ formatIDR(row.gross_sales) }}</td>
                <td class="px-4 py-3 text-right text-amber-700 pos-num">{{ formatIDR(row.discounts) }}</td>
                <td class="px-4 py-3 text-right pos-num">{{ formatIDR(row.tax) }}</td>
                <td class="px-4 py-3 text-right text-red-600 pos-num">{{ formatIDR(row.refunds) }}</td>
                <td class="px-4 py-3 text-right font-bold text-indigo-600 pos-num">{{ formatIDR(row.net_sales) }}</td>
              </tr>
            </tbody>
            <tfoot v-if="report.series?.length" class="bg-slate-50 border-t-2 border-slate-200 font-bold text-slate-900">
              <tr>
                <td class="px-4 py-3.5 uppercase text-xs tracking-wider">TOTAL</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ report.summary.transaction_count }}</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatIDR(report.summary.gross_sales) }}</td>
                <td class="px-4 py-3.5 text-right text-amber-700 pos-num">{{ formatIDR(report.summary.total_discounts) }}</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatIDR(report.summary.total_tax) }}</td>
                <td class="px-4 py-3.5 text-right text-red-600 pos-num">{{ formatIDR(report.summary.total_refunds) }}</td>
                <td class="px-4 py-3.5 text-right text-indigo-700 pos-num">{{ formatIDR(report.summary.net_sales) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>

      <!-- 2. GROSS PROFIT REPORT -->
      <template v-else-if="activeTab === 'gross-profit' && report.type === 'gross-profit'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KpiCard
            label="Pendapatan Neto"
            :value="formatIDR(report.summary.net_revenue)"
            :subtext="`Sebelum pajak ${formatIDR(report.summary.sales_before_tax)} • Retur -${formatIDR(report.summary.refunds)}`"
            :icon="TrendingUp"
            tone="indigo"
          />
          <KpiCard
            label="Total HPP (COGS Historis)"
            :value="formatIDR(report.summary.total_cogs)"
            subtext="Berdasarkan snapshot HPP saat transaksi"
            :icon="Boxes"
            tone="amber"
          />
          <KpiCard
            label="Laba Kotor"
            :value="formatIDR(report.summary.gross_profit)"
            subtext="Pendapatan Neto − Total HPP"
            :icon="DollarSign"
            tone="green"
          />
          <KpiCard
            label="Margin Laba Kotor"
            :value="`${report.summary.gross_margin_percent}%`"
            subtext="Rasio efisiensi profitabilitas"
            :icon="Award"
            tone="green"
          />
        </div>

        <div class="card-surface overflow-x-auto">
          <div class="px-4 py-3.5 border-b border-slate-100 text-xs font-bold uppercase tracking-wider text-slate-500">
            Rincian Laba Kotor per Produk
          </div>
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3.5 font-semibold">Produk</th>
                <th class="px-4 py-3.5 font-semibold text-right">Terjual</th>
                <th class="px-4 py-3.5 font-semibold text-right">Retur</th>
                <th class="px-4 py-3.5 font-semibold text-right">Pendapatan Neto</th>
                <th class="px-4 py-3.5 font-semibold text-right">HPP</th>
                <th class="px-4 py-3.5 font-semibold text-right">Laba Kotor</th>
                <th class="px-4 py-3.5 font-semibold text-right">Margin</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="!report.by_product?.length">
                <td colspan="7" class="px-4 py-10 text-center text-slate-400 text-xs">Tidak ada data transaksi pada periode ini.</td>
              </tr>
              <tr v-for="p in report.by_product" :key="p.product_id" class="hover:bg-slate-50/80">
                <td class="px-4 py-3">
                  <p class="font-semibold text-slate-900">{{ p.product_name }}</p>
                  <p class="text-xs text-slate-400 font-mono">{{ p.sku }}</p>
                </td>
                <td class="px-4 py-3 text-right pos-num">{{ formatNum(p.qty_sold) }}</td>
                <td class="px-4 py-3 text-right text-red-600 pos-num">{{ formatNum(p.qty_returned) }}</td>
                <td class="px-4 py-3 text-right pos-num">{{ formatIDR(p.net_revenue) }}</td>
                <td class="px-4 py-3 text-right text-slate-600 pos-num">{{ formatIDR(p.cogs) }}</td>
                <td class="px-4 py-3 text-right font-bold pos-num" :class="p.gross_profit >= 0 ? 'text-green-700' : 'text-red-600'">
                  {{ formatIDR(p.gross_profit) }}
                </td>
                <td class="px-4 py-3 text-right font-semibold pos-num">{{ p.margin_percent }}%</td>
              </tr>
            </tbody>
            <tfoot v-if="report.by_product?.length" class="bg-slate-50 border-t-2 border-slate-200 font-bold text-slate-900">
              <tr>
                <td colspan="3" class="px-4 py-3.5 uppercase text-xs tracking-wider">TOTAL</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatIDR(report.summary.net_revenue) }}</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatIDR(report.summary.total_cogs) }}</td>
                <td class="px-4 py-3.5 text-right text-green-700 pos-num">{{ formatIDR(report.summary.gross_profit) }}</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ report.summary.gross_margin_percent }}%</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>

      <!-- 3. TOP PRODUCTS REPORT -->
      <template v-else-if="activeTab === 'top-products' && report.type === 'top-products'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KpiCard label="Produk Terjual" :value="`${report.summary.product_count} SKU`" :icon="Boxes" tone="slate" />
          <KpiCard label="Total Qty Neto" :value="formatNum(report.summary.total_net_qty)" :icon="Award" tone="amber" />
          <KpiCard label="Total Omzet Neto" :value="formatIDR(report.summary.total_net_revenue)" :icon="TrendingUp" tone="indigo" />
          <KpiCard label="Estimasi Laba Kotor" :value="formatIDR(report.summary.total_gross_profit)" :icon="DollarSign" tone="green" />
        </div>

        <div class="card-surface overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3.5 w-14 font-semibold">Rank</th>
                <th class="px-4 py-3.5 font-semibold">Produk & Kontribusi</th>
                <th class="px-4 py-3.5 font-semibold text-right">Qty Neto</th>
                <th class="px-4 py-3.5 font-semibold text-right">Omzet Neto</th>
                <th class="px-4 py-3.5 font-semibold text-right">HPP</th>
                <th class="px-4 py-3.5 font-semibold text-right">Laba Kotor</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="!report.items?.length">
                <td colspan="6" class="px-4 py-10 text-center text-slate-400 text-xs">Belum ada penjualan produk.</td>
              </tr>
              <tr v-for="item in report.items" :key="item.product_id" class="hover:bg-slate-50/80">
                <td class="px-4 py-3">
                  <span
                    class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs font-bold pos-num"
                    :class="item.rank <= 3 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600'"
                  >
                    {{ item.rank }}
                  </span>
                </td>
                <td class="px-4 py-3 min-w-[220px]">
                  <p class="font-semibold text-slate-900">{{ item.product_name }}</p>
                  <p class="text-[11px] text-slate-400 font-mono">{{ item.sku }}</p>
                  <div class="w-full max-w-[200px] h-1.5 bg-slate-100 rounded-full overflow-hidden mt-1.5">
                    <div
                      class="h-full bg-indigo-500 rounded-full"
                      :style="{ width: `${Math.round((Number(item.net_revenue || 0) / topProductMax) * 100)}%` }"
                    />
                  </div>
                </td>
                <td class="px-4 py-3 text-right font-semibold pos-num">{{ formatNum(item.net_qty) }}</td>
                <td class="px-4 py-3 text-right font-bold text-indigo-600 pos-num">{{ formatIDR(item.net_revenue) }}</td>
                <td class="px-4 py-3 text-right text-slate-600 pos-num">{{ formatIDR(item.cogs) }}</td>
                <td class="px-4 py-3 text-right font-semibold text-green-700 pos-num">{{ formatIDR(item.gross_profit) }}</td>
              </tr>
            </tbody>
            <tfoot v-if="report.items?.length" class="bg-slate-50 border-t-2 border-slate-200 font-bold text-slate-900">
              <tr>
                <td colspan="2" class="px-4 py-3.5 uppercase text-xs tracking-wider">TOTAL</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatNum(report.summary.total_net_qty) }}</td>
                <td class="px-4 py-3.5 text-right text-indigo-700 pos-num">{{ formatIDR(report.summary.total_net_revenue) }}</td>
                <td class="px-4 py-3.5 text-right pos-num">
                  {{ formatIDR((report.summary.total_net_revenue || 0) - (report.summary.total_gross_profit || 0)) }}
                </td>
                <td class="px-4 py-3.5 text-right text-green-700 pos-num">{{ formatIDR(report.summary.total_gross_profit) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>

      <!-- 4. INVENTORY REPORT -->
      <template v-else-if="activeTab === 'inventory' && report.type === 'inventory'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KpiCard
            label="Total SKU / Unit"
            :value="`${report.summary.total_sku} SKU`"
            :subtext="`${formatNum(report.summary.total_units)} total unit stok`"
            :icon="Boxes"
            tone="slate"
          />
          <KpiCard
            label="Kesehatan Stok"
            :value="`${report.summary.safe_count} Aman`"
            :subtext="`Menipis: ${report.summary.low_count} • Habis: ${report.summary.out_count}`"
            :icon="Award"
            :tone="report.summary.out_count > 0 ? 'red' : report.summary.low_count > 0 ? 'amber' : 'green'"
          />
          <KpiCard
            label="Valuasi Modal (HPP)"
            :value="formatIDR(report.summary.total_cost_value)"
            subtext="Total nilai stok berdasar HPP"
            :icon="WalletCards"
            tone="indigo"
          />
          <KpiCard
            label="Potensi Nilai Jual"
            :value="formatIDR(report.summary.total_retail_value)"
            subtext="Estimasi omzet jika terjual penuh"
            :icon="DollarSign"
            tone="green"
          />
        </div>

        <div class="card-surface overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3.5 font-semibold">Produk & Cabang</th>
                <th class="px-4 py-3.5 font-semibold text-right">Stok</th>
                <th class="px-4 py-3.5 font-semibold">Status</th>
                <th class="px-4 py-3.5 font-semibold text-right">HPP</th>
                <th class="px-4 py-3.5 font-semibold text-right">Nilai Modal</th>
                <th class="px-4 py-3.5 font-semibold text-right">Nilai Jual</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="!report.items?.length">
                <td colspan="6" class="px-4 py-10 text-center text-slate-400 text-xs">Belum ada produk bertipe stok.</td>
              </tr>
              <tr v-for="(item, idx) in report.items" :key="idx" class="hover:bg-slate-50/80">
                <td class="px-4 py-3">
                  <p class="font-semibold text-slate-900">
                    {{ item.product_name }} <span v-if="item.variant_name" class="text-indigo-600">({{ item.variant_name }})</span>
                  </p>
                  <p class="text-xs text-slate-400 font-mono">{{ item.sku }} <span class="font-sans">• {{ item.branch_name }}</span></p>
                </td>
                <td class="px-4 py-3 text-right font-semibold whitespace-nowrap pos-num">
                  {{ formatNum(item.quantity) }} {{ item.unit_name }}
                  <span class="block text-[11px] font-normal text-slate-400">Min: {{ formatNum(item.min_stock) }}</span>
                </td>
                <td class="px-4 py-3 whitespace-nowrap">
                  <StatusBadge :status="item.status" />
                </td>
                <td class="px-4 py-3 text-right whitespace-nowrap pos-num">{{ formatIDR(item.cost_price) }}</td>
                <td class="px-4 py-3 text-right font-semibold whitespace-nowrap pos-num">{{ formatIDR(item.stock_cost_value) }}</td>
                <td class="px-4 py-3 text-right font-semibold text-green-700 whitespace-nowrap pos-num">{{ formatIDR(item.stock_retail_value) }}</td>
              </tr>
            </tbody>
            <tfoot v-if="report.items?.length" class="bg-slate-50 border-t-2 border-slate-200 font-bold text-slate-900">
              <tr>
                <td class="px-4 py-3.5 uppercase text-xs tracking-wider">TOTAL VALUASI</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatNum(report.summary.total_units) }}</td>
                <td colspan="2" />
                <td class="px-4 py-3.5 text-right text-indigo-700 pos-num">{{ formatIDR(report.summary.total_cost_value) }}</td>
                <td class="px-4 py-3.5 text-right text-green-700 pos-num">{{ formatIDR(report.summary.total_retail_value) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>

      <!-- 5. EXPENSES REPORT -->
      <template v-else-if="activeTab === 'expenses' && report.type === 'expenses'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KpiCard
            label="Total Pengeluaran"
            :value="formatIDR(report.summary.total_expenses)"
            :subtext="`${report.summary.expense_count} catatan`"
            :icon="WalletCards"
            tone="red"
          />
          <KpiCard label="Kas Laci Kasir" :value="formatIDR(report.summary.cash_drawer_total)" :icon="DollarSign" tone="amber" />
          <KpiCard label="Transfer Bank" :value="formatIDR(report.summary.bank_total)" :icon="CreditCard" tone="indigo" />
          <KpiCard label="Sumber Lainnya" :value="formatIDR(report.summary.other_total)" :icon="Receipt" tone="slate" />
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
          <div class="lg:col-span-4 card-surface p-5 space-y-3.5">
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500">Proporsi per Kategori</h3>
            <div v-if="!report.by_category?.length" class="text-xs text-slate-400 py-4">Tidak ada pengeluaran.</div>
            <div v-for="c in report.by_category" :key="c.category_id" class="space-y-1.5">
              <div class="flex justify-between text-xs gap-2">
                <span class="font-semibold text-slate-800 truncate">{{ c.category_name }} ({{ c.count }})</span>
                <span class="font-bold text-slate-900 pos-num whitespace-nowrap">{{ formatIDR(c.total) }}</span>
              </div>
              <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                <div class="h-full bg-indigo-600 rounded-full" :style="{ width: `${c.percentage}%` }" />
              </div>
            </div>
          </div>

          <div class="lg:col-span-8 card-surface overflow-x-auto">
            <table class="w-full text-sm text-left">
              <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
                <tr>
                  <th class="px-4 py-3.5 font-semibold">Tanggal & Ref</th>
                  <th class="px-4 py-3.5 font-semibold">Kategori</th>
                  <th class="px-4 py-3.5 font-semibold">Keterangan</th>
                  <th class="px-4 py-3.5 font-semibold text-right">Nominal</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-if="!report.items?.length">
                  <td colspan="4" class="px-4 py-10 text-center text-slate-400 text-xs">Tidak ada data pengeluaran.</td>
                </tr>
                <tr v-for="item in report.items" :key="item.id" class="hover:bg-slate-50/80">
                  <td class="px-4 py-3 whitespace-nowrap">
                    <p class="font-mono font-bold text-slate-900">{{ item.reference_number }}</p>
                    <p class="text-xs text-slate-400 pos-num">{{ item.expense_date }}</p>
                  </td>
                  <td class="px-4 py-3 font-semibold text-slate-800">{{ item.category_name }}</td>
                  <td class="px-4 py-3 text-xs text-slate-600">{{ item.description || '—' }}</td>
                  <td class="px-4 py-3 text-right font-bold text-red-600 whitespace-nowrap pos-num">{{ formatIDR(item.amount) }}</td>
                </tr>
              </tbody>
              <tfoot v-if="report.items?.length" class="bg-slate-50 border-t-2 border-slate-200 font-bold text-slate-900">
                <tr>
                  <td colspan="3" class="px-4 py-3.5 uppercase text-xs tracking-wider">TOTAL PENGELUARAN</td>
                  <td class="px-4 py-3.5 text-right text-red-600 pos-num">{{ formatIDR(report.summary.total_expenses) }}</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      </template>

      <!-- 6. PAYMENTS REPORT -->
      <template v-else-if="activeTab === 'payments' && report.type === 'payments'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <KpiCard label="Total Transaksi" :value="String(report.summary.total_transactions)" :icon="Receipt" tone="slate" />
          <KpiCard label="Bruto Diterima" :value="formatIDR(report.summary.total_gross)" :icon="DollarSign" tone="slate" />
          <KpiCard label="Kembalian Tunai" :value="`-${formatIDR(report.summary.total_change)}`" :icon="RotateCcw" tone="amber" />
          <KpiCard label="Neto Diterima" :value="formatIDR(report.summary.total_net)" :icon="CreditCard" tone="indigo" />
        </div>

        <div class="card-surface overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3.5 font-semibold">Metode Pembayaran</th>
                <th class="px-4 py-3.5 font-semibold">Porsi</th>
                <th class="px-4 py-3.5 font-semibold text-right">Transaksi</th>
                <th class="px-4 py-3.5 font-semibold text-right">Bruto</th>
                <th class="px-4 py-3.5 font-semibold text-right">Kembalian</th>
                <th class="px-4 py-3.5 font-semibold text-right">Neto</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="!report.items?.length">
                <td colspan="6" class="px-4 py-10 text-center text-slate-400 text-xs">Belum ada pembayaran pada periode ini.</td>
              </tr>
              <tr v-for="m in report.items" :key="m.method_code" class="hover:bg-slate-50/80">
                <td class="px-4 py-3">
                  <p class="font-semibold text-slate-900">{{ m.method_name }}</p>
                  <p class="text-[11px] text-slate-400 uppercase font-mono">{{ m.method_code }} • {{ m.method_type }}</p>
                </td>
                <td class="px-4 py-3 w-44">
                  <div class="flex items-center gap-2">
                    <div class="flex-1 h-2 rounded-full bg-slate-100 overflow-hidden">
                      <div
                        class="h-full rounded-full bg-indigo-600"
                        :style="{ width: `${Math.round((Math.max(0, Number(m.net_amount || 0)) / paymentTotalNet) * 100)}%` }"
                      />
                    </div>
                    <span class="text-xs text-slate-500 font-semibold pos-num w-9 text-right">
                      {{ Math.round((Math.max(0, Number(m.net_amount || 0)) / paymentTotalNet) * 100) }}%
                    </span>
                  </div>
                </td>
                <td class="px-4 py-3 text-right pos-num">{{ m.transaction_count }}</td>
                <td class="px-4 py-3 text-right pos-num">{{ formatIDR(m.gross_amount) }}</td>
                <td class="px-4 py-3 text-right text-amber-700 pos-num">{{ formatIDR(m.change_amount) }}</td>
                <td class="px-4 py-3 text-right font-bold text-indigo-600 pos-num">{{ formatIDR(m.net_amount) }}</td>
              </tr>
            </tbody>
            <tfoot v-if="report.items?.length" class="bg-slate-50 border-t-2 border-slate-200 font-bold text-slate-900">
              <tr>
                <td colspan="2" class="px-4 py-3.5 uppercase text-xs tracking-wider">TOTAL</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ report.summary.total_transactions }}</td>
                <td class="px-4 py-3.5 text-right pos-num">{{ formatIDR(report.summary.total_gross) }}</td>
                <td class="px-4 py-3.5 text-right text-amber-700 pos-num">{{ formatIDR(report.summary.total_change) }}</td>
                <td class="px-4 py-3.5 text-right text-indigo-700 pos-num">{{ formatIDR(report.summary.total_net) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>
    </template>
  </div>
</template>
