<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  Wrench,
  RefreshCw,
  Play,
  CheckCircle2,
  XCircle,
  Users,
  History,
  UserCheck,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

interface AssignmentRecord {
  id: number;
  service_name: string;
  service_price: string | number;
  status: 'pending' | 'in_progress' | 'completed' | 'cancelled';
  assigned_user_id: number | null;
  started_at: string | null;
  completed_at: string | null;
  created_at: string;
  notes: string | null;
  assigned_user?: { id: number; name: string } | null;
  customer?: { id: number; name: string; phone?: string | null } | null;
  transaction?: { id: number; invoice_number: string; status: string } | null;
}

const auth = useAuthStore();
const toast = useToast();
const activeTab = ref<'queue' | 'staff' | 'history'>('queue');

const assignments = ref<AssignmentRecord[]>([]);
const staffList = ref<Array<{ id: number; name: string }>>([]);
const staffSummary = ref<any[]>([]);
const customers = ref<Array<{ id: number; name: string; phone: string | null }>>([]);
const selectedCustomerId = ref<string | number>('');
const customerHistory = ref<AssignmentRecord[]>([]);
const loading = ref(false);

const filters = reactive({ status: '', assigned_user_id: '' });
const summaryDates = reactive({ date_from: '', date_to: '' });

const formatIDR = (val: string | number | undefined) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

const formatDateTime = (iso: string | null) =>
  iso
    ? new Date(iso).toLocaleString('id-ID', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
      })
    : '—';

async function loadAssignments() {
  loading.value = true;
  try {
    const { data } = await http.get('/modules/service/assignments', {
      params: {
        status: filters.status || undefined,
        assigned_user_id: filters.assigned_user_id || undefined,
      },
    });
    assignments.value = data.data ?? [];
    staffList.value = data.staff ?? [];
  } finally {
    loading.value = false;
  }
}

async function loadStaffSummary() {
  if (!auth.can('reports.view')) return;
  const { data } = await http.get('/modules/service/staff-summary', {
    params: {
      date_from: summaryDates.date_from || undefined,
      date_to: summaryDates.date_to || undefined,
    },
  });
  staffSummary.value = data.data ?? [];
}

async function loadCustomers() {
  if (!auth.can('customers.manage')) return;
  const { data } = await http.get('/customers', { params: { per_page: 100 } });
  customers.value = data.data ?? [];
}

async function loadCustomerHistory() {
  if (!selectedCustomerId.value) {
    customerHistory.value = [];
    return;
  }
  const { data } = await http.get(`/modules/service/customers/${selectedCustomerId.value}/history`);
  customerHistory.value = data.data ?? [];
}

async function updateAssignment(item: AssignmentRecord, patch: Record<string, unknown>) {
  try {
    await http.patch(`/modules/service/assignments/${item.id}`, patch);
    toast.success(`Layanan "${item.service_name}" diperbarui.`);
    await loadAssignments();
    if (activeTab.value === 'staff') await loadStaffSummary();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memperbarui antrean layanan.');
  }
}

onMounted(async () => {
  await Promise.all([loadAssignments(), loadStaffSummary(), loadCustomers()]);
});
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
          <Wrench class="w-5 h-5 text-indigo-600" /> Antrean & Penugasan Layanan Jasa
        </h2>
        <p class="text-xs text-slate-500 mt-0.5">Kelola antrean pengerjaan, penugasan teknisi/staf, dan riwayat servis pelanggan.</p>
      </div>

      <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70">
        <button
          type="button"
          @click="activeTab = 'queue'"
          :class="activeTab === 'queue' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
          class="px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer"
        >
          Antrean Jasa
        </button>
        <button
          v-if="auth.can('reports.view')"
          type="button"
          @click="activeTab = 'staff'; loadStaffSummary()"
          :class="activeTab === 'staff' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
          class="px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all inline-flex items-center gap-1 cursor-pointer"
        >
          <Users class="w-3.5 h-3.5" /> Rekap Staf
        </button>
        <button
          v-if="auth.can('customers.manage')"
          type="button"
          @click="activeTab = 'history'"
          :class="activeTab === 'history' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
          class="px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all inline-flex items-center gap-1 cursor-pointer"
        >
          <History class="w-3.5 h-3.5" /> Riwayat Pelanggan
        </button>
      </div>
    </div>

    <!-- TAB 1: Antrean Layanan -->
    <template v-if="activeTab === 'queue'">
      <div class="card-surface p-4 flex flex-wrap items-center gap-3">
        <select v-model="filters.status" @change="loadAssignments" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Status</option>
          <option value="pending">Menunggu</option>
          <option value="in_progress">Sedang Dikerjakan</option>
          <option value="completed">Selesai</option>
          <option value="cancelled">Dibatalkan</option>
        </select>

        <select v-model="filters.assigned_user_id" @change="loadAssignments" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Staf / Teknisi</option>
          <option v-for="s in staffList" :key="s.id" :value="s.id">{{ s.name }}</option>
        </select>

        <AppButton variant="secondary" size="sm" class="ml-auto" @click="loadAssignments">
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" /> Muat Ulang
        </AppButton>
      </div>

      <div class="card-surface overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Layanan & Invoice</th>
              <th class="px-4 py-3.5 font-semibold">Pelanggan</th>
              <th class="px-4 py-3.5 font-semibold">Staf / Teknisi</th>
              <th class="px-4 py-3.5 font-semibold text-right">Nilai Jasa</th>
              <th class="px-4 py-3.5 font-semibold">Status</th>
              <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-if="assignments.length === 0">
              <td colspan="6" class="px-4 py-10 text-center text-xs text-slate-400">
                Belum ada antrean layanan jasa. Lakukan transaksi item jasa di Kasir (POS).
              </td>
            </tr>
            <tr v-for="a in assignments" :key="a.id" class="hover:bg-slate-50/80">
              <td class="px-4 py-3">
                <p class="font-semibold text-slate-900">{{ a.service_name }}</p>
                <p class="text-xs text-slate-500 font-mono">
                  {{ a.transaction?.invoice_number || '—' }} <span class="font-sans">• {{ formatDateTime(a.created_at) }}</span>
                </p>
                <p v-if="a.notes" class="text-[11px] italic text-slate-500 mt-0.5">* {{ a.notes }}</p>
              </td>
              <td class="px-4 py-3 text-xs text-slate-700">
                <p class="font-semibold">{{ a.customer?.name || 'Walk-in' }}</p>
                <p v-if="a.customer?.phone" class="text-slate-400 pos-num">{{ a.customer.phone }}</p>
              </td>
              <td class="px-4 py-3">
                <select
                  :value="a.assigned_user_id ?? ''"
                  @change="updateAssignment(a, { assigned_user_id: ($event.target as HTMLSelectElement).value ? Number(($event.target as HTMLSelectElement).value) : null })"
                  class="field-input h-9 text-xs py-1"
                >
                  <option value="">-- Belum Ditugaskan --</option>
                  <option v-for="s in staffList" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
              </td>
              <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num whitespace-nowrap">{{ formatIDR(a.service_price) }}</td>
              <td class="px-4 py-3 whitespace-nowrap">
                <StatusBadge :status="a.status" />
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <div class="inline-flex items-center gap-1.5">
                  <AppButton v-if="a.status === 'pending'" variant="primary" size="sm" @click="updateAssignment(a, { status: 'in_progress' })">
                    <Play class="w-3 h-3" /> Mulai
                  </AppButton>
                  <AppButton v-if="a.status === 'pending' || a.status === 'in_progress'" variant="success" size="sm" @click="updateAssignment(a, { status: 'completed' })">
                    <CheckCircle2 class="w-3 h-3" /> Selesai
                  </AppButton>
                  <button
                    v-if="a.status === 'pending' || a.status === 'in_progress'"
                    type="button"
                    @click="updateAssignment(a, { status: 'cancelled' })"
                    class="p-1.5 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 cursor-pointer"
                    title="Batalkan"
                  >
                    <XCircle class="w-4 h-4" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <!-- TAB 2: Rekap Staf -->
    <template v-else-if="activeTab === 'staff'">
      <div class="card-surface p-4 flex flex-wrap items-center gap-3">
        <div class="flex items-center gap-2 text-xs">
          <span class="text-slate-500 font-semibold">Dari:</span>
          <input v-model="summaryDates.date_from" type="date" class="field-input h-9 w-auto text-xs" />
        </div>
        <div class="flex items-center gap-2 text-xs">
          <span class="text-slate-500 font-semibold">Sampai:</span>
          <input v-model="summaryDates.date_to" type="date" class="field-input h-9 w-auto text-xs" />
        </div>
        <AppButton variant="primary" size="sm" @click="loadStaffSummary">Terapkan</AppButton>
      </div>

      <div class="card-surface overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Nama Staf / Teknisi</th>
              <th class="px-4 py-3.5 font-semibold text-right">Total Tugas</th>
              <th class="px-4 py-3.5 font-semibold text-right">Dikerjakan</th>
              <th class="px-4 py-3.5 font-semibold text-right">Selesai</th>
              <th class="px-4 py-3.5 font-semibold text-right">Nilai Selesai</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-if="staffSummary.length === 0">
              <td colspan="5" class="px-4 py-10 text-center text-xs text-slate-400">Belum ada data rekap staf.</td>
            </tr>
            <tr v-for="row in staffSummary" :key="row.staff_id ?? 'unassigned'" class="hover:bg-slate-50/80">
              <td class="px-4 py-3 font-semibold text-slate-900 flex items-center gap-2">
                <UserCheck class="w-4 h-4 text-indigo-500" /> {{ row.staff_name }}
              </td>
              <td class="px-4 py-3 text-right pos-num">{{ row.total_jobs }}</td>
              <td class="px-4 py-3 text-right text-indigo-700 font-semibold pos-num">{{ row.in_progress_jobs }}</td>
              <td class="px-4 py-3 text-right text-green-700 font-semibold pos-num">{{ row.completed_jobs }}</td>
              <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num">{{ formatIDR(row.completed_service_value) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <!-- TAB 3: Riwayat Pelanggan -->
    <template v-else>
      <div class="card-surface p-4 flex flex-col sm:flex-row gap-3 items-stretch sm:items-center">
        <label class="text-xs font-bold text-slate-700">Pilih Pelanggan:</label>
        <select v-model="selectedCustomerId" @change="loadCustomerHistory" class="field-input flex-1 max-w-md">
          <option value="">-- Pilih pelanggan untuk melihat riwayat layanan --</option>
          <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }} {{ c.phone ? `(${c.phone})` : '' }}</option>
        </select>
      </div>

      <div class="card-surface overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Tanggal</th>
              <th class="px-4 py-3.5 font-semibold">Invoice</th>
              <th class="px-4 py-3.5 font-semibold">Layanan</th>
              <th class="px-4 py-3.5 font-semibold">Staf</th>
              <th class="px-4 py-3.5 font-semibold text-right">Biaya</th>
              <th class="px-4 py-3.5 font-semibold">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-if="customerHistory.length === 0">
              <td colspan="6" class="px-4 py-10 text-center text-xs text-slate-400">
                {{ selectedCustomerId ? 'Pelanggan ini belum memiliki riwayat layanan.' : 'Pilih pelanggan terlebih dahulu.' }}
              </td>
            </tr>
            <tr v-for="h in customerHistory" :key="h.id" class="hover:bg-slate-50/80">
              <td class="px-4 py-3 text-xs text-slate-600 pos-num">{{ formatDateTime(h.created_at) }}</td>
              <td class="px-4 py-3 font-mono text-xs">{{ h.transaction?.invoice_number || '—' }}</td>
              <td class="px-4 py-3 font-semibold text-slate-900">
                {{ h.service_name }}
                <p v-if="h.notes" class="text-[11px] font-normal italic text-slate-500">{{ h.notes }}</p>
              </td>
              <td class="px-4 py-3 text-xs text-slate-700">{{ h.assigned_user?.name || '—' }}</td>
              <td class="px-4 py-3 text-right font-bold pos-num">{{ formatIDR(h.service_price) }}</td>
              <td class="px-4 py-3"><StatusBadge :status="h.status" /></td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>
