<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  UtensilsCrossed,
  Plus,
  RefreshCw,
  Edit3,
  Trash2,
  Users,
  ShoppingCart,
  Receipt,
  AlertTriangle,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

interface DiningTableRecord {
  id: number;
  code: string;
  name: string;
  area: string | null;
  capacity: number;
  status: 'available' | 'occupied' | 'reserved' | 'cleaning';
  active_transaction_id: number | null;
  is_active: boolean;
  active_transaction?: {
    id: number;
    invoice_number: string;
    grand_total: string | number;
    status: string;
    customer?: { id: number; name: string } | null;
  } | null;
}

const router = useRouter();
const auth = useAuthStore();
const toast = useToast();

const tables = ref<DiningTableRecord[]>([]);
const loading = ref(false);
const selectedArea = ref<string>('ALL');
const showDrawer = ref(false);
const editingId = ref<number | null>(null);
const saving = ref(false);
const deleteTarget = ref<DiningTableRecord | null>(null);
const deleting = ref(false);

const form = reactive({
  code: '',
  name: '',
  area: 'Indoor',
  capacity: 4,
  status: 'available' as DiningTableRecord['status'],
});

const canManageTables = computed(() => auth.can('settings.update') || auth.can('products.manage'));

const areas = computed(() => {
  const set = new Set<string>();
  for (const t of tables.value) set.add(t.area || 'Umum');
  return ['ALL', ...Array.from(set)];
});

const filteredTables = computed(() => {
  if (selectedArea.value === 'ALL') return tables.value;
  return tables.value.filter((t) => (t.area || 'Umum') === selectedArea.value);
});

const summary = computed(() => ({
  available: tables.value.filter((t) => t.status === 'available').length,
  occupied: tables.value.filter((t) => t.status === 'occupied').length,
  reserved: tables.value.filter((t) => t.status === 'reserved').length,
  cleaning: tables.value.filter((t) => t.status === 'cleaning').length,
}));

const formatIDR = (val: string | number | undefined) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

function cardAccent(status: DiningTableRecord['status']) {
  if (status === 'available') return 'border-green-200 bg-green-50/30';
  if (status === 'occupied') return 'border-red-200 bg-red-50/30';
  if (status === 'reserved') return 'border-amber-200 bg-amber-50/30';
  return 'border-slate-200 bg-slate-50/60';
}

async function loadTables() {
  loading.value = true;
  try {
    const { data } = await http.get('/modules/cafe/tables');
    tables.value = data.data ?? [];
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memuat daftar meja.');
  } finally {
    loading.value = false;
  }
}

function openCreateModal() {
  editingId.value = null;
  Object.assign(form, { code: '', name: '', area: 'Indoor', capacity: 4, status: 'available' });
  showDrawer.value = true;
}

function openEditModal(t: DiningTableRecord) {
  editingId.value = t.id;
  Object.assign(form, {
    code: t.code,
    name: t.name,
    area: t.area || '',
    capacity: t.capacity,
    status: t.status,
  });
  showDrawer.value = true;
}

async function saveTable() {
  saving.value = true;
  try {
    if (editingId.value) {
      await http.put(`/modules/cafe/tables/${editingId.value}`, form);
      toast.success('Data meja berhasil diperbarui.');
    } else {
      await http.post('/modules/cafe/tables', form);
      toast.success('Meja baru berhasil ditambahkan.');
    }
    showDrawer.value = false;
    await loadTables();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menyimpan data meja.');
  } finally {
    saving.value = false;
  }
}

async function changeStatus(table: DiningTableRecord, status: DiningTableRecord['status']) {
  try {
    await http.patch(`/modules/cafe/tables/${table.id}/status`, { status });
    toast.success(`Status ${table.name} diperbarui.`);
    await loadTables();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengubah status meja.');
  }
}

async function confirmRemoveTable() {
  if (!deleteTarget.value) return;
  deleting.value = true;
  try {
    await http.delete(`/modules/cafe/tables/${deleteTarget.value.id}`);
    toast.success(`Meja ${deleteTarget.value.name} dihapus.`);
    deleteTarget.value = null;
    await loadTables();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus meja.');
  } finally {
    deleting.value = false;
  }
}

function openPosForTable(table: DiningTableRecord) {
  if (table.active_transaction_id) {
    router.push({ path: '/pos', query: { resume: String(table.active_transaction_id) } });
  } else {
    router.push({ path: '/pos', query: { order_type: 'dine_in', table_id: String(table.id) } });
  }
}

onMounted(loadTables);
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
          <UtensilsCrossed class="w-5 h-5 text-indigo-600" /> Denah Meja Cafe & Restoran
        </h2>
        <p class="text-xs text-slate-500 mt-0.5">Pantau ketersediaan meja, buka pesanan baru, atau lanjutkan tagihan aktif.</p>
      </div>
      <div class="flex items-center gap-2">
        <AppButton variant="secondary" size="sm" @click="loadTables">
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" /> Muat Ulang
        </AppButton>
        <AppButton v-if="canManageTables" variant="primary" size="sm" @click="openCreateModal">
          <Plus class="w-4 h-4" /> Tambah Meja
        </AppButton>
      </div>
    </div>

    <!-- Summary Strip -->
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3.5">
      <div class="card-surface p-4 border-l-4 border-l-green-500">
        <p class="text-xs text-slate-500 font-medium">Meja Kosong</p>
        <p class="text-2xl font-bold text-green-700 pos-num mt-1">{{ summary.available }}</p>
      </div>
      <div class="card-surface p-4 border-l-4 border-l-red-500">
        <p class="text-xs text-slate-500 font-medium">Meja Terisi</p>
        <p class="text-2xl font-bold text-red-600 pos-num mt-1">{{ summary.occupied }}</p>
      </div>
      <div class="card-surface p-4 border-l-4 border-l-amber-500">
        <p class="text-xs text-slate-500 font-medium">Reservasi</p>
        <p class="text-2xl font-bold text-amber-700 pos-num mt-1">{{ summary.reserved }}</p>
      </div>
      <div class="card-surface p-4 border-l-4 border-l-slate-400">
        <p class="text-xs text-slate-500 font-medium">Dibersihkan</p>
        <p class="text-2xl font-bold text-slate-700 pos-num mt-1">{{ summary.cleaning }}</p>
      </div>
    </div>

    <!-- Area Filter Pills -->
    <div class="flex items-center gap-2 overflow-x-auto no-scrollbar pb-1">
      <button
        v-for="area in areas"
        :key="area"
        type="button"
        @click="selectedArea = area"
        class="px-3.5 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition-all border cursor-pointer"
        :class="
          selectedArea === area
            ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
            : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'
        "
      >
        {{ area === 'ALL' ? 'Semua Area' : area }}
      </button>
    </div>

    <!-- Table Grid -->
    <div v-if="filteredTables.length === 0" class="card-surface p-12 text-center space-y-2">
      <UtensilsCrossed class="w-10 h-10 text-slate-300 mx-auto" />
      <p class="text-sm font-semibold text-slate-700">Belum ada meja pada area ini</p>
      <p class="text-xs text-slate-400">Klik "Tambah Meja" untuk membuat denah meja cafe/restoran Anda.</p>
    </div>

    <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
      <div
        v-for="t in filteredTables"
        :key="t.id"
        class="rounded-2xl border-2 p-4 flex flex-col justify-between gap-3.5 transition-all hover:shadow-sm bg-white"
        :class="cardAccent(t.status)"
      >
        <div class="space-y-2.5">
          <div class="flex items-start justify-between gap-2">
            <div>
              <span class="text-[11px] font-mono font-bold text-slate-400">{{ t.code }}</span>
              <h3 class="text-base font-bold text-slate-900">{{ t.name }}</h3>
              <p class="text-xs text-slate-500 flex items-center gap-1.5 mt-0.5">
                <span>{{ t.area || 'Umum' }}</span>
                <span>•</span>
                <span class="inline-flex items-center gap-0.5 pos-num"><Users class="w-3 h-3" /> {{ t.capacity }} kursi</span>
              </p>
            </div>
            <StatusBadge :status="t.status" />
          </div>

          <div
            v-if="t.active_transaction"
            class="p-3 rounded-xl bg-white border border-red-200 text-xs space-y-0.5 shadow-2xs"
          >
            <p class="font-mono font-bold text-red-700">{{ t.active_transaction.invoice_number }}</p>
            <p class="text-slate-600 pos-num">
              Tagihan: <strong class="text-slate-900">{{ formatIDR(t.active_transaction.grand_total) }}</strong>
            </p>
            <p v-if="t.active_transaction.customer" class="text-[11px] text-slate-500">
              Tamu: {{ t.active_transaction.customer.name }}
            </p>
          </div>
        </div>

        <div class="space-y-2 pt-2.5 border-t border-slate-200/70">
          <AppButton
            :variant="t.active_transaction_id ? 'danger' : 'primary'"
            size="sm"
            block
            @click="openPosForTable(t)"
          >
            <Receipt v-if="t.active_transaction_id" class="w-3.5 h-3.5" />
            <ShoppingCart v-else class="w-3.5 h-3.5" />
            <span>{{ t.active_transaction_id ? 'Lanjutkan Tagihan' : 'Buka Pesanan Meja' }}</span>
          </AppButton>

          <div class="flex items-center gap-1.5">
            <select
              :value="t.status"
              @change="changeStatus(t, ($event.target as HTMLSelectElement).value as DiningTableRecord['status'])"
              class="flex-1 h-8 px-2.5 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-700"
            >
              <option value="available">Kosong</option>
              <option value="occupied">Terisi</option>
              <option value="reserved">Reservasi</option>
              <option value="cleaning">Dibersihkan</option>
            </select>
            <button
              v-if="canManageTables"
              type="button"
              @click="openEditModal(t)"
              class="p-1.5 rounded-lg bg-white text-slate-600 hover:text-indigo-600 border border-slate-200 cursor-pointer"
              title="Ubah Meja"
            >
              <Edit3 class="w-3.5 h-3.5" />
            </button>
            <button
              v-if="canManageTables"
              type="button"
              @click="deleteTarget = t"
              class="p-1.5 rounded-lg bg-white text-red-600 hover:bg-red-50 border border-red-200 cursor-pointer"
              title="Hapus Meja"
            >
              <Trash2 class="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Drawer CRUD Meja -->
    <SlideOverDrawer
      :show="showDrawer"
      :title="editingId ? 'Edit Meja' : 'Tambah Meja Baru'"
      width="md"
      @close="showDrawer = false"
    >
      <form id="cafe-table-form" @submit.prevent="saveTable" class="space-y-4">
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kode Meja *</label>
            <input v-model="form.code" required placeholder="M-01" class="field-input font-mono uppercase" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kapasitas *</label>
            <input v-model.number="form.capacity" type="number" min="1" max="50" required class="field-input pos-num" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Meja *</label>
          <input v-model="form.name" required placeholder="Meja 01 / VIP A" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Area / Zona</label>
          <input v-model="form.area" placeholder="Indoor / Outdoor / VIP" class="field-input" />
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="cafe-table-form" variant="primary" :loading="saving">Simpan Meja</AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Delete Confirm Modal -->
    <Teleport to="body">
      <div v-if="deleteTarget" @click.self="deleteTarget = null" class="fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Hapus Meja?</h3>
              <p class="text-xs text-slate-500 mt-1">Meja <strong>{{ deleteTarget.name }}</strong> akan dihapus dari denah aktif.</p>
            </div>
          </div>
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" size="sm" @click="deleteTarget = null">Batal</AppButton>
            <AppButton variant="danger" size="sm" :loading="deleting" @click="confirmRemoveTable">Ya, Hapus</AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
