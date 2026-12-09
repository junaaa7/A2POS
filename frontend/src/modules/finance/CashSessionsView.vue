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
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const toast = useToast();

const loading = ref(true);
const activeSession = ref<any>(null);
const sessions = ref<any[]>([]);
const pagination = reactive({ current_page: 1, last_page: 1, total: 0 });

const openForm = reactive({
  opening_cash: 0,
  notes: '',
  submitting: false,
  error: '',
});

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

const liveVariance = computed(() => {
  if (!activeSession.value) return 0;
  return Math.round((Number(closeForm.actual_cash || 0) - Number(activeSession.value.expected_cash || 0)) * 100) / 100;
});

async function loadAll(page = 1) {
  loading.value = true;
  try {
    const [activeRes, listRes] = await Promise.all([
      http.get('/cash-sessions/active'),
      http.get('/cash-sessions', { params: { page, per_page: 15 } }),
    ]);
    activeSession.value = activeRes.data.data;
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
  openForm.submitting = true;
  try {
    await http.post('/cash-sessions/open', {
      opening_cash: Number(openForm.opening_cash) || 0,
      notes: openForm.notes.trim() || null,
    });
    openForm.opening_cash = 0;
    openForm.notes = '';
    toast.success('Shift kasir dibuka. Transaksi tunai otomatis tercatat di shift ini.');
    await loadAll(1);
  } catch (err: any) {
    openForm.error = err.response?.data?.message || 'Gagal membuka shift kasir.';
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

        <form @submit.prevent="handleOpenShift" class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Modal Awal Laci (Rp) *</label>
            <input
              v-model.number="openForm.opening_cash"
              type="number"
              min="0"
              step="1000"
              required
              class="field-input font-bold pos-num"
            />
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
          <div class="sm:col-span-2 pt-1">
            <AppButton type="submit" variant="primary" size="lg" :loading="openForm.submitting">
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

          <div class="flex items-center gap-2">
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
          <div>
            <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400 mb-3">
              Formula Transparan Kas Laci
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
                  step="500"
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
              <th class="px-4 py-3.5 font-semibold text-right">Aktual</th>
              <th class="px-4 py-3.5 font-semibold text-right">Selisih</th>
              <th class="px-4 py-3.5 font-semibold">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="s in sessions" :key="s.id" class="hover:bg-slate-50/80">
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
            </tr>
          </tbody>
        </table>
      </DataTableShell>
    </div>

    <!-- MODAL TUTUP SHIFT -->
    <Teleport to="body">
      <div
        v-if="showCloseModal && activeSession"
        @click.self="showCloseModal = false"
        class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <form
          @submit.prevent="handleCloseShift"
          class="bg-white rounded-2xl max-w-md w-full border border-slate-200 shadow-2xl overflow-hidden"
        >
          <div class="px-5 py-4 border-b border-slate-200/80 flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-slate-900">Tutup Shift Kasir</h3>
              <p class="text-xs text-slate-500 font-mono">{{ activeSession.session_number }}</p>
            </div>
            <button type="button" @click="showCloseModal = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer">
              <X class="w-5 h-5" />
            </button>
          </div>

          <div class="p-5 space-y-4">
            <div v-if="closeForm.error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
              {{ closeForm.error }}
            </div>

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
                step="100"
                required
                class="field-input text-lg font-bold pos-num"
              />
            </div>

            <!-- Realtime Variance Box -->
            <div
              class="p-4 rounded-2xl border flex items-center justify-between text-sm font-bold"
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

          <div class="px-5 py-3.5 border-t border-slate-200/80 bg-slate-50/80 flex justify-end gap-2">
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
