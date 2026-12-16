<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  Plus,
  Pencil,
  Trash2,
  Truck,
  FileText,
  CheckCircle2,
  X,
  AlertTriangle,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import { sanitizePhoneEvent, sanitizePhonePasteEvent } from '../../utils/phone';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

const sync = useSyncStore();
const toast = useToast();

const tab = ref<'suppliers' | 'purchases'>('suppliers');
const suppliers = ref<any[]>([]);
const purchases = ref<any[]>([]);
const products = ref<any[]>([]);
const loading = ref(false);

const searchSup = ref('');
const searchPo = ref('');
const poStatusFilter = ref('');

// Supplier Drawer
const showSupDrawer = ref(false);
const editingSup = ref<any | null>(null);
const supSaving = ref(false);
const supError = ref('');
const supForm = reactive({
  name: '',
  contact_person: '',
  phone: '',
  email: '',
  address: '',
  is_active: true,
});

// PO Drawer
const showPoDrawer = ref(false);
const poSaving = ref(false);
const poError = ref('');
const poForm = reactive({
  supplier_id: '' as string | number,
  order_date: new Date().toISOString().slice(0, 10),
  notes: '',
  items: [{ product_id: '' as string | number, quantity: 1, unit_cost: 0 }],
});

// Confirm modals
const confirmPoTarget = ref<any | null>(null);
const confirmingPo = ref(false);
const deleteSupTarget = ref<any | null>(null);
const deletingSup = ref(false);

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

const formatDate = (val?: string | null) => {
  if (!val) return '—';
  return new Date(val).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
};

const filteredSuppliers = computed(() => {
  const q = searchSup.value.trim().toLowerCase();
  if (!q) return suppliers.value;
  return suppliers.value.filter(
    (s) =>
      (s.name || '').toLowerCase().includes(q) ||
      (s.contact_person || '').toLowerCase().includes(q) ||
      (s.phone || '').toLowerCase().includes(q)
  );
});

const filteredPurchases = computed(() => {
  const q = searchPo.value.trim().toLowerCase();
  return purchases.value.filter((po) => {
    if (poStatusFilter.value && po.status !== poStatusFilter.value) return false;
    if (!q) return true;
    return (
      (po.po_number || '').toLowerCase().includes(q) ||
      (po.supplier?.name || '').toLowerCase().includes(q)
    );
  });
});

const poEstimatedTotal = computed(() =>
  poForm.items.reduce((sum, item) => sum + Number(item.quantity || 0) * Number(item.unit_cost || 0), 0)
);

async function loadAll() {
  loading.value = true;
  try {
    const [s, po, p] = await Promise.all([
      http.get('/suppliers'),
      http.get('/purchases'),
      http.get('/products', { params: { per_page: 200 } }).catch(() => ({ data: { data: [] } })),
    ]);
    suppliers.value = s.data.data ?? [];
    purchases.value = po.data.data ?? [];
    products.value = (p.data.data ?? []).filter((item: any) => item.track_stock);
  } catch {
    toast.error('Gagal memuat data supplier & pembelian.');
  } finally {
    loading.value = false;
  }
}

function openCreateSup() {
  editingSup.value = null;
  supError.value = '';
  Object.assign(supForm, { name: '', contact_person: '', phone: '', email: '', address: '', is_active: true });
  showSupDrawer.value = true;
}

function openEditSup(s: any) {
  editingSup.value = s;
  supError.value = '';
  Object.assign(supForm, {
    name: s.name || '',
    contact_person: s.contact_person || '',
    phone: s.phone || '',
    email: s.email || '',
    address: s.address || '',
    is_active: Boolean(s.is_active ?? true),
  });
  showSupDrawer.value = true;
}

async function saveSupplier() {
  supSaving.value = true;
  supError.value = '';
  try {
    const payload = {
      name: supForm.name,
      contact_person: supForm.contact_person || null,
      phone: supForm.phone || null,
      email: supForm.email || null,
      address: supForm.address || null,
      is_active: supForm.is_active,
    };
    if (editingSup.value) {
      await http.put(`/suppliers/${editingSup.value.id}`, payload);
      toast.success('Supplier berhasil diperbarui.');
    } else {
      await http.post('/suppliers', payload);
      toast.success('Supplier baru berhasil ditambahkan.');
    }
    showSupDrawer.value = false;
    await loadAll();
  } catch (err: any) {
    supError.value = err.response?.data?.message || 'Gagal menyimpan supplier.';
    toast.error(supError.value);
  } finally {
    supSaving.value = false;
  }
}

async function deleteSupplier() {
  if (!deleteSupTarget.value) return;
  deletingSup.value = true;
  try {
    await http.delete(`/suppliers/${deleteSupTarget.value.id}`);
    toast.success(`Supplier "${deleteSupTarget.value.name}" dihapus.`);
    deleteSupTarget.value = null;
    await loadAll();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus supplier.');
  } finally {
    deletingSup.value = false;
  }
}

function openCreatePo(prefillSupplierId?: number) {
  poError.value = '';
  poForm.supplier_id = prefillSupplierId ?? '';
  poForm.order_date = new Date().toISOString().slice(0, 10);
  poForm.notes = '';
  poForm.items = [{ product_id: '', quantity: 1, unit_cost: 0 }];
  showPoDrawer.value = true;
}

function onSelectPoProduct(idx: number) {
  const row = poForm.items[idx];
  const prod = products.value.find((p) => Number(p.id) === Number(row.product_id));
  if (prod && row.unit_cost === 0) {
    row.unit_cost = Number(prod.cost_price || 0);
  }
}

async function savePo() {
  poSaving.value = true;
  poError.value = '';
  try {
    const validItems = poForm.items
      .filter((i) => i.product_id && i.quantity > 0)
      .map((i) => ({
        product_id: Number(i.product_id),
        quantity: Number(i.quantity),
        unit_cost: Number(i.unit_cost),
        conversion_factor: 1,
      }));
    if (validItems.length === 0) {
      poError.value = 'Tambahkan minimal 1 item produk.';
      poSaving.value = false;
      return;
    }
    await http.post('/purchases', {
      supplier_id: Number(poForm.supplier_id),
      order_date: poForm.order_date || undefined,
      notes: poForm.notes || undefined,
      items: validItems,
    });
    toast.success('Draft Purchase Order berhasil dibuat.');
    showPoDrawer.value = false;
    tab.value = 'purchases';
    await loadAll();
  } catch (err: any) {
    poError.value = err.response?.data?.message || 'Gagal membuat Purchase Order.';
    toast.error(poError.value);
  } finally {
    poSaving.value = false;
  }
}

async function executeConfirmPo() {
  if (!confirmPoTarget.value) return;
  confirmingPo.value = true;
  try {
    await http.post(`/purchases/${confirmPoTarget.value.id}/confirm`);
    toast.success(`PO ${confirmPoTarget.value.po_number} dikonfirmasi! Stok & HPP rata-rata diperbarui.`);
    confirmPoTarget.value = null;
    sync.markCatalogDirty(true);
    await loadAll();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengonfirmasi PO.');
  } finally {
    confirmingPo.value = false;
  }
}

onMounted(loadAll);
</script>

<template>
  <div class="space-y-5">
    <!-- Tabs -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70">
        <button
          type="button"
          @click="tab = 'suppliers'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="tab === 'suppliers' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <Truck class="w-3.5 h-3.5" /> Daftar Supplier ({{ suppliers.length }})
        </button>
        <button
          type="button"
          @click="tab = 'purchases'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="tab === 'purchases' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <FileText class="w-3.5 h-3.5" /> Purchase Order ({{ purchases.length }})
        </button>
      </div>
    </div>

    <!-- TAB 1: Suppliers -->
    <DataTableShell
      v-if="tab === 'suppliers'"
      v-model:search="searchSup"
      search-placeholder="Cari nama supplier, PIC, atau nomor telepon..."
      :loading="loading"
      :empty="filteredSuppliers.length === 0"
      empty-title="Belum ada supplier"
      empty-description="Tambahkan data pemasok barang agar proses restok & Purchase Order lebih terstruktur."
    >
      <template #actions>
        <AppButton variant="primary" size="md" @click="openCreateSup">
          <Plus class="w-4 h-4" /> Tambah Supplier
        </AppButton>
      </template>

      <template #emptyAction>
        <AppButton variant="primary" size="md" @click="openCreateSup">
          <Plus class="w-4 h-4" /> Tambah Supplier Pertama
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Supplier</th>
            <th class="px-4 py-3.5 font-semibold">Kontak / PIC</th>
            <th class="px-4 py-3.5 font-semibold">Alamat</th>
            <th class="px-4 py-3.5 font-semibold text-right">Total PO</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="s in filteredSuppliers" :key="s.id" class="hover:bg-slate-50/80">
            <td class="px-4 py-3">
              <p class="font-semibold text-slate-900">{{ s.name }}</p>
              <p v-if="s.email" class="text-xs text-slate-500">{{ s.email }}</p>
            </td>
            <td class="px-4 py-3">
              <p class="text-slate-800">{{ s.contact_person || '—' }}</p>
              <p class="text-xs text-slate-500 pos-num">{{ s.phone || '' }}</p>
            </td>
            <td class="px-4 py-3 text-slate-500 max-w-xs truncate">{{ s.address || '—' }}</td>
            <td class="px-4 py-3 text-right font-semibold text-slate-800 pos-num">
              {{ s.purchase_orders_count ?? 0 }} PO
            </td>
            <td class="px-4 py-3">
              <StatusBadge :status="s.is_active === false ? 'inactive' : 'active'" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <div class="inline-flex items-center gap-1">
                <AppButton variant="secondary" size="sm" @click="openCreatePo(s.id)">
                  + Buat PO
                </AppButton>
                <button
                  type="button"
                  @click="openEditSup(s)"
                  class="p-2 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-indigo-600 cursor-pointer"
                  title="Edit"
                >
                  <Pencil class="w-4 h-4" />
                </button>
                <button
                  type="button"
                  @click="deleteSupTarget = s"
                  class="p-2 rounded-lg text-slate-400 hover:bg-red-50 hover:text-red-600 cursor-pointer"
                  title="Hapus"
                >
                  <Trash2 class="w-4 h-4" />
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- TAB 2: Purchase Orders -->
    <DataTableShell
      v-else
      v-model:search="searchPo"
      search-placeholder="Cari nomor PO atau nama supplier..."
      :loading="loading"
      :empty="filteredPurchases.length === 0"
      empty-title="Belum ada Purchase Order"
      empty-description="Buat Purchase Order baru untuk mencatat restok barang masuk dari supplier."
    >
      <template #filters>
        <select v-model="poStatusFilter" class="field-input h-10 w-auto min-w-[140px]">
          <option value="">Semua Status</option>
          <option value="draft">Draft</option>
          <option value="received">Diterima</option>
        </select>
      </template>

      <template #actions>
        <AppButton variant="primary" size="md" @click="openCreatePo()">
          <Plus class="w-4 h-4" /> Buat Purchase Order
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">No. PO</th>
            <th class="px-4 py-3.5 font-semibold">Supplier</th>
            <th class="px-4 py-3.5 font-semibold">Tanggal</th>
            <th class="px-4 py-3.5 font-semibold">Rincian Item</th>
            <th class="px-4 py-3.5 font-semibold text-right">Total Nilai</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="po in filteredPurchases" :key="po.id" class="hover:bg-slate-50/80">
            <td class="px-4 py-3 font-mono font-bold text-slate-900 whitespace-nowrap">{{ po.po_number }}</td>
            <td class="px-4 py-3 font-medium text-slate-800">{{ po.supplier?.name || '—' }}</td>
            <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap pos-num">{{ formatDate(po.order_date || po.created_at) }}</td>
            <td class="px-4 py-3 text-xs text-slate-600 max-w-xs truncate">
              <span v-if="po.items?.length">
                {{ po.items.map((i: any) => `${i.product?.name || 'Item'} (${Number(i.quantity)})`).join(', ') }}
              </span>
              <span v-else class="text-slate-400">—</span>
            </td>
            <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num whitespace-nowrap">
              {{ formatIDR(po.total_amount) }}
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <StatusBadge :status="po.status" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <AppButton
                v-if="po.status === 'draft'"
                variant="success"
                size="sm"
                @click="confirmPoTarget = po"
              >
                <CheckCircle2 class="w-3.5 h-3.5" /> Terima & Tambah Stok
              </AppButton>
              <span v-else class="text-xs text-slate-400">Sudah masuk stok</span>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- Slide-Over Supplier -->
    <SlideOverDrawer
      :show="showSupDrawer"
      :title="editingSup ? 'Edit Supplier' : 'Tambah Supplier Baru'"
      subtitle="Informasi kontak pemasok barang untuk pembelian stok"
      width="md"
      @close="showSupDrawer = false"
    >
      <div v-if="supError" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ supError }}
      </div>
      <form id="supplier-form" @submit.prevent="saveSupplier" class="space-y-4">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Supplier *</label>
          <input v-model="supForm.name" required placeholder="Contoh: PT Distribusi Nusantara" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama PIC / Kontak</label>
          <input v-model="supForm.contact_person" placeholder="Bapak Budi" class="field-input" />
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Telepon</label>
            <input
              v-model="supForm.phone"
              type="tel"
              inputmode="numeric"
              maxlength="13"
              pattern="[0-9]*"
              placeholder="081234567890"
              class="field-input pos-num"
              @input="supForm.phone = sanitizePhoneEvent($event, 13)"
              @paste="supForm.phone = sanitizePhonePasteEvent($event, 13)"
            />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Email</label>
            <input v-model="supForm.email" type="email" placeholder="sales@supplier.id" class="field-input" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alamat</label>
          <textarea v-model="supForm.address" rows="2" class="field-input" />
        </div>
        <label v-if="editingSup" class="flex items-center justify-between px-3.5 py-3 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
          <span class="text-xs font-semibold text-slate-700">Status Supplier Aktif</span>
          <input v-model="supForm.is_active" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
        </label>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showSupDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="supplier-form" variant="primary" :loading="supSaving">
            {{ editingSup ? 'Simpan Perubahan' : 'Simpan Supplier' }}
          </AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Slide-Over Buat PO Multi-Item -->
    <SlideOverDrawer
      :show="showPoDrawer"
      title="Buat Purchase Order (PO)"
      subtitle="PO tersimpan sebagai Draft terlebih dahulu sebelum dikonfirmasi masuk stok"
      width="xl"
      @close="showPoDrawer = false"
    >
      <div v-if="poError" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ poError }}
      </div>
      <form id="po-form" @submit.prevent="savePo" class="space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Supplier *</label>
            <select v-model="poForm.supplier_id" required class="field-input">
              <option value="">-- Pilih Supplier --</option>
              <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Tanggal Order</label>
            <input v-model="poForm.order_date" type="date" class="field-input" />
          </div>
        </div>

        <div class="space-y-2.5 pt-2 border-t border-slate-100">
          <div class="flex items-center justify-between">
            <span class="text-xs font-bold uppercase tracking-wider text-slate-600">Daftar Barang Dibeli</span>
            <AppButton
              variant="secondary"
              size="sm"
              @click="poForm.items.push({ product_id: '', quantity: 1, unit_cost: 0 })"
            >
              <Plus class="w-3.5 h-3.5" /> Tambah Baris
            </AppButton>
          </div>

          <div
            v-for="(item, idx) in poForm.items"
            :key="idx"
            class="p-3 rounded-xl border border-slate-200/80 bg-slate-50/60 grid grid-cols-12 gap-2 items-end"
          >
            <div class="col-span-12 sm:col-span-5">
              <label class="block text-[11px] font-medium text-slate-500 mb-1">Produk</label>
              <select
                v-model="item.product_id"
                required
                @change="onSelectPoProduct(idx)"
                class="field-input bg-white text-xs"
              >
                <option value="">-- Pilih Produk --</option>
                <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} ({{ p.sku }})</option>
              </select>
            </div>
            <div class="col-span-4 sm:col-span-2">
              <label class="block text-[11px] font-medium text-slate-500 mb-1">Qty</label>
              <input v-model.number="item.quantity" type="number" min="1" step="any" required class="field-input bg-white text-xs pos-num" />
            </div>
            <div class="col-span-6 sm:col-span-4">
              <label class="block text-[11px] font-medium text-slate-500 mb-1">Harga Beli / Unit</label>
              <input v-model.number="item.unit_cost" type="number" min="0" required class="field-input bg-white text-xs pos-num" />
            </div>
            <div class="col-span-2 sm:col-span-1 flex justify-end">
              <button
                v-if="poForm.items.length > 1"
                type="button"
                @click="poForm.items.splice(idx, 1)"
                class="p-2 text-red-500 hover:bg-red-50 rounded-lg cursor-pointer"
              >
                <X class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan PO</label>
          <textarea v-model="poForm.notes" rows="2" placeholder="Nomor faktur supplier atau catatan pengiriman..." class="field-input" />
        </div>

        <div class="p-4 rounded-2xl bg-indigo-50/60 border border-indigo-200/70 flex items-center justify-between">
          <span class="text-xs font-semibold text-indigo-900">Estimasi Total Pembelian</span>
          <span class="text-xl font-bold text-indigo-700 pos-num">{{ formatIDR(poEstimatedTotal) }}</span>
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showPoDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="po-form" variant="primary" :loading="poSaving">Simpan Draft PO</AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Modal Konfirmasi Penerimaan PO (Moving Average HPP Info) -->
    <Teleport to="body">
      <div
        v-if="confirmPoTarget"
        @click.self="confirmPoTarget = null"
        class="fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-green-50 text-green-600 flex items-center justify-center shrink-0">
              <CheckCircle2 class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Konfirmasi Penerimaan Barang?</h3>
              <p class="text-xs text-slate-600 mt-1 leading-relaxed">
                PO <strong class="font-mono text-slate-900">{{ confirmPoTarget.po_number }}</strong> senilai
                <strong class="pos-num text-slate-900">{{ formatIDR(confirmPoTarget.total_amount) }}</strong> akan ditandai <strong>Diterima</strong>.
              </p>
              <div class="mt-3 p-3 rounded-xl bg-slate-50 border border-slate-200/80 text-xs text-slate-600 space-y-1">
                <p>• Stok seluruh item otomatis ditambahkan ke cabang aktif.</p>
                <p>• HPP (Harga Beli) produk dihitung ulang otomatis menggunakan metode <strong>Moving Average</strong>.</p>
              </div>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-2">
            <AppButton variant="secondary" size="sm" @click="confirmPoTarget = null">Batal</AppButton>
            <AppButton variant="success" size="sm" :loading="confirmingPo" @click="executeConfirmPo">
              Konfirmasi & Tambah Stok
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Delete Supplier Modal -->
    <Teleport to="body">
      <div
        v-if="deleteSupTarget"
        @click.self="deleteSupTarget = null"
        class="fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Hapus Supplier?</h3>
              <p class="text-xs text-slate-500 mt-1">
                Supplier <strong class="text-slate-800">{{ deleteSupTarget.name }}</strong> akan dihapus dari daftar aktif.
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-2">
            <AppButton variant="secondary" size="sm" @click="deleteSupTarget = null">Batal</AppButton>
            <AppButton variant="danger" size="sm" :loading="deletingSup" @click="deleteSupplier">Ya, Hapus</AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
