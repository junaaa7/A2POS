<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  TrendingUp,
  Package,
  Users,
  AlertTriangle,
  ArrowUpRight,
  BarChart3,
  Award,
  Receipt,
  ShoppingCart,
  Boxes,
  ArrowRight,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import KpiCard from '../../components/ui/KpiCard.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const auth = useAuthStore();
const loading = ref(true);
const summary = ref<any>(null);

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(val || 0);

const formatCompactIDR = (val: number) => {
  if (!val) return '0';
  if (val >= 1_000_000) return `${(val / 1_000_000).toFixed(1).replace(/\.0$/, '')}jt`;
  if (val >= 1_000) return `${Math.round(val / 1_000)}rb`;
  return String(Math.round(val));
};

const formatTime = (raw: string | null | undefined) => {
  if (!raw) return '-';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
};

const chartMax = computed(() => {
  const rows = summary.value?.sales_chart ?? [];
  const max = Math.max(...rows.map((r: any) => Number(r.total) || 0), 0);
  return max > 0 ? max : 1;
});

const weekTotal = computed(() => {
  const rows = summary.value?.sales_chart ?? [];
  return rows.reduce((sum: number, r: any) => sum + (Number(r.total) || 0), 0);
});

const maxTopRevenue = computed(() => {
  const items = summary.value?.top_products ?? [];
  const max = Math.max(...items.map((p: any) => Number(p.total_revenue) || 0), 0);
  return max > 0 ? max : 1;
});

onMounted(async () => {
  try {
    const { data } = await http.get('/dashboard/summary');
    summary.value = data;
  } finally {
    loading.value = false;
  }
});
</script>

<template>
  <div class="space-y-6">
    <!-- Top Header & Quick Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2 class="text-xl font-bold text-slate-900 tracking-tight">Ringkasan Bisnis</h2>
        <p class="text-xs text-slate-500 mt-0.5">
          {{ auth.user?.store?.name }} • {{ auth.user?.branch?.name || 'Semua Cabang' }}
        </p>
      </div>
      <div class="flex items-center gap-2 flex-wrap">
        <RouterLink
          v-if="auth.can('transactions.view')"
          to="/transactions"
          class="h-10 px-4 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold inline-flex items-center gap-1.5 shadow-2xs transition-colors"
        >
          <Receipt class="w-4 h-4" /> Riwayat Transaksi
        </RouterLink>
        <RouterLink
          v-if="auth.can('pos.access')"
          to="/pos"
          class="h-10 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold inline-flex items-center gap-1.5 shadow-xs transition-all active:scale-[0.98]"
        >
          <ShoppingCart class="w-4 h-4" /> Buka Kasir (POS)
        </RouterLink>
      </div>
    </div>

    <!-- Skeleton Loading -->
    <div v-if="loading" class="space-y-6 animate-pulse">
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div v-for="n in 4" :key="n" class="card-surface p-5 h-28 bg-white" />
      </div>
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <div class="lg:col-span-8 card-surface h-72 bg-white" />
        <div class="lg:col-span-4 card-surface h-72 bg-white" />
      </div>
    </div>

    <template v-else-if="summary">
      <!-- 4 KPI Cards -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <KpiCard
          label="Penjualan Hari Ini"
          :value="formatIDR(summary.kpi.today_sales)"
          :delta="`${summary.kpi.today_transactions} trx`"
          delta-tone="positive"
          subtext="Transaksi selesai"
          :icon="TrendingUp"
          tone="indigo"
        />
        <KpiCard
          label="Estimasi Laba Kotor"
          :value="formatIDR(summary.kpi.estimated_gross_profit)"
          subtext="Akumulasi HPP historis hari ini"
          :icon="ArrowUpRight"
          tone="green"
        />
        <KpiCard
          label="Produk Aktif"
          :value="summary.kpi.total_products"
          :delta="summary.kpi.low_stock_count > 0 ? `${summary.kpi.low_stock_count} menipis` : 'Stok aman'"
          :delta-tone="summary.kpi.low_stock_count > 0 ? 'warning' : 'positive'"
          subtext="Katalog aktif"
          :icon="Package"
          :tone="summary.kpi.low_stock_count > 0 ? 'amber' : 'indigo'"
        />
        <KpiCard
          label="Total Pelanggan"
          :value="summary.kpi.total_customers"
          subtext="Terdaftar di toko"
          :icon="Users"
          tone="slate"
        />
      </div>

      <!-- 12-Col Row: 7-Day Sales Chart (8 col) + Top Products (4 col) -->
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <!-- Grafik Penjualan 7 Hari -->
        <section class="lg:col-span-8 card-surface p-5 sm:p-6 flex flex-col justify-between">
          <div class="flex items-start justify-between gap-2 mb-6">
            <div class="flex items-center gap-2.5">
              <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
                <BarChart3 class="w-4 h-4" />
              </div>
              <div>
                <h3 class="text-sm font-bold text-slate-900">Grafik Penjualan 7 Hari Terakhir</h3>
                <p class="text-xs text-slate-500">Omzet transaksi selesai pada cabang aktif</p>
              </div>
            </div>
            <div class="text-right">
              <p class="text-[11px] font-medium text-slate-400">Total 7 Hari</p>
              <p class="text-base font-bold text-indigo-600 pos-num">{{ formatIDR(weekTotal) }}</p>
            </div>
          </div>

          <div v-if="!summary.sales_chart?.length" class="py-12 text-center text-sm text-slate-400">
            Belum ada data penjualan.
          </div>
          <div v-else class="pt-4">
            <div class="grid grid-cols-7 gap-2 sm:gap-4 items-end h-52 border-b border-slate-100 pb-2">
              <div
                v-for="day in summary.sales_chart"
                :key="day.date"
                class="relative flex flex-col items-center justify-end h-full group"
              >
                <!-- Hover Rupiah Tooltip -->
                <div
                  class="opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none absolute -top-9 z-10 px-2.5 py-1 rounded-lg bg-slate-900 text-white text-[10px] font-semibold whitespace-nowrap shadow-md pos-num"
                >
                  {{ formatIDR(day.total) }}
                </div>

                <span class="text-[10px] font-semibold text-slate-500 mb-1.5 pos-num">
                  {{ formatCompactIDR(day.total) }}
                </span>
                <div class="w-full max-w-[44px] flex-1 flex items-end justify-center">
                  <div
                    class="w-full rounded-t-xl transition-all duration-300"
                    :class="day.total > 0 ? 'bg-indigo-600 group-hover:bg-indigo-500' : 'bg-slate-100'"
                    :style="{
                      height: day.total > 0 ? `${Math.max(10, Math.round((day.total / chartMax) * 100))}%` : '5px',
                    }"
                  />
                </div>
              </div>
            </div>
            <div class="grid grid-cols-7 gap-2 sm:gap-4 pt-2.5">
              <div v-for="day in summary.sales_chart" :key="day.date" class="text-center">
                <p class="text-[11px] font-semibold text-slate-700">{{ day.label }}</p>
                <p class="text-[10px] text-slate-400 pos-num">{{ day.transactions }} trx</p>
              </div>
            </div>
          </div>
        </section>

        <!-- Produk Terlaris dengan Mini Progress Bar -->
        <section class="lg:col-span-4 card-surface p-5 sm:p-6 flex flex-col">
          <div class="flex items-center gap-2.5 mb-5">
            <div class="w-9 h-9 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center">
              <Award class="w-4 h-4" />
            </div>
            <div>
              <h3 class="text-sm font-bold text-slate-900">Produk Terlaris (30 Hari)</h3>
              <p class="text-xs text-slate-500">Kontribusi omzet tertinggi</p>
            </div>
          </div>

          <div v-if="!summary.top_products?.length" class="text-xs text-slate-400 py-10 text-center my-auto">
            Belum ada penjualan produk tercatat dalam 30 hari terakhir.
          </div>
          <ul v-else class="space-y-4">
            <li v-for="(prod, idx) in summary.top_products" :key="`${prod.product_id}-${prod.sku}`" class="space-y-1.5">
              <div class="flex items-center justify-between gap-2 text-xs">
                <div class="flex items-center gap-2 min-w-0">
                  <span
                    class="w-5 h-5 rounded-full text-[10px] font-bold flex items-center justify-center shrink-0 pos-num"
                    :class="idx === 0 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600'"
                  >
                    {{ Number(idx) + 1 }}
                  </span>
                  <span class="font-semibold text-slate-800 truncate">{{ prod.product_name }}</span>
                </div>
                <span class="font-bold text-indigo-600 whitespace-nowrap pos-num">
                  {{ formatIDR(prod.total_revenue) }}
                </span>
              </div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
                <div
                  class="h-full rounded-full transition-all duration-300"
                  :class="idx === 0 ? 'bg-indigo-600' : 'bg-indigo-400'"
                  :style="{ width: `${Math.max(8, Math.round((Number(prod.total_revenue) / maxTopRevenue) * 100))}%` }"
                />
              </div>
              <p class="text-[11px] text-slate-400 pos-num">{{ prod.sku }} • Terjual {{ Number(prod.total_qty) }}</p>
            </li>
          </ul>
        </section>
      </div>

      <!-- Bottom Grid: Transaksi Terbaru (7 col) + Peringatan Stok Menipis (5 col) -->
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <section class="lg:col-span-7 card-surface overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
              <Receipt class="w-4 h-4 text-indigo-600" />
              <h3 class="text-sm font-bold text-slate-900">Transaksi Terbaru</h3>
            </div>
            <RouterLink
              v-if="auth.can('transactions.view')"
              to="/transactions"
              class="text-xs font-semibold text-indigo-600 hover:text-indigo-700 inline-flex items-center gap-1"
            >
              Semua <ArrowRight class="w-3.5 h-3.5" />
            </RouterLink>
          </div>

          <div v-if="!summary.recent_transactions?.length" class="p-8 text-center text-xs text-slate-500">
            Belum ada transaksi pada cabang ini.
          </div>
          <div v-else class="overflow-x-auto">
            <table class="w-full text-sm text-left">
              <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-100">
                <tr>
                  <th class="px-5 py-3">Invoice</th>
                  <th class="px-4 py-3">Kasir & Metode</th>
                  <th class="px-4 py-3 text-right">Total</th>
                  <th class="px-5 py-3 text-center">Status</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="tx in summary.recent_transactions" :key="tx.id" class="hover:bg-slate-50/70 transition-colors">
                  <td class="px-5 py-3 whitespace-nowrap">
                    <p class="font-semibold text-slate-900 font-mono text-xs">{{ tx.invoice_number }}</p>
                    <p class="text-[11px] text-slate-400">{{ formatTime(tx.completed_at || tx.created_at) }}</p>
                  </td>
                  <td class="px-4 py-3 text-xs">
                    <p class="font-medium text-slate-800">{{ tx.cashier_name }}</p>
                    <p class="text-slate-400">{{ tx.payment_methods?.join(', ') || '-' }}</p>
                  </td>
                  <td class="px-4 py-3 text-right font-bold text-slate-900 whitespace-nowrap pos-num">
                    {{ formatIDR(tx.grand_total) }}
                  </td>
                  <td class="px-5 py-3 text-center">
                    <StatusBadge :status="tx.status" />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="lg:col-span-5 card-surface p-5 flex flex-col justify-between gap-4">
          <div>
            <div class="flex items-center justify-between gap-2 mb-4">
              <div class="flex items-center gap-2">
                <div class="w-8 h-8 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center">
                  <AlertTriangle class="w-4 h-4" />
                </div>
                <h3 class="text-sm font-bold text-slate-900">Peringatan Stok Menipis</h3>
              </div>
              <RouterLink
                v-if="auth.can('inventory.manage')"
                to="/inventory"
                class="text-xs font-semibold text-indigo-600 hover:underline inline-flex items-center gap-1"
              >
                <Boxes class="w-3.5 h-3.5" /> Kelola Stok
              </RouterLink>
            </div>

            <div v-if="!summary.low_stock_alerts?.length" class="py-8 text-center text-xs text-slate-500">
              Seluruh stok cabang saat ini berada di atas batas minimum.
            </div>
            <ul v-else class="divide-y divide-slate-100">
              <li
                v-for="item in summary.low_stock_alerts"
                :key="item.stock_id"
                class="py-3 flex items-center justify-between gap-3 text-sm"
              >
                <div class="min-w-0">
                  <p class="font-semibold text-slate-800 truncate">
                    {{ item.product_name }} <span v-if="item.variant_name" class="text-slate-500 font-normal">({{ item.variant_name }})</span>
                  </p>
                  <p class="text-xs text-slate-400">{{ item.sku }}</p>
                </div>
                <StatusBadge
                  :status="Number(item.quantity) <= 0 ? 'out' : 'low'"
                  :label="`Sisa ${item.quantity} / Min ${item.min_stock}`"
                />
              </li>
            </ul>
          </div>

          <div v-if="auth.can('suppliers.manage') && summary.low_stock_alerts?.length" class="pt-3 border-t border-slate-100">
            <RouterLink
              to="/suppliers"
              class="w-full h-10 rounded-xl border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-semibold inline-flex items-center justify-center gap-1.5 transition-colors"
            >
              Buat Purchase Order (Restock) <ArrowRight class="w-3.5 h-3.5" />
            </RouterLink>
          </div>
        </section>
      </div>
    </template>
  </div>
</template>
