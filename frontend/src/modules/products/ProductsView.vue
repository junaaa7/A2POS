<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  Plus,
  Trash2,
  Package,
  Grid2X2,
  Layers,
  Pencil,
  Upload,
  ImageOff,
  X,
  AlertTriangle,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

const auth = useAuthStore();
const sync = useSyncStore();
const toast = useToast();

const products = ref<any[]>([]);
const categories = ref<any[]>([]);
const units = ref<any[]>([]);
const loading = ref(false);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);

const filters = reactive({
  search: '',
  category_id: '',
  type: '',
  is_active: '',
});

const isFashionEnabled = computed(() => Boolean(auth.user?.settings?.modules?.retail_fashion));
const isGroceryEnabled = computed(() => Boolean(auth.user?.settings?.modules?.grocery_minimarket));

// Drawer state
const showDrawer = ref(false);
const editingProduct = ref<any | null>(null);
const drawerTab = ref<'main' | 'variants' | 'grocery'>('main');
const saving = ref(false);
const errorMsg = ref('');

// Image upload preview
const imageFile = ref<File | null>(null);
const imagePreviewUrl = ref<string | null>(null);

const form = reactive({
  type: 'standard' as 'standard' | 'variant' | 'service',
  sku: '',
  barcode: '',
  name: '',
  description: '',
  category_id: '' as string | number,
  base_unit_id: '' as string | number,
  cost_price: 0,
  sell_price: 0,
  min_stock: 5,
  initial_stock: 0,
  is_active: true,
  variants: [{ sku: '', name: '', sell_price: 0, initial_stock: 0 }],
  product_units: [] as Array<{ unit_id: number | ''; conversion_factor: number; sell_price: number; barcode: string }>,
  price_tiers: [] as Array<{ min_qty: number; unit_price: number }>,
});

// Fashion Matrix Generator inside Variants tab
const matrixSaving = ref(false);
const matrixForm = reactive({
  sizesText: 'S, M, L, XL',
  colorsText: 'Hitam, Putih',
  default_cost: 0,
  default_sell: 0,
  default_min_stock: 2,
  initial_stock: 0,
});

// Delete confirm modal
const deleteTarget = ref<any | null>(null);
const deleting = ref(false);

const apiOrigin = computed(() => {
  const base = import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api/v1';
  return base.replace(/\/api\/v1\/?$/, '');
});

function resolveImageUrl(path?: string | null): string | null {
  if (!path) return null;
  if (path.startsWith('http://') || path.startsWith('https://')) return path;
  return `${apiOrigin.value}/storage/${path.replace(/^\/+/, '')}`;
}

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

function getStockTotal(p: any): number {
  return (p.stocks ?? []).reduce((acc: number, s: any) => acc + Number(s.quantity || 0), 0);
}

function getStockStatus(p: any): 'safe' | 'low' | 'out' {
  const qty = getStockTotal(p);
  if (qty <= 0) return 'out';
  if (qty <= Number(p.min_stock || 0)) return 'low';
  return 'safe';
}

function typeLabel(t: string): string {
  if (t === 'variant') return 'Bervariasi';
  if (t === 'service') return 'Jasa';
  return 'Standar';
}

const showVariantsTab = computed(() => {
  if (form.type === 'service') return false;
  if (form.type === 'variant') return true;
  return Boolean(editingProduct.value && isFashionEnabled.value);
});

const showGroceryTab = computed(() => isGroceryEnabled.value && form.type === 'standard');

async function loadMeta() {
  const [catRes, unitRes] = await Promise.all([http.get('/categories'), http.get('/units')]);
  categories.value = catRes.data.data ?? [];
  units.value = unitRes.data.data ?? [];
}

async function loadProducts(targetPage = 1) {
  loading.value = true;
  try {
    const { data } = await http.get('/products', {
      params: {
        page: targetPage,
        per_page: 20,
        search: filters.search || undefined,
        category_id: filters.category_id || undefined,
        type: filters.type || undefined,
        is_active: filters.is_active !== '' ? filters.is_active : undefined,
      },
    });
    products.value = data.data ?? [];
    page.value = data.current_page ?? 1;
    lastPage.value = data.last_page ?? 1;
    total.value = data.total ?? products.value.length;
  } catch {
    toast.error('Gagal memuat daftar produk.');
  } finally {
    loading.value = false;
  }
}

function resetForm() {
  editingProduct.value = null;
  drawerTab.value = 'main';
  errorMsg.value = '';
  imageFile.value = null;
  imagePreviewUrl.value = null;
  Object.assign(form, {
    type: 'standard',
    sku: '',
    barcode: '',
    name: '',
    description: '',
    category_id: '',
    base_unit_id: '',
    cost_price: 0,
    sell_price: 0,
    min_stock: 5,
    initial_stock: 0,
    is_active: true,
    variants: [{ sku: '', name: '', sell_price: 0, initial_stock: 0 }],
    product_units: [],
    price_tiers: [],
  });
}

function openCreate() {
  resetForm();
  showDrawer.value = true;
}

function openEdit(p: any, initialTab: 'main' | 'variants' | 'grocery' = 'main') {
  resetForm();
  editingProduct.value = p;
  drawerTab.value = initialTab;
  Object.assign(form, {
    type: p.type || 'standard',
    sku: p.sku || '',
    barcode: p.barcode || '',
    name: p.name || '',
    description: p.description || '',
    category_id: p.category_id ?? '',
    base_unit_id: p.base_unit_id ?? '',
    cost_price: Number(p.cost_price) || 0,
    sell_price: Number(p.sell_price) || 0,
    min_stock: Number(p.min_stock) || 0,
    initial_stock: 0,
    is_active: Boolean(p.is_active ?? true),
    variants: [],
    product_units: (p.product_units ?? []).map((u: any) => ({
      unit_id: u.unit_id,
      conversion_factor: Number(u.conversion_factor),
      sell_price: Number(u.sell_price),
      barcode: u.barcode || '',
    })),
    price_tiers: (p.price_tiers ?? []).map((t: any) => ({
      min_qty: Number(t.min_qty),
      unit_price: Number(t.unit_price),
    })),
  });
  imagePreviewUrl.value = resolveImageUrl(p.image_path);

  matrixForm.sizesText = 'S, M, L, XL';
  matrixForm.colorsText = 'Hitam, Putih';
  matrixForm.default_cost = Number(p.cost_price) || 0;
  matrixForm.default_sell = Number(p.sell_price) || 0;
  matrixForm.default_min_stock = Number(p.min_stock) || 2;
  matrixForm.initial_stock = 0;

  showDrawer.value = true;
}

function handleFileChange(e: Event) {
  const input = e.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  if (file.size > 2 * 1024 * 1024) {
    toast.warning('Ukuran gambar maksimal 2 MB.');
    input.value = '';
    return;
  }
  imageFile.value = file;
  imagePreviewUrl.value = URL.createObjectURL(file);
}

function clearSelectedImage() {
  imageFile.value = null;
  imagePreviewUrl.value = editingProduct.value ? resolveImageUrl(editingProduct.value.image_path) : null;
}

function buildProductFormData(isEdit: boolean): FormData {
  const fd = new FormData();
  if (isEdit) fd.append('_method', 'PUT');
  if (!isEdit) fd.append('type', form.type);
  fd.append('sku', form.sku);
  if (form.barcode) fd.append('barcode', form.barcode);
  fd.append('name', form.name);
  if (form.description) fd.append('description', form.description);
  if (form.category_id) fd.append('category_id', String(form.category_id));
  if (form.base_unit_id) fd.append('base_unit_id', String(form.base_unit_id));
  fd.append('cost_price', String(form.cost_price));
  fd.append('sell_price', String(form.sell_price));
  fd.append('min_stock', String(form.min_stock));
  fd.append('is_active', form.is_active ? '1' : '0');
  if (!isEdit && form.type === 'standard') {
    fd.append('initial_stock', String(form.initial_stock || 0));
  }
  if (imageFile.value) {
    fd.append('image', imageFile.value);
  }
  if (!isEdit && form.type === 'variant') {
    form.variants.forEach((v, idx) => {
      if (!v.sku || !v.name) return;
      fd.append(`variants[${idx}][sku]`, v.sku);
      fd.append(`variants[${idx}][name]`, v.name);
      fd.append(`variants[${idx}][sell_price]`, String(v.sell_price));
      fd.append(`variants[${idx}][initial_stock]`, String(v.initial_stock || 0));
    });
  }
  if (isGroceryEnabled.value && form.type === 'standard') {
    const validUnits = form.product_units.filter((u) => u.unit_id && u.conversion_factor > 0);
    validUnits.forEach((u, idx) => {
      fd.append(`product_units[${idx}][unit_id]`, String(u.unit_id));
      fd.append(`product_units[${idx}][conversion_factor]`, String(u.conversion_factor));
      fd.append(`product_units[${idx}][sell_price]`, String(u.sell_price));
      if (u.barcode) fd.append(`product_units[${idx}][barcode]`, u.barcode);
    });
    const validTiers = form.price_tiers.filter((t) => t.min_qty > 0 && t.unit_price >= 0);
    validTiers.forEach((t, idx) => {
      fd.append(`price_tiers[${idx}][min_qty]`, String(t.min_qty));
      fd.append(`price_tiers[${idx}][unit_price]`, String(t.unit_price));
    });
  }
  return fd;
}

async function saveProduct() {
  saving.value = true;
  errorMsg.value = '';
  try {
    const isEdit = Boolean(editingProduct.value);
    const validUnits = form.product_units.filter((u) => u.unit_id && u.conversion_factor > 0);
    const validTiers = form.price_tiers.filter((t) => t.min_qty > 0 && t.unit_price >= 0);

    if (imageFile.value) {
      const fd = buildProductFormData(isEdit);
      if (isEdit) {
        await http.post(`/products/${editingProduct.value.id}`, fd);
      } else {
        await http.post('/products', fd);
      }
    } else if (isEdit) {
      const payload: any = {
        sku: form.sku,
        barcode: form.barcode || null,
        name: form.name,
        description: form.description || null,
        category_id: form.category_id || null,
        base_unit_id: form.base_unit_id || null,
        cost_price: form.cost_price,
        sell_price: form.sell_price,
        min_stock: form.min_stock,
        is_active: form.is_active,
      };
      if (isGroceryEnabled.value && form.type === 'standard') {
        payload.product_units = validUnits;
        payload.price_tiers = validTiers;
      }
      await http.put(`/products/${editingProduct.value.id}`, payload);
    } else {
      const payload: any = {
        type: form.type,
        sku: form.sku,
        barcode: form.barcode || null,
        name: form.name,
        description: form.description || null,
        category_id: form.category_id || null,
        base_unit_id: form.base_unit_id || null,
        cost_price: form.cost_price,
        sell_price: form.sell_price,
        min_stock: form.min_stock,
        initial_stock: form.initial_stock,
        is_active: form.is_active,
        variants: form.type === 'variant' ? form.variants : undefined,
        product_units: validUnits.length > 0 ? validUnits : undefined,
        price_tiers: validTiers.length > 0 ? validTiers : undefined,
      };
      await http.post('/products', payload);
    }

    toast.success(isEdit ? 'Perubahan produk berhasil disimpan.' : 'Produk baru berhasil ditambahkan.');
    showDrawer.value = false;
    sync.markCatalogDirty(true);
    await loadProducts(page.value);
  } catch (err: any) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan produk.';
    toast.error(errorMsg.value);
  } finally {
    saving.value = false;
  }
}

async function submitVariantMatrix() {
  if (!editingProduct.value) return;
  matrixSaving.value = true;
  errorMsg.value = '';
  try {
    const sizes = matrixForm.sizesText
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean);
    const colors = matrixForm.colorsText
      .split(',')
      .map((c) => c.trim())
      .filter(Boolean);

    const { data } = await http.post(`/modules/fashion/products/${editingProduct.value.id}/variant-matrix`, {
      sizes,
      colors,
      default_cost: matrixForm.default_cost,
      default_sell: matrixForm.default_sell,
      default_min_stock: matrixForm.default_min_stock,
      initial_stock: matrixForm.initial_stock,
    });
    toast.success(data.message || 'Matriks varian berhasil dibuat.');
    sync.markCatalogDirty(true);
    await loadProducts(page.value);
    const refreshed = products.value.find((p) => p.id === editingProduct.value?.id);
    if (refreshed) {
      editingProduct.value = refreshed;
      form.type = refreshed.type;
    }
  } catch (err: any) {
    errorMsg.value = err.response?.data?.message || 'Gagal membuat matriks varian.';
    toast.error(errorMsg.value);
  } finally {
    matrixSaving.value = false;
  }
}

async function confirmDelete() {
  if (!deleteTarget.value) return;
  deleting.value = true;
  try {
    await http.delete(`/products/${deleteTarget.value.id}`);
    toast.success(`Produk "${deleteTarget.value.name}" berhasil dihapus.`);
    deleteTarget.value = null;
    sync.markCatalogDirty(true);
    await loadProducts(page.value);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus produk.');
  } finally {
    deleting.value = false;
  }
}

onMounted(async () => {
  await Promise.all([loadMeta(), loadProducts(1)]);
});
</script>

<template>
  <div class="space-y-5">
    <DataTableShell
      v-model:search="filters.search"
      search-placeholder="Cari nama produk, SKU, atau barcode..."
      :loading="loading"
      :empty="products.length === 0"
      empty-title="Belum ada produk"
      empty-description="Tambahkan produk pertama atau ubah filter pencarian untuk melihat katalog Anda."
      :page="page"
      :last-page="lastPage"
      :total="total"
      @search="loadProducts(1)"
      @page-change="loadProducts"
    >
      <template #filters>
        <select
          v-model="filters.category_id"
          @change="loadProducts(1)"
          class="field-input h-10 w-auto min-w-[150px]"
        >
          <option value="">Semua Kategori</option>
          <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>

        <select
          v-model="filters.type"
          @change="loadProducts(1)"
          class="field-input h-10 w-auto min-w-[130px]"
        >
          <option value="">Semua Tipe</option>
          <option value="standard">Standar</option>
          <option value="variant">Bervariasi</option>
          <option value="service">Jasa</option>
        </select>

        <select
          v-model="filters.is_active"
          @change="loadProducts(1)"
          class="field-input h-10 w-auto min-w-[125px]"
        >
          <option value="">Semua Status</option>
          <option value="true">Aktif</option>
          <option value="false">Nonaktif</option>
        </select>
      </template>

      <template #actions>
        <AppButton variant="primary" size="md" @click="openCreate">
          <Plus class="w-4 h-4" /> Tambah Produk
        </AppButton>
      </template>

      <template #emptyAction>
        <AppButton variant="primary" size="md" @click="openCreate">
          <Plus class="w-4 h-4" /> Tambah Produk Pertama
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-slate-500 text-xs uppercase tracking-wider border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Produk</th>
            <th class="px-4 py-3.5 font-semibold">Kategori</th>
            <th class="px-4 py-3.5 font-semibold">Tipe</th>
            <th class="px-4 py-3.5 font-semibold text-right">Harga Beli</th>
            <th class="px-4 py-3.5 font-semibold text-right">Harga Jual</th>
            <th class="px-4 py-3.5 font-semibold text-right">Stok Cabang</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr
            v-for="p in products"
            :key="p.id"
            class="hover:bg-slate-50/80 transition-colors"
          >
            <td class="px-4 py-3">
              <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-slate-100 border border-slate-200/70 overflow-hidden flex items-center justify-center shrink-0 text-slate-400">
                  <img
                    v-if="resolveImageUrl(p.image_path)"
                    :src="resolveImageUrl(p.image_path) || ''"
                    :alt="p.name"
                    class="w-full h-full object-cover"
                  />
                  <Package v-else class="w-5 h-5" />
                </div>
                <div class="min-w-0">
                  <p class="font-semibold text-slate-900 truncate max-w-[240px]">{{ p.name }}</p>
                  <div class="flex items-center gap-1.5 flex-wrap text-xs text-slate-500 mt-0.5">
                    <span class="font-mono text-[11px]">{{ p.sku }}</span>
                    <span v-if="p.barcode" class="text-slate-400">• {{ p.barcode }}</span>
                    <span
                      v-if="p.variants?.length"
                      class="px-1.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 font-semibold text-[10px]"
                    >
                      {{ p.variants.length }} varian
                    </span>
                    <span
                      v-if="p.price_tiers?.length"
                      class="px-1.5 py-0.5 rounded-full bg-green-50 text-green-700 font-semibold text-[10px]"
                    >
                      {{ p.price_tiers.length }} tier grosir
                    </span>
                  </div>
                </div>
              </div>
            </td>
            <td class="px-4 py-3 text-slate-600 whitespace-nowrap">{{ p.category?.name ?? '—' }}</td>
            <td class="px-4 py-3 whitespace-nowrap">
              <span
                class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold"
                :class="{
                  'bg-slate-100 text-slate-700': p.type === 'standard',
                  'bg-indigo-50 text-indigo-700': p.type === 'variant',
                  'bg-amber-50 text-amber-800': p.type === 'service',
                }"
              >
                {{ typeLabel(p.type) }}
              </span>
            </td>
            <td class="px-4 py-3 text-right text-slate-600 pos-num whitespace-nowrap">
              {{ formatIDR(p.cost_price) }}
            </td>
            <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num whitespace-nowrap">
              {{ formatIDR(p.sell_price) }}
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <span v-if="p.type === 'service'" class="text-xs text-slate-400">Non-stok</span>
              <div v-else class="inline-flex items-center gap-2 justify-end">
                <span class="font-semibold text-slate-800 pos-num">
                  {{ getStockTotal(p) }} {{ p.base_unit?.short_name ?? '' }}
                </span>
                <StatusBadge :status="getStockStatus(p)" />
              </div>
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <StatusBadge :status="p.is_active ? 'active' : 'inactive'" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <div class="inline-flex items-center gap-1">
                <button
                  type="button"
                  @click="openEdit(p, 'main')"
                  class="p-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-indigo-600 transition-colors cursor-pointer"
                  title="Edit Produk"
                >
                  <Pencil class="w-4 h-4" />
                </button>
                <button
                  v-if="isFashionEnabled && p.type !== 'service'"
                  type="button"
                  @click="openEdit(p, 'variants')"
                  class="px-2.5 py-1.5 rounded-lg bg-indigo-50 text-indigo-700 hover:bg-indigo-100 text-xs font-semibold inline-flex items-center gap-1 cursor-pointer"
                  title="Generator Matriks Varian (Ukuran x Warna)"
                >
                  <Grid2X2 class="w-3.5 h-3.5" /> Matriks
                </button>
                <button
                  v-if="isGroceryEnabled && p.type === 'standard'"
                  type="button"
                  @click="openEdit(p, 'grocery')"
                  class="px-2.5 py-1.5 rounded-lg bg-green-50 text-green-700 hover:bg-green-100 text-xs font-semibold inline-flex items-center gap-1 cursor-pointer"
                  title="Atur Multi-Satuan & Harga Grosir"
                >
                  <Layers class="w-3.5 h-3.5" /> Grosir
                </button>
                <button
                  type="button"
                  @click="deleteTarget = p"
                  class="p-2 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 transition-colors cursor-pointer"
                  title="Hapus Produk"
                >
                  <Trash2 class="w-4 h-4" />
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- Slide-Over Drawer Form Produk -->
    <SlideOverDrawer
      :show="showDrawer"
      :title="editingProduct ? 'Edit Produk' : 'Tambah Produk Baru'"
      :subtitle="editingProduct ? `${editingProduct.sku} • ${editingProduct.name}` : 'Lengkapi informasi produk untuk katalog kasir & stok'"
      width="xl"
      @close="showDrawer = false"
    >
      <!-- Tabs -->
      <div class="flex items-center gap-1 p-1 rounded-xl bg-slate-100 mb-5">
        <button
          type="button"
          @click="drawerTab = 'main'"
          class="flex-1 py-2 px-3 rounded-lg text-xs font-semibold transition-all cursor-pointer"
          :class="drawerTab === 'main' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          Info Utama
        </button>
        <button
          v-if="showVariantsTab"
          type="button"
          @click="drawerTab = 'variants'"
          class="flex-1 py-2 px-3 rounded-lg text-xs font-semibold transition-all cursor-pointer"
          :class="drawerTab === 'variants' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          Varian & Matriks
        </button>
        <button
          v-if="showGroceryTab"
          type="button"
          @click="drawerTab = 'grocery'"
          class="flex-1 py-2 px-3 rounded-lg text-xs font-semibold transition-all cursor-pointer"
          :class="drawerTab === 'grocery' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          Multi-Satuan & Grosir
        </button>
      </div>

      <div v-if="errorMsg" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ errorMsg }}
      </div>

      <form id="product-drawer-form" @submit.prevent="saveProduct" class="space-y-4">
        <!-- TAB 1: Info Utama -->
        <div v-show="drawerTab === 'main'" class="space-y-4">
          <!-- Upload Foto Produk -->
          <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-slate-50/70 flex items-center gap-4">
            <div class="w-16 h-16 rounded-xl bg-white border border-slate-200 overflow-hidden flex items-center justify-center shrink-0 text-slate-300">
              <img v-if="imagePreviewUrl" :src="imagePreviewUrl" alt="Preview" class="w-full h-full object-cover" />
              <ImageOff v-else class="w-6 h-6" />
            </div>
            <div class="flex-1 min-w-0">
              <p class="text-xs font-semibold text-slate-800">Foto Produk (Opsional)</p>
              <p class="text-[11px] text-slate-500 mt-0.5">JPG, PNG, atau WEBP maksimal 2 MB.</p>
              <div class="flex items-center gap-2 mt-2">
                <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white border border-slate-200 hover:bg-slate-50 text-xs font-semibold text-slate-700 cursor-pointer">
                  <Upload class="w-3.5 h-3.5 text-indigo-600" />
                  <span>{{ imageFile ? 'Ganti File' : 'Pilih Gambar' }}</span>
                  <input type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="handleFileChange" />
                </label>
                <button
                  v-if="imageFile"
                  type="button"
                  @click="clearSelectedImage"
                  class="text-xs text-slate-500 hover:text-red-600 cursor-pointer"
                >
                  Batalkan
                </button>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Tipe Produk</label>
              <select v-model="form.type" :disabled="Boolean(editingProduct)" class="field-input disabled:bg-slate-100 disabled:text-slate-500">
                <option value="standard">Produk Standar</option>
                <option value="variant">Produk Bervariasi</option>
                <option value="service">Jasa (Tanpa Stok)</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">SKU *</label>
              <input v-model="form.sku" required placeholder="Contoh: PRD-001" class="field-input font-mono" />
            </div>
            <div class="sm:col-span-2">
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Produk *</label>
              <input v-model="form.name" required placeholder="Contoh: Kopi Susu Aren 250ml" class="field-input" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Barcode</label>
              <input v-model="form.barcode" placeholder="EAN-13 / Code128" class="field-input font-mono" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kategori</label>
              <select v-model="form.category_id" class="field-input">
                <option value="">-- Pilih Kategori --</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Satuan Dasar</label>
              <select v-model="form.base_unit_id" class="field-input">
                <option value="">-- Pilih Satuan --</option>
                <option v-for="u in units" :key="u.id" :value="u.id">{{ u.name }} ({{ u.short_name }})</option>
              </select>
            </div>
            <div class="flex items-end">
              <label class="flex items-center justify-between w-full h-[42px] px-3.5 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
                <span class="text-xs font-semibold text-slate-700">Status Produk Aktif</span>
                <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
              </label>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Harga Beli (HPP) *</label>
              <input v-model.number="form.cost_price" type="number" min="0" required class="field-input pos-num" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Harga Jual *</label>
              <input v-model.number="form.sell_price" type="number" min="0" required class="field-input pos-num" />
            </div>
            <template v-if="form.type === 'standard'">
              <div v-if="!editingProduct">
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Stok Awal Cabang</label>
                <input v-model.number="form.initial_stock" type="number" min="0" class="field-input pos-num" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Batas Stok Minimum</label>
                <input v-model.number="form.min_stock" type="number" min="0" class="field-input pos-num" />
              </div>
            </template>
            <div class="sm:col-span-2">
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Deskripsi Singkat</label>
              <textarea v-model="form.description" rows="2" placeholder="Catatan internal atau detail produk..." class="field-input" />
            </div>
          </div>
        </div>

        <!-- TAB 2: Varian & Matriks -->
        <div v-show="drawerTab === 'variants'" class="space-y-4">
          <!-- Saat Membuat Produk Baru Bertipe Varian -->
          <div v-if="!editingProduct && form.type === 'variant'" class="space-y-3">
            <div class="flex items-center justify-between">
              <div>
                <p class="text-sm font-semibold text-slate-900">Daftar Varian Awal</p>
                <p class="text-xs text-slate-500">Tambahkan kombinasi ukuran, warna, atau rasa.</p>
              </div>
              <AppButton
                size="sm"
                variant="secondary"
                @click="form.variants.push({ sku: '', name: '', sell_price: form.sell_price, initial_stock: 0 })"
              >
                <Plus class="w-3.5 h-3.5" /> Baris Varian
              </AppButton>
            </div>
            <div v-for="(v, idx) in form.variants" :key="idx" class="grid grid-cols-12 gap-2 items-center">
              <input v-model="v.sku" placeholder="SKU Varian" :required="form.type === 'variant'" class="col-span-3 field-input text-xs font-mono" />
              <input v-model="v.name" placeholder="Nama (Hitam - L)" :required="form.type === 'variant'" class="col-span-4 field-input text-xs" />
              <input v-model.number="v.sell_price" type="number" min="0" placeholder="Harga" class="col-span-3 field-input text-xs pos-num" />
              <input v-model.number="v.initial_stock" type="number" min="0" placeholder="Stok" class="col-span-1 field-input text-xs pos-num px-2" />
              <button
                v-if="form.variants.length > 1"
                type="button"
                @click="form.variants.splice(idx, 1)"
                class="col-span-1 p-1.5 text-red-500 hover:bg-red-50 rounded-lg cursor-pointer"
              >
                <X class="w-4 h-4" />
              </button>
            </div>
          </div>

          <!-- Saat Mengedit Produk: Tampilkan Varian Terdaftar + Generator Matriks Fashion -->
          <template v-if="editingProduct">
            <div v-if="editingProduct.variants?.length" class="space-y-2">
              <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">
                Varian Terdaftar ({{ editingProduct.variants.length }})
              </p>
              <div class="rounded-xl border border-slate-200 divide-y divide-slate-100 max-h-48 overflow-y-auto">
                <div
                  v-for="v in editingProduct.variants"
                  :key="v.id"
                  class="px-3.5 py-2.5 flex items-center justify-between text-xs"
                >
                  <div>
                    <p class="font-semibold text-slate-800">{{ v.name }}</p>
                    <p class="font-mono text-[11px] text-slate-400">{{ v.sku }}</p>
                  </div>
                  <span class="font-bold text-slate-900 pos-num">{{ formatIDR(v.sell_price) }}</span>
                </div>
              </div>
            </div>

            <div v-if="isFashionEnabled" class="p-4 rounded-2xl border border-indigo-200/80 bg-indigo-50/40 space-y-3.5">
              <div class="flex items-center gap-2">
                <div class="w-8 h-8 rounded-xl bg-indigo-100 text-indigo-600 flex items-center justify-center">
                  <Grid2X2 class="w-4 h-4" />
                </div>
                <div>
                  <h4 class="text-sm font-bold text-slate-900">Generator Matriks Varian (Fashion)</h4>
                  <p class="text-xs text-slate-500">Buat kombinasi otomatis Ukuran x Warna sekaligus tanpa duplikasi.</p>
                </div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Daftar Ukuran (koma)</label>
                  <input v-model="matrixForm.sizesText" placeholder="S, M, L, XL" class="field-input bg-white" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Daftar Warna (koma)</label>
                  <input v-model="matrixForm.colorsText" placeholder="Hitam, Putih, Navy" class="field-input bg-white" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">HPP Default</label>
                  <input v-model.number="matrixForm.default_cost" type="number" min="0" class="field-input bg-white pos-num" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Harga Jual Default</label>
                  <input v-model.number="matrixForm.default_sell" type="number" min="0" class="field-input bg-white pos-num" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Stok Awal / Varian</label>
                  <input v-model.number="matrixForm.initial_stock" type="number" min="0" class="field-input bg-white pos-num" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Stok Minimum</label>
                  <input v-model.number="matrixForm.default_min_stock" type="number" min="0" class="field-input bg-white pos-num" />
                </div>
              </div>
              <div class="flex justify-end">
                <AppButton variant="primary" size="sm" :loading="matrixSaving" @click="submitVariantMatrix">
                  <Grid2X2 class="w-3.5 h-3.5" /> Generate Matriks Sekarang
                </AppButton>
              </div>
            </div>
          </template>
        </div>

        <!-- TAB 3: Multi-Satuan & Harga Grosir (Grocery) -->
        <div v-show="drawerTab === 'grocery'" class="space-y-5">
          <div class="space-y-2.5">
            <div class="flex items-center justify-between">
              <div>
                <p class="text-sm font-semibold text-slate-900">Multi-Satuan (Pack / Lusin / Dus)</p>
                <p class="text-xs text-slate-500">Konversi otomatis ke satuan dasar saat penjualan di kasir.</p>
              </div>
              <AppButton
                size="sm"
                variant="secondary"
                @click="form.product_units.push({ unit_id: '', conversion_factor: 12, sell_price: 0, barcode: '' })"
              >
                <Plus class="w-3.5 h-3.5" /> Tambah Satuan
              </AppButton>
            </div>
            <div v-if="form.product_units.length === 0" class="p-4 rounded-xl border border-dashed border-slate-200 text-center text-xs text-slate-400">
              Belum ada konversi multi-satuan.
            </div>
            <div v-for="(u, idx) in form.product_units" :key="idx" class="grid grid-cols-12 gap-2 items-center">
              <select v-model="u.unit_id" class="col-span-3 field-input text-xs">
                <option value="">Satuan</option>
                <option v-for="unit in units" :key="unit.id" :value="unit.id">{{ unit.short_name }}</option>
              </select>
              <input v-model.number="u.conversion_factor" type="number" min="1" placeholder="Isi" class="col-span-2 field-input text-xs pos-num" />
              <input v-model.number="u.sell_price" type="number" min="0" placeholder="Harga Jual" class="col-span-3 field-input text-xs pos-num" />
              <input v-model="u.barcode" placeholder="Barcode" class="col-span-3 field-input text-xs font-mono" />
              <button type="button" @click="form.product_units.splice(idx, 1)" class="col-span-1 p-1.5 text-red-500 hover:bg-red-50 rounded-lg cursor-pointer">
                <X class="w-4 h-4" />
              </button>
            </div>
          </div>

          <div class="space-y-2.5 border-t border-slate-100 pt-4">
            <div class="flex items-center justify-between">
              <div>
                <p class="text-sm font-semibold text-slate-900">Harga Bertingkat Grosir</p>
                <p class="text-xs text-slate-500">Harga grosir aktif otomatis saat kuantitas mencapai batas minimum.</p>
              </div>
              <AppButton
                size="sm"
                variant="secondary"
                @click="form.price_tiers.push({ min_qty: 10, unit_price: Math.max(0, form.sell_price - 500) })"
              >
                <Plus class="w-3.5 h-3.5" /> Tambah Tier
              </AppButton>
            </div>
            <div v-if="form.price_tiers.length === 0" class="p-4 rounded-xl border border-dashed border-slate-200 text-center text-xs text-slate-400">
              Belum ada tier harga grosir.
            </div>
            <div v-for="(t, idx) in form.price_tiers" :key="idx" class="grid grid-cols-12 gap-2 items-center">
              <div class="col-span-5">
                <input v-model.number="t.min_qty" type="number" min="2" placeholder="Min Qty (pcs)" class="field-input text-xs pos-num" />
              </div>
              <div class="col-span-6">
                <input v-model.number="t.unit_price" type="number" min="0" placeholder="Harga Grosir / satuan dasar" class="field-input text-xs pos-num" />
              </div>
              <button type="button" @click="form.price_tiers.splice(idx, 1)" class="col-span-1 p-1.5 text-red-500 hover:bg-red-50 rounded-lg cursor-pointer">
                <X class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>
      </form>

      <template #footer>
        <div class="flex items-center justify-end gap-2">
          <AppButton variant="secondary" @click="showDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="product-drawer-form" variant="primary" :loading="saving">
            {{ editingProduct ? 'Simpan Perubahan' : 'Simpan Produk' }}
          </AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Modal Konfirmasi Hapus -->
    <Teleport to="body">
      <div
        v-if="deleteTarget"
        @click.self="deleteTarget = null"
        class="fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Hapus Produk?</h3>
              <p class="text-xs text-slate-500 mt-1">
                Produk <strong class="text-slate-800">{{ deleteTarget.name }}</strong> akan diarsipkan dari katalog aktif. Riwayat transaksi lama tetap aman.
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-2">
            <AppButton variant="secondary" size="sm" @click="deleteTarget = null">Batal</AppButton>
            <AppButton variant="danger" size="sm" :loading="deleting" @click="confirmDelete">Ya, Hapus</AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
