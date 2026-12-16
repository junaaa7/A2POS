<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import {
  ChefHat,
  RefreshCw,
  Printer,
  CheckCircle2,
  Flame,
  Clock,
  Plus,
  Trash2,
  SlidersHorizontal,
  AlertTriangle,
  User,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { printKitchenTicket } from '../../services/hardware/PrinterAdapter';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

interface KitchenTicketRecord {
  id: number;
  ticket_number: string;
  customer_name?: string | null;
  order_type: 'dine_in' | 'takeaway';
  status: 'queued' | 'preparing' | 'ready' | 'served' | 'cancelled';
  items_snapshot: Array<{
    product_id: number;
    product_name: string;
    variant_name: string | null;
    quantity: number;
    unit_name: string | null;
    modifiers: Array<{ id?: number; group_name?: string; name: string; price?: number }>;
    notes: string | null;
  }>;
  notes: string | null;
  created_at: string;
  prepared_at: string | null;
  ready_at: string | null;
  served_at: string | null;
  dining_table?: { id: number; code: string; name: string; area: string | null } | null;
  transaction?: {
    id: number;
    invoice_number: string;
    status: string;
    customer_name?: string | null;
    customer?: { id: number; name: string; phone?: string | null } | null;
  } | null;
}

interface ModifierRecord {
  id: number;
  product_id: number | null;
  group_name: string;
  name: string;
  price: string | number;
  is_active: boolean;
  product?: { id: number; name: string; sku: string } | null;
}

const auth = useAuthStore();
const toast = useToast();
const activeTab = ref<'kds' | 'modifiers'>('kds');
const tickets = ref<KitchenTicketRecord[]>([]);
const modifiers = ref<ModifierRecord[]>([]);
const products = ref<Array<{ id: number; name: string; sku: string }>>([]);
const loading = ref(false);
const includeClosed = ref(false);

const showModDrawer = ref(false);
const savingMod = ref(false);
const modForm = reactive({
  product_id: '' as string | number,
  group_name: 'Topping',
  name: '',
  price: 0,
});

const deleteModTarget = ref<ModifierRecord | null>(null);
const deletingMod = ref(false);

let refreshTimer: number | null = null;

const queuedTickets = computed(() => tickets.value.filter((t) => t.status === 'queued'));
const preparingTickets = computed(() => tickets.value.filter((t) => t.status === 'preparing'));
const readyTickets = computed(() => tickets.value.filter((t) => t.status === 'ready'));
const closedTickets = computed(() => tickets.value.filter((t) => t.status === 'served' || t.status === 'cancelled'));

const formatIDR = (val: string | number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

const formatTime = (iso: string) =>
  new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

function getDisplayCustomerName(ticket: KitchenTicketRecord): string | null {
  const raw = ticket.customer_name || ticket.transaction?.customer_name || ticket.transaction?.customer?.name || '';
  const trimmed = raw.trim();
  return trimmed.length > 0 ? trimmed : null;
}

async function loadTickets() {
  loading.value = true;
  try {
    const { data } = await http.get('/modules/cafe/kitchen-tickets', {
      params: { include_closed: includeClosed.value ? 1 : 0 },
    });
    tickets.value = data.data ?? [];
  } finally {
    loading.value = false;
  }
}

async function loadModifiers() {
  const [modRes, prodRes] = await Promise.all([
    http.get('/modules/cafe/modifiers'),
    auth.can('products.manage') ? http.get('/products', { params: { per_page: 100 } }) : Promise.resolve({ data: { data: [] } }),
  ]);
  modifiers.value = modRes.data.data ?? [];
  products.value = prodRes.data.data ?? [];
}

async function advanceStatus(ticket: KitchenTicketRecord, status: KitchenTicketRecord['status']) {
  try {
    await http.patch(`/modules/cafe/kitchen-tickets/${ticket.id}/status`, { status });
    toast.success(`Tiket ${ticket.ticket_number} diperbarui.`);
    await loadTickets();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memperbarui status tiket.');
  }
}

async function handlePrintKot(ticket: KitchenTicketRecord) {
  const res = await printKitchenTicket({
    ...ticket,
    customer_name: getDisplayCustomerName(ticket),
  });
  if (res.ok) toast.success(res.message);
  else toast.warning(res.message);
}

async function createModifier() {
  savingMod.value = true;
  try {
    await http.post('/modules/cafe/modifiers', {
      product_id: modForm.product_id || null,
      group_name: modForm.group_name,
      name: modForm.name,
      price: modForm.price,
    });
    showModDrawer.value = false;
    Object.assign(modForm, { product_id: '', group_name: 'Topping', name: '', price: 0 });
    await loadModifiers();
    toast.success('Topping / modifier berhasil ditambahkan.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menambah topping.');
  } finally {
    savingMod.value = false;
  }
}

async function confirmDeleteModifier() {
  if (!deleteModTarget.value) return;
  deletingMod.value = true;
  try {
    await http.delete(`/modules/cafe/modifiers/${deleteModTarget.value.id}`);
    toast.success(`Topping "${deleteModTarget.value.name}" dihapus.`);
    deleteModTarget.value = null;
    await loadModifiers();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus topping.');
  } finally {
    deletingMod.value = false;
  }
}

onMounted(async () => {
  await Promise.all([loadTickets(), loadModifiers()]);
  refreshTimer = window.setInterval(() => {
    if (activeTab.value === 'kds') void loadTickets();
  }, 15000);
});

onBeforeUnmount(() => {
  if (refreshTimer) window.clearInterval(refreshTimer);
});
</script>

<template>
  <div class="space-y-5">
    <!-- Top Header & Tabs -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
          <ChefHat class="w-5 h-5 text-indigo-600" /> Dapur (KDS) & Topping Menu
        </h2>
        <p class="text-xs text-slate-500 mt-0.5">Auto-refresh tiap 15 detik untuk memantau pesanan dapur real-time.</p>
      </div>

      <div class="flex items-center gap-2 flex-wrap">
        <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70">
          <button
            type="button"
            @click="activeTab = 'kds'"
            :class="activeTab === 'kds' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
            class="px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all cursor-pointer"
          >
            Papan Dapur (KDS)
          </button>
          <button
            type="button"
            @click="activeTab = 'modifiers'"
            :class="activeTab === 'modifiers' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
            class="px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all inline-flex items-center gap-1 cursor-pointer"
          >
            <SlidersHorizontal class="w-3.5 h-3.5" /> Topping & Modifier
          </button>
        </div>

        <AppButton v-if="activeTab === 'kds'" variant="secondary" size="sm" @click="loadTickets">
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': loading }" /> Segarkan
        </AppButton>
      </div>
    </div>

    <!-- TAB 1: KDS 3-Column Board -->
    <template v-if="activeTab === 'kds'">
      <div class="flex items-center justify-end">
        <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-600 cursor-pointer">
          <input v-model="includeClosed" @change="loadTickets" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
          <span>Tampilkan tiket yang sudah disajikan / dibatalkan</span>
        </label>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 items-start">
        <!-- Kolom 1: Antre -->
        <section class="bg-slate-100/80 rounded-2xl border border-slate-200/80 p-3.5 space-y-3">
          <h3 class="text-sm font-bold text-amber-800 flex items-center gap-1.5 px-1">
            <Clock class="w-4 h-4 text-amber-600" /> Antre ({{ queuedTickets.length }})
          </h3>
          <div v-if="queuedTickets.length === 0" class="py-10 text-center text-xs text-slate-400">
            Tidak ada pesanan antre.
          </div>
          <div v-for="t in queuedTickets" :key="t.id" class="bg-white rounded-2xl border border-amber-200 shadow-2xs p-4 space-y-3">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="font-mono text-xs font-bold text-slate-900">{{ t.ticket_number }}</p>
                <p class="text-xs font-bold text-indigo-700 mt-0.5">
                  {{ t.order_type === 'takeaway' ? 'Takeaway' : t.dining_table ? `${t.dining_table.code} • ${t.dining_table.name}` : 'Dine-in' }}
                </p>
                <p
                  v-if="getDisplayCustomerName(t)"
                  class="mt-1.5 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 text-slate-900 text-xs font-bold max-w-full"
                >
                  <User class="w-3.5 h-3.5 text-indigo-600 shrink-0" />
                  <span class="truncate">{{ getDisplayCustomerName(t) }}</span>
                </p>
              </div>
              <div class="text-right">
                <span class="text-[11px] font-semibold text-slate-500 pos-num">{{ formatTime(t.created_at) }}</span>
                <button type="button" @click="handlePrintKot(t)" class="block ml-auto mt-1 p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer" title="Cetak KOT">
                  <Printer class="w-3.5 h-3.5" />
                </button>
              </div>
            </div>

            <div class="border-t border-dashed border-slate-200 pt-2.5 space-y-1.5 text-xs">
              <div v-for="(item, idx) in t.items_snapshot" :key="idx">
                <p class="font-semibold text-slate-900">
                  {{ item.quantity }}x {{ item.product_name }}
                  <span v-if="item.variant_name" class="text-slate-500 font-normal">({{ item.variant_name }})</span>
                </p>
                <p v-for="(m, mi) in item.modifiers" :key="mi" class="text-[11px] text-indigo-600 pl-3">+ {{ m.name }}</p>
                <p v-if="item.notes" class="text-[11px] italic text-amber-700 pl-3">* {{ item.notes }}</p>
              </div>
              <p v-if="t.notes" class="text-[11px] bg-amber-50 text-amber-900 p-2 rounded-lg font-medium">Catatan: {{ t.notes }}</p>
            </div>

            <div class="flex gap-2 pt-1">
              <AppButton variant="primary" size="sm" block class="!bg-amber-500 hover:!bg-amber-600 !border-amber-500" @click="advanceStatus(t, 'preparing')">
                Mulai Masak
              </AppButton>
              <AppButton variant="secondary" size="sm" class="!text-red-600 !border-red-200 hover:!bg-red-50" @click="advanceStatus(t, 'cancelled')">
                Batal
              </AppButton>
            </div>
          </div>
        </section>

        <!-- Kolom 2: Sedang Dimasak -->
        <section class="bg-slate-100/80 rounded-2xl border border-slate-200/80 p-3.5 space-y-3">
          <h3 class="text-sm font-bold text-indigo-800 flex items-center gap-1.5 px-1">
            <Flame class="w-4 h-4 text-indigo-600" /> Sedang Dimasak ({{ preparingTickets.length }})
          </h3>
          <div v-if="preparingTickets.length === 0" class="py-10 text-center text-xs text-slate-400">
            Belum ada pesanan sedang dimasak.
          </div>
          <div v-for="t in preparingTickets" :key="t.id" class="bg-white rounded-2xl border border-indigo-200 shadow-2xs p-4 space-y-3">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="font-mono text-xs font-bold text-slate-900">{{ t.ticket_number }}</p>
                <p class="text-xs font-bold text-indigo-700 mt-0.5">
                  {{ t.order_type === 'takeaway' ? 'Takeaway' : t.dining_table ? `${t.dining_table.code} • ${t.dining_table.name}` : 'Dine-in' }}
                </p>
                <p
                  v-if="getDisplayCustomerName(t)"
                  class="mt-1.5 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 text-slate-900 text-xs font-bold max-w-full"
                >
                  <User class="w-3.5 h-3.5 text-indigo-600 shrink-0" />
                  <span class="truncate">{{ getDisplayCustomerName(t) }}</span>
                </p>
              </div>
              <div class="text-right">
                <span class="text-[11px] font-semibold text-slate-500 pos-num">{{ formatTime(t.created_at) }}</span>
                <button type="button" @click="handlePrintKot(t)" class="block ml-auto mt-1 p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer" title="Cetak KOT">
                  <Printer class="w-3.5 h-3.5" />
                </button>
              </div>
            </div>

            <div class="border-t border-dashed border-slate-200 pt-2.5 space-y-1.5 text-xs">
              <div v-for="(item, idx) in t.items_snapshot" :key="idx">
                <p class="font-semibold text-slate-900">
                  {{ item.quantity }}x {{ item.product_name }}
                  <span v-if="item.variant_name" class="text-slate-500 font-normal">({{ item.variant_name }})</span>
                </p>
                <p v-for="(m, mi) in item.modifiers" :key="mi" class="text-[11px] text-indigo-600 pl-3">+ {{ m.name }}</p>
                <p v-if="item.notes" class="text-[11px] italic text-amber-700 pl-3">* {{ item.notes }}</p>
              </div>
            </div>

            <AppButton variant="primary" size="sm" block @click="advanceStatus(t, 'ready')">Tandai Siap Saji</AppButton>
          </div>
        </section>

        <!-- Kolom 3: Siap Saji -->
        <section class="bg-slate-100/80 rounded-2xl border border-slate-200/80 p-3.5 space-y-3">
          <h3 class="text-sm font-bold text-green-800 flex items-center gap-1.5 px-1">
            <CheckCircle2 class="w-4 h-4 text-green-600" /> Siap Saji ({{ readyTickets.length }})
          </h3>
          <div v-if="readyTickets.length === 0" class="py-10 text-center text-xs text-slate-400">
            Belum ada pesanan siap disajikan.
          </div>
          <div v-for="t in readyTickets" :key="t.id" class="bg-white rounded-2xl border border-green-300 shadow-2xs p-4 space-y-3">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="font-mono text-xs font-bold text-slate-900">{{ t.ticket_number }}</p>
                <p class="text-xs font-bold text-green-700 mt-0.5">
                  {{ t.order_type === 'takeaway' ? 'Takeaway' : t.dining_table ? `${t.dining_table.code} • ${t.dining_table.name}` : 'Dine-in' }}
                </p>
                <p
                  v-if="getDisplayCustomerName(t)"
                  class="mt-1.5 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 text-slate-900 text-xs font-bold max-w-full"
                >
                  <User class="w-3.5 h-3.5 text-green-600 shrink-0" />
                  <span class="truncate">{{ getDisplayCustomerName(t) }}</span>
                </p>
              </div>
              <button type="button" @click="handlePrintKot(t)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer" title="Cetak KOT">
                <Printer class="w-3.5 h-3.5" />
              </button>
            </div>

            <div class="border-t border-dashed border-slate-200 pt-2.5 space-y-1 text-xs">
              <div v-for="(item, idx) in t.items_snapshot" :key="idx">
                <p class="font-semibold text-slate-900">{{ item.quantity }}x {{ item.product_name }}</p>
              </div>
            </div>

            <AppButton variant="success" size="sm" block @click="advanceStatus(t, 'served')">Selesai / Disajikan</AppButton>
          </div>
        </section>
      </div>

      <!-- Riwayat Tiket Selesai -->
      <div v-if="includeClosed && closedTickets.length > 0" class="card-surface p-4 space-y-2.5">
        <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500">Tiket Selesai / Dibatalkan ({{ closedTickets.length }})</h4>
        <div class="divide-y divide-slate-100 text-xs">
          <div v-for="t in closedTickets" :key="t.id" class="py-2.5 flex items-center justify-between gap-2">
            <div class="flex items-center flex-wrap gap-x-2 gap-y-1 min-w-0">
              <span class="font-mono font-bold text-slate-800">{{ t.ticket_number }}</span>
              <span class="text-slate-500">{{ t.order_type === 'takeaway' ? 'Takeaway' : t.dining_table?.name || 'Dine-in' }}</span>
              <span
                v-if="getDisplayCustomerName(t)"
                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-slate-100 text-slate-800 font-semibold"
              >
                <User class="w-3 h-3 text-slate-500 shrink-0" />
                <span>{{ getDisplayCustomerName(t) }}</span>
              </span>
            </div>
            <StatusBadge :status="t.status" />
          </div>
        </div>
      </div>
    </template>

    <!-- TAB 2: Topping & Modifier -->
    <template v-else>
      <div class="flex flex-wrap justify-between items-center gap-3">
        <p class="text-xs text-slate-500">Kelola opsi tambahan menu seperti Topping, Level Gula, Level Es, atau Ukuran Gelas.</p>
        <AppButton v-if="auth.can('products.manage')" variant="primary" size="sm" @click="showModDrawer = true">
          <Plus class="w-4 h-4" /> Tambah Topping / Modifier
        </AppButton>
      </div>

      <div class="card-surface overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Grup</th>
              <th class="px-4 py-3.5 font-semibold">Nama Opsi</th>
              <th class="px-4 py-3.5 font-semibold">Berlaku Untuk</th>
              <th class="px-4 py-3.5 font-semibold text-right">Harga Tambahan</th>
              <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-if="modifiers.length === 0">
              <td colspan="5" class="px-4 py-10 text-center text-slate-400 text-xs">Belum ada topping / modifier.</td>
            </tr>
            <tr v-for="m in modifiers" :key="m.id" class="hover:bg-slate-50/80">
              <td class="px-4 py-3 font-semibold text-indigo-700">{{ m.group_name }}</td>
              <td class="px-4 py-3 font-bold text-slate-900">{{ m.name }}</td>
              <td class="px-4 py-3 text-xs text-slate-600">
                {{ m.product ? `${m.product.name} (${m.product.sku})` : 'Semua Menu Cafe (Global)' }}
              </td>
              <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num">
                {{ Number(m.price) > 0 ? `+${formatIDR(m.price)}` : 'Gratis' }}
              </td>
              <td class="px-4 py-3 text-right">
                <button
                  v-if="auth.can('products.manage')"
                  type="button"
                  @click="deleteModTarget = m"
                  class="p-2 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 cursor-pointer"
                >
                  <Trash2 class="w-4 h-4" />
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <SlideOverDrawer
        :show="showModDrawer"
        title="Tambah Topping / Modifier"
        width="md"
        @close="showModDrawer = false"
      >
        <form id="modifier-form" @submit.prevent="createModifier" class="space-y-4">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Grup Opsi *</label>
            <input v-model="modForm.group_name" required placeholder="Topping / Level Gula / Ukuran" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Topping / Pilihan *</label>
            <input v-model="modForm.name" required placeholder="Extra Shot / Boba / Less Sugar" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Harga Tambahan (Rp) *</label>
            <input v-model.number="modForm.price" type="number" min="0" required class="field-input pos-num" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Berlaku Untuk Produk</label>
            <select v-model="modForm.product_id" class="field-input">
              <option value="">Semua Menu Cafe (Global)</option>
              <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} ({{ p.sku }})</option>
            </select>
          </div>
        </form>
        <template #footer>
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" @click="showModDrawer = false">Batal</AppButton>
            <AppButton type="submit" form="modifier-form" variant="primary" :loading="savingMod">Simpan</AppButton>
          </div>
        </template>
      </SlideOverDrawer>

      <Teleport to="body">
        <div v-if="deleteModTarget" @click.self="deleteModTarget = null" class="fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4">
          <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
            <div class="flex items-start gap-3">
              <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
                <AlertTriangle class="w-5 h-5" />
              </div>
              <div>
                <h3 class="text-base font-bold text-slate-900">Hapus Topping?</h3>
                <p class="text-xs text-slate-500 mt-1">Topping <strong>{{ deleteModTarget.name }}</strong> akan dihapus dari pilihan kasir.</p>
              </div>
            </div>
            <div class="flex justify-end gap-2">
              <AppButton variant="secondary" size="sm" @click="deleteModTarget = null">Batal</AppButton>
              <AppButton variant="danger" size="sm" :loading="deletingMod" @click="confirmDeleteModifier">Ya, Hapus</AppButton>
            </div>
          </div>
        </div>
      </Teleport>
    </template>
  </div>
</template>
