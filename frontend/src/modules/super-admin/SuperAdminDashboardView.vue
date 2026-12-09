<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  Building2,
  KeyRound,
  ShieldAlert,
  Laptop,
  Receipt,
  Activity,
  Layers,
  ArrowRight,
  Clock,
  Shield,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import KpiCard from '../../components/ui/KpiCard.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const loading = ref(true);
const data = ref<any>(null);

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(val || 0);

const formatDateTime = (raw: string | null | undefined) => {
  if (!raw) return '-';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
};

const maxPlanLicenses = computed(() => {
  const list = data.value?.licenses_by_plan ?? [];
  const max = Math.max(...list.map((p: any) => Number(p.licenses_count) || 0), 0);
  return max > 0 ? max : 1;
});

function eventBadgeStatus(event: string): string {
  if (['activated', 'renewed', 'reactivated', 'validated'].includes(event)) return 'active';
  if (['generated', 'device_reset'].includes(event)) return 'in_progress';
  return 'revoked';
}

onMounted(async () => {
  try {
    const res = await http.get('/super-admin/dashboard');
    data.value = res.data;
  } finally {
    loading.value = false;
  }
});
</script>

<template>
  <div class="space-y-6">
    <!-- Platform Console Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div class="space-y-1">
        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200 text-[10px] font-bold uppercase tracking-wider">
          <Shield class="w-3 h-3" /> Platform Console
        </span>
        <h2 class="text-xl font-bold text-slate-900 tracking-tight">Dashboard Super Admin A2POS</h2>
        <p class="text-xs text-slate-500">Pantau customer, distribusi paket lisensi Ed25519, perangkat aktif, dan aktivitas platform.</p>
      </div>
      <div class="flex items-center gap-2">
        <RouterLink
          to="/super-admin/tenants"
          class="h-10 px-4 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold inline-flex items-center gap-1.5"
        >
          Kelola Customer <ArrowRight class="w-3.5 h-3.5" />
        </RouterLink>
        <RouterLink
          to="/super-admin/licenses"
          class="h-10 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold inline-flex items-center gap-1.5 shadow-xs"
        >
          <KeyRound class="w-3.5 h-3.5" /> Generate Lisensi
        </RouterLink>
      </div>
    </div>

    <div v-if="loading" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 animate-pulse">
      <div v-for="n in 5" :key="n" class="card-surface h-28 bg-white" />
    </div>

    <template v-else-if="data">
      <!-- 5 Platform KPI Cards -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
        <KpiCard
          label="Total Customer"
          :value="data.kpi.total_tenants"
          :delta="`${data.kpi.active_tenants} aktif`"
          delta-tone="positive"
          :icon="Building2"
          tone="indigo"
        />
        <KpiCard
          label="Lisensi Aktif"
          :value="data.kpi.active_licenses"
          :subtext="`${data.kpi.inactive_licenses} belum aktif`"
          :icon="KeyRound"
          tone="green"
        />
        <KpiCard
          label="Expired / Suspended"
          :value="data.kpi.expired_licenses + data.kpi.suspended_licenses + data.kpi.revoked_licenses"
          :subtext="`Exp ${data.kpi.expired_licenses} • Susp ${data.kpi.suspended_licenses}`"
          :icon="ShieldAlert"
          tone="red"
        />
        <KpiCard
          label="Perangkat Teraktivasi"
          :value="data.kpi.active_devices"
          subtext="Device binding aktif"
          :icon="Laptop"
          tone="indigo"
        />
        <KpiCard
          label="Transaksi Platform"
          :value="data.kpi.platform_transactions"
          :subtext="`GMV ${formatIDR(data.kpi.platform_gmv)}`"
          :icon="Receipt"
          tone="slate"
        />
      </div>

      <!-- Plan Distribution Horizontal Bar Chart + Expiring Customers -->
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <section class="lg:col-span-6 card-surface p-5 sm:p-6 space-y-4">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
              <Layers class="w-4 h-4" />
            </div>
            <div>
              <h3 class="text-sm font-bold text-slate-900">Distribusi Paket Lisensi</h3>
              <p class="text-xs text-slate-500">Jumlah lisensi aktif & terdaftar per paket komersial</p>
            </div>
          </div>

          <div class="space-y-3.5 pt-1">
            <div v-for="p in data.licenses_by_plan" :key="p.plan_id" class="space-y-1.5">
              <div class="flex items-center justify-between text-xs">
                <div class="flex items-center gap-2">
                  <span class="font-bold text-slate-900">{{ p.name }}</span>
                  <span class="text-slate-400 pos-num">{{ formatIDR(p.price) }}</span>
                </div>
                <span class="font-bold text-indigo-600 pos-num">{{ p.licenses_count }} lisensi</span>
              </div>
              <div class="w-full h-2.5 bg-slate-100 rounded-full overflow-hidden">
                <div
                  class="h-full bg-indigo-600 rounded-full transition-all duration-300"
                  :style="{ width: `${p.licenses_count > 0 ? Math.max(8, Math.round((p.licenses_count / maxPlanLicenses) * 100)) : 2}%` }"
                />
              </div>
            </div>
          </div>
        </section>

        <section class="lg:col-span-6 card-surface p-5 sm:p-6 space-y-4">
          <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2.5">
              <div class="w-9 h-9 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center">
                <Clock class="w-4 h-4" />
              </div>
              <div>
                <h3 class="text-sm font-bold text-slate-900">Lisensi Mendekati Kedaluwarsa</h3>
                <p class="text-xs text-slate-500">Berakhir dalam 14 hari ke depan</p>
              </div>
            </div>
            <RouterLink to="/super-admin/licenses" class="text-xs font-semibold text-indigo-600 hover:underline">
              Kelola →
            </RouterLink>
          </div>

          <div v-if="!data.expiring_licenses?.length" class="py-10 text-center text-xs text-slate-500">
            Tidak ada lisensi aktif yang akan kedaluwarsa dalam 14 hari ke depan.
          </div>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="lic in data.expiring_licenses" :key="lic.id" class="py-3 flex items-center justify-between gap-3 text-xs">
              <div class="min-w-0">
                <p class="font-semibold text-slate-900 truncate">{{ lic.tenant?.name || '-' }}</p>
                <p class="font-mono text-[11px] text-slate-400">{{ lic.license_key }} • {{ lic.plan?.name }}</p>
              </div>
              <StatusBadge status="held" :label="formatDateTime(lic.expires_at)" />
            </li>
          </ul>
        </section>
      </div>

      <!-- Recent 10 License Activity Logs -->
      <section class="card-surface overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center gap-2">
          <Activity class="w-4 h-4 text-indigo-600" />
          <h3 class="text-sm font-bold text-slate-900">10 Log Aktivitas Lisensi Terbaru</h3>
        </div>
        <div v-if="!data.recent_logs?.length" class="p-8 text-center text-xs text-slate-500">
          Belum ada aktivitas lisensi tercatat.
        </div>
        <div v-else class="overflow-x-auto">
          <table class="w-full text-xs text-left">
            <thead class="bg-slate-50/80 text-slate-500 uppercase tracking-wider border-b border-slate-100">
              <tr>
                <th class="px-5 py-3">Event</th>
                <th class="px-4 py-3">Customer & Key</th>
                <th class="px-4 py-3">Aktor</th>
                <th class="px-5 py-3 text-right">Waktu</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="log in data.recent_logs" :key="log.id" class="hover:bg-slate-50/70">
                <td class="px-5 py-3">
                  <StatusBadge :status="eventBadgeStatus(log.event)" :label="log.event.toUpperCase()" />
                </td>
                <td class="px-4 py-3">
                  <p class="font-semibold text-slate-900">{{ log.tenant?.name || '-' }}</p>
                  <p class="font-mono text-[11px] text-slate-500">{{ log.license?.license_key || '-' }}</p>
                </td>
                <td class="px-4 py-3 text-slate-600">{{ log.actor?.name || 'Sistem' }}</td>
                <td class="px-5 py-3 text-right text-slate-500 whitespace-nowrap pos-num">
                  {{ formatDateTime(log.created_at) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>
