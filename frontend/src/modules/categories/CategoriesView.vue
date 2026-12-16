<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  Plus,
  LayoutGrid,
  List,
  Pencil,
  Trash2,
  AlertTriangle,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import {
  getAllCategoryIcons,
  getCategoryIconsForBusiness,
  getCategoryPlaceholderForBusiness,
  resolveCategoryIcon,
} from '../../utils/categoryIcons';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

const auth = useAuthStore();
const sync = useSyncStore();
const toast = useToast();

const businessType = computed(() => auth.user?.tenant?.business_type || 'general');
const recommendedIcons = computed(() => getCategoryIconsForBusiness(businessType.value));
const allIcons = getAllCategoryIcons();
const canToggleAllIcons = computed(() => recommendedIcons.value.length < allIcons.length);
const showAllIcons = ref(false);
const visibleIcons = computed(() => (showAllIcons.value ? allIcons : recommendedIcons.value));
const namePlaceholder = computed(() => getCategoryPlaceholderForBusiness(businessType.value));

const categories = ref<any[]>([]);
const loading = ref(false);
const viewMode = ref<'grid' | 'table'>('grid');
const search = ref('');

const showDrawer = ref(false);
const editingCategory = ref<any | null>(null);
const saving = ref(false);
const errorMsg = ref('');

const deleteTarget = ref<any | null>(null);
const deleting = ref(false);

const form = reactive({
  name: '',
  description: '',
  icon: 'package',
  is_active: true,
});

const filteredCategories = computed(() => {
  const q = search.value.trim().toLowerCase();
  if (!q) return categories.value;
  return categories.value.filter(
    (c) =>
      (c.name || '').toLowerCase().includes(q) ||
      (c.description || '').toLowerCase().includes(q)
  );
});

async function loadCategories() {
  loading.value = true;
  try {
    const { data } = await http.get('/categories');
    categories.value = data.data ?? [];
  } catch {
    toast.error('Gagal memuat daftar kategori.');
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  editingCategory.value = null;
  errorMsg.value = '';
  showAllIcons.value = false;
  const defaultIcon = recommendedIcons.value[0]?.name || 'package';
  Object.assign(form, { name: '', description: '', icon: defaultIcon, is_active: true });
  showDrawer.value = true;
}

function openEdit(c: any) {
  editingCategory.value = c;
  errorMsg.value = '';
  const currentIcon = c.icon || recommendedIcons.value[0]?.name || 'package';
  const inRecommended = recommendedIcons.value.some((item) => item.name === currentIcon);
  showAllIcons.value = !inRecommended;
  Object.assign(form, {
    name: c.name || '',
    description: c.description || '',
    icon: currentIcon,
    is_active: Boolean(c.is_active ?? true),
  });
  showDrawer.value = true;
}

async function saveCategory() {
  saving.value = true;
  errorMsg.value = '';
  try {
    if (editingCategory.value) {
      await http.put(`/categories/${editingCategory.value.id}`, { ...form });
      toast.success('Kategori berhasil diperbarui.');
    } else {
      await http.post('/categories', { ...form });
      toast.success('Kategori baru berhasil ditambahkan.');
    }
    showDrawer.value = false;
    sync.markCatalogDirty(true);
    await loadCategories();
  } catch (err: any) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan kategori.';
    toast.error(errorMsg.value);
  } finally {
    saving.value = false;
  }
}

async function toggleActive(c: any) {
  const next = !c.is_active;
  try {
    await http.put(`/categories/${c.id}`, { is_active: next });
    c.is_active = next;
    sync.markCatalogDirty(true);
    toast.success(`Kategori "${c.name}" ${next ? 'diaktifkan' : 'dinonaktifkan'}.`);
  } catch {
    toast.error('Gagal mengubah status kategori.');
  }
}

async function confirmDelete() {
  if (!deleteTarget.value) return;
  deleting.value = true;
  try {
    await http.delete(`/categories/${deleteTarget.value.id}`);
    toast.success(`Kategori "${deleteTarget.value.name}" dihapus.`);
    deleteTarget.value = null;
    sync.markCatalogDirty(true);
    await loadCategories();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus kategori.');
  } finally {
    deleting.value = false;
  }
}

onMounted(loadCategories);
</script>

<template>
  <div class="space-y-5">
    <DataTableShell
      v-model:search="search"
      search-placeholder="Cari nama atau deskripsi kategori..."
      :loading="loading"
      :empty="filteredCategories.length === 0"
      empty-title="Belum ada kategori"
      empty-description="Kelompokkan produk agar kasir lebih cepat menemukan barang di layar POS."
    >
      <template #actions>
        <div class="inline-flex items-center p-1 rounded-xl bg-slate-100 border border-slate-200/70">
          <button
            type="button"
            @click="viewMode = 'grid'"
            class="p-1.5 rounded-lg transition-colors cursor-pointer"
            :class="viewMode === 'grid' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-500 hover:text-slate-700'"
            title="Tampilan Grid Kartu"
          >
            <LayoutGrid class="w-4 h-4" />
          </button>
          <button
            type="button"
            @click="viewMode = 'table'"
            class="p-1.5 rounded-lg transition-colors cursor-pointer"
            :class="viewMode === 'table' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-500 hover:text-slate-700'"
            title="Tampilan Tabel"
          >
            <List class="w-4 h-4" />
          </button>
        </div>

        <AppButton variant="primary" size="md" @click="openCreate">
          <Plus class="w-4 h-4" /> Tambah Kategori
        </AppButton>
      </template>

      <template #emptyAction>
        <AppButton variant="primary" size="md" @click="openCreate">
          <Plus class="w-4 h-4" /> Buat Kategori Pertama
        </AppButton>
      </template>

      <!-- Grid Kartu -->
      <div v-if="viewMode === 'grid'" class="p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
        <div
          v-for="c in filteredCategories"
          :key="c.id"
          class="rounded-2xl border border-slate-200/80 bg-white p-4 flex flex-col justify-between gap-4 hover:border-indigo-300/80 hover:shadow-sm transition-all"
        >
          <div class="flex items-start justify-between gap-3">
            <div class="w-11 h-11 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
              <component :is="resolveCategoryIcon(c.icon)" class="w-5 h-5" />
            </div>
            <button
              type="button"
              role="switch"
              :aria-checked="Boolean(c.is_active)"
              @click="toggleActive(c)"
              class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors cursor-pointer shrink-0"
              :class="c.is_active ? 'bg-indigo-600' : 'bg-slate-200'"
              :title="c.is_active ? 'Nonaktifkan kategori' : 'Aktifkan kategori'"
            >
              <span
                class="inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition-transform"
                :class="c.is_active ? 'translate-x-6' : 'translate-x-1'"
              />
            </button>
          </div>

          <div>
            <h3 class="text-sm font-bold text-slate-900 truncate">{{ c.name }}</h3>
            <p class="text-xs text-slate-500 mt-1 line-clamp-2 min-h-[32px]">
              {{ c.description || 'Tidak ada deskripsi tambahan.' }}
            </p>
          </div>

          <div class="pt-3 border-t border-slate-100 flex items-center justify-between">
            <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 text-xs font-semibold pos-num">
              {{ c.products_count ?? 0 }} produk
            </span>
            <div class="flex items-center gap-1">
              <button
                type="button"
                @click="openEdit(c)"
                class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-indigo-600 transition-colors cursor-pointer"
                title="Edit"
              >
                <Pencil class="w-4 h-4" />
              </button>
              <button
                type="button"
                @click="deleteTarget = c"
                class="p-1.5 rounded-lg text-slate-400 hover:bg-red-50 hover:text-red-600 transition-colors cursor-pointer"
                title="Hapus"
              >
                <Trash2 class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Tabel -->
      <table v-else class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-slate-500 text-xs uppercase tracking-wider border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Kategori</th>
            <th class="px-4 py-3.5 font-semibold">Deskripsi</th>
            <th class="px-4 py-3.5 font-semibold text-right">Jumlah Produk</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="c in filteredCategories" :key="c.id" class="hover:bg-slate-50/80">
            <td class="px-4 py-3">
              <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                  <component :is="resolveCategoryIcon(c.icon)" class="w-4 h-4" />
                </div>
                <span class="font-semibold text-slate-900">{{ c.name }}</span>
              </div>
            </td>
            <td class="px-4 py-3 text-slate-500 max-w-xs truncate">{{ c.description || '—' }}</td>
            <td class="px-4 py-3 text-right font-semibold text-slate-800 pos-num">
              {{ c.products_count ?? 0 }}
            </td>
            <td class="px-4 py-3">
              <button type="button" @click="toggleActive(c)" class="cursor-pointer">
                <StatusBadge :status="c.is_active ? 'active' : 'inactive'" />
              </button>
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <div class="inline-flex items-center gap-1">
                <button
                  type="button"
                  @click="openEdit(c)"
                  class="p-2 rounded-lg text-slate-600 hover:bg-slate-100 hover:text-indigo-600 cursor-pointer"
                  title="Edit"
                >
                  <Pencil class="w-4 h-4" />
                </button>
                <button
                  type="button"
                  @click="deleteTarget = c"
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

    <!-- Slide-Over CRUD Kategori -->
    <SlideOverDrawer
      :show="showDrawer"
      :title="editingCategory ? 'Edit Kategori' : 'Tambah Kategori Baru'"
      subtitle="Pilih nama dan ikon visual agar mudah dikenali di layar kasir"
      width="md"
      @close="showDrawer = false"
    >
      <div v-if="errorMsg" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ errorMsg }}
      </div>

      <form id="category-form" @submit.prevent="saveCategory" class="space-y-4">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Kategori *</label>
          <input v-model="form.name" required :placeholder="namePlaceholder" class="field-input" />
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Deskripsi</label>
          <textarea v-model="form.description" rows="2" placeholder="Opsional..." class="field-input" />
        </div>

        <div>
          <div class="flex items-center justify-between gap-2 mb-2">
            <label class="block text-xs font-semibold text-slate-700">Pilih Ikon Kategori</label>
            <button
              v-if="canToggleAllIcons"
              type="button"
              @click="showAllIcons = !showAllIcons"
              class="text-[11px] font-semibold text-indigo-600 hover:text-indigo-700 cursor-pointer"
            >
              {{ showAllIcons ? 'Sesuai jenis usaha' : 'Lihat semua ikon' }}
            </button>
          </div>
          <div class="grid grid-cols-4 gap-2">
            <button
              v-for="item in visibleIcons"
              :key="item.name"
              type="button"
              @click="form.icon = item.name"
              class="p-2.5 rounded-xl border flex flex-col items-center gap-1.5 transition-all cursor-pointer"
              :class="
                form.icon === item.name
                  ? 'border-indigo-600 bg-indigo-50 text-indigo-700 ring-2 ring-indigo-500/20'
                  : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:bg-slate-50'
              "
            >
              <component :is="item.component" class="w-5 h-5" />
              <span class="text-[10px] font-medium truncate w-full text-center">{{ item.label }}</span>
            </button>
          </div>
        </div>

        <label class="flex items-center justify-between px-3.5 py-3 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
          <div>
            <p class="text-xs font-semibold text-slate-800">Tampilkan di Kasir (Aktif)</p>
            <p class="text-[11px] text-slate-500">Kategori nonaktif disembunyikan dari filter POS.</p>
          </div>
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
        </label>
      </form>

      <template #footer>
        <div class="flex items-center justify-end gap-2">
          <AppButton variant="secondary" @click="showDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="category-form" variant="primary" :loading="saving">
            {{ editingCategory ? 'Simpan Perubahan' : 'Simpan Kategori' }}
          </AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Delete Confirmation Modal -->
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
              <h3 class="text-base font-bold text-slate-900">Hapus Kategori?</h3>
              <p class="text-xs text-slate-500 mt-1">
                Kategori <strong class="text-slate-800">{{ deleteTarget.name }}</strong> akan dihapus. Produk di dalamnya tetap aman tanpa kategori.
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
