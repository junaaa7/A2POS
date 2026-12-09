<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  Plus,
  Pencil,
  Trash2,
  RotateCcw,
  Receipt,
  FolderKanban,
  AlertTriangle,
  WalletCards,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import KpiCard from '../../components/ui/KpiCard.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

const toast = useToast();

const tab = ref<'expenses' | 'categories'>('expenses');
const loading = ref(true);
const expenses = ref<any[]>([]);
const categories = ref<any[]>([]);
const totalAmount = ref(0);
const pagination = reactive({ current_page: 1, last_page: 1, total: 0 });
const hasOpenShift = ref<boolean>(false);

const filters = reactive({
  date_from: '',
  date_to: '',
  expense_category_id: '',
  payment_source: '',
  search: '',
});

const showExpenseDrawer = ref(false);
const editingExpenseId = ref<number | null>(null);
const expenseForm = reactive({
  expense_category_id: '' as string | number,
  expense_date: new Date().toISOString().slice(0, 10),
  amount: 0,
  payment_source: 'other' as 'cash_drawer' | 'bank' | 'other',
  description: '',
  saving: false,
  error: '',
});

const editingCatId = ref<number | null>(null);
const catForm = reactive({
  name: '',
  description: '',
  is_active: true,
  saving: false,
  error: '',
});

const deleteTarget = ref<{ kind: 'expense' | 'category'; item: any } | null>(null);
const deleting = ref(false);

const formatIDR = (val: string | number | null | undefined) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

function sourceLabel(src: string) {
  if (src === 'cash_drawer') return { text: 'Kas Laci Kasir', cls: 'bg-amber-50 text-amber-800 border-amber-200' };
  if (src === 'bank') return { text: 'Transfer Bank', cls: 'bg-indigo-50 text-indigo-700 border-indigo-200' };
  return { text: 'Lainnya', cls: 'bg-slate-100 text-slate-700 border-slate-200' };
}

async function loadCategories() {
  const { data } = await http.get('/expense-categories');
  categories.value = data.data ?? [];
}

async function checkActiveShift() {
  try {
    const { data } = await http.get('/cash-sessions/active');
    hasOpenShift.value = Boolean(data.data);
  } catch {
    hasOpenShift.value = false;
  }
}

async function loadExpenses(page = 1) {
  loading.value = true;
  try {
    const { data } = await http.get('/expenses', {
      params: {
        page,
        per_page: 20,
        date_from: filters.date_from || undefined,
        date_to: filters.date_to || undefined,
        expense_category_id: filters.expense_category_id || undefined,
        payment_source: filters.payment_source || undefined,
        search: filters.search || undefined,
      },
    });
    expenses.value = data.data ?? [];
    totalAmount.value = Number(data.total_amount) || 0;
    pagination.current_page = data.current_page ?? 1;
    pagination.last_page = data.last_page ?? 1;
    pagination.total = data.total ?? 0;
  } catch {
    toast.error('Gagal memuat daftar pengeluaran.');
  } finally {
    loading.value = false;
  }
}

function resetFilters() {
  Object.assign(filters, {
    date_from: '',
    date_to: '',
    expense_category_id: '',
    payment_source: '',
    search: '',
  });
  loadExpenses(1);
}

async function openCreateExpense() {
  await checkActiveShift();
  editingExpenseId.value = null;
  Object.assign(expenseForm, {
    expense_category_id: categories.value[0]?.id ?? '',
    expense_date: new Date().toISOString().slice(0, 10),
    amount: 0,
    payment_source: 'other',
    description: '',
    error: '',
  });
  showExpenseDrawer.value = true;
}

async function openEditExpense(exp: any) {
  await checkActiveShift();
  editingExpenseId.value = exp.id;
  Object.assign(expenseForm, {
    expense_category_id: exp.expense_category_id,
    expense_date: exp.expense_date,
    amount: Number(exp.amount),
    payment_source: exp.payment_source,
    description: exp.description ?? '',
    error: '',
  });
  showExpenseDrawer.value = true;
}

async function submitExpense() {
  expenseForm.error = '';
  expenseForm.saving = true;
  try {
    const payload = {
      expense_category_id: Number(expenseForm.expense_category_id),
      expense_date: expenseForm.expense_date,
      amount: Number(expenseForm.amount),
      payment_source: expenseForm.payment_source,
      description: expenseForm.description.trim() || null,
    };

    if (editingExpenseId.value) {
      await http.put(`/expenses/${editingExpenseId.value}`, payload);
      toast.success('Pengeluaran berhasil diperbarui.');
    } else {
      await http.post('/expenses', payload);
      toast.success('Pengeluaran berhasil dicatat.');
    }
    showExpenseDrawer.value = false;
    await Promise.all([loadExpenses(pagination.current_page), loadCategories()]);
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    expenseForm.error = String(firstErr || err.response?.data?.message || 'Gagal menyimpan pengeluaran.');
    toast.error(expenseForm.error);
  } finally {
    expenseForm.saving = false;
  }
}

function editCategory(cat: any) {
  editingCatId.value = cat.id;
  Object.assign(catForm, {
    name: cat.name,
    description: cat.description ?? '',
    is_active: Boolean(cat.is_active),
    error: '',
  });
}

function cancelEditCategory() {
  editingCatId.value = null;
  Object.assign(catForm, { name: '', description: '', is_active: true, error: '' });
}

async function submitCategory() {
  catForm.error = '';
  catForm.saving = true;
  try {
    const payload = {
      name: catForm.name.trim(),
      description: catForm.description.trim() || null,
      is_active: catForm.is_active,
    };
    if (editingCatId.value) {
      await http.put(`/expense-categories/${editingCatId.value}`, payload);
      toast.success('Kategori pengeluaran diperbarui.');
    } else {
      await http.post('/expense-categories', payload);
      toast.success('Kategori pengeluaran ditambahkan.');
    }
    cancelEditCategory();
    await loadCategories();
  } catch (err: any) {
    catForm.error = err.response?.data?.message || 'Gagal menyimpan kategori.';
    toast.error(catForm.error);
  } finally {
    catForm.saving = false;
  }
}

async function confirmDelete() {
  if (!deleteTarget.value) return;
  deleting.value = true;
  try {
    if (deleteTarget.value.kind === 'expense') {
      await http.delete(`/expenses/${deleteTarget.value.item.id}`);
      toast.success('Pengeluaran dihapus.');
      await Promise.all([loadExpenses(pagination.current_page), loadCategories()]);
    } else {
      await http.delete(`/expense-categories/${deleteTarget.value.item.id}`);
      toast.success('Kategori pengeluaran dihapus.');
      await loadCategories();
    }
    deleteTarget.value = null;
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus data.');
  } finally {
    deleting.value = false;
  }
}

onMounted(async () => {
  await Promise.all([loadCategories(), loadExpenses(1), checkActiveShift()]);
});
</script>

<template>
  <div class="space-y-5">
    <!-- Tabs & Primary CTA -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex items-center p-1 rounded-xl bg-slate-200/70">
        <button
          type="button"
          @click="tab = 'expenses'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="tab === 'expenses' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <Receipt class="w-3.5 h-3.5" /> Daftar Pengeluaran
        </button>
        <button
          type="button"
          @click="tab = 'categories'"
          class="px-4 py-2 rounded-lg text-xs font-semibold transition-all cursor-pointer inline-flex items-center gap-1.5"
          :class="tab === 'categories' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
        >
          <FolderKanban class="w-3.5 h-3.5" /> Kategori ({{ categories.length }})
        </button>
      </div>

      <AppButton v-if="tab === 'expenses'" variant="primary" size="md" @click="openCreateExpense">
        <Plus class="w-4 h-4" /> Catat Pengeluaran
      </AppButton>
    </div>

    <!-- TAB 1: DAFTAR PENGELUARAN -->
    <template v-if="tab === 'expenses'">
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        <KpiCard
          label="Total Pengeluaran (Filter Aktif)"
          :value="formatIDR(totalAmount)"
          :subtext="`${pagination.total} catatan pengeluaran`"
          :icon="WalletCards"
          tone="red"
        />
        <KpiCard
          label="Kategori Aktif"
          :value="`${categories.filter((c) => c.is_active).length} Kategori`"
          subtext="Kelompok biaya operasional toko"
          :icon="FolderKanban"
          tone="indigo"
        />
        <KpiCard
          label="Status Laci Kasir"
          :value="hasOpenShift ? 'Shift Aktif' : 'Belum Dibuka'"
          :subtext="hasOpenShift ? 'Bisa memotong langsung dari laci kasir' : 'Buka shift dulu untuk sumber kas laci'"
          :icon="Receipt"
          :tone="hasOpenShift ? 'green' : 'amber'"
        />
      </div>

      <DataTableShell
        v-model:search="filters.search"
        search-placeholder="Cari no. referensi atau keterangan..."
        :loading="loading"
        :empty="expenses.length === 0"
        empty-title="Belum ada pengeluaran"
        empty-description="Catat biaya operasional seperti listrik, bahan habis pakai, atau transport."
        :page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @search="loadExpenses(1)"
        @page-change="loadExpenses"
      >
        <template #filters>
          <input v-model="filters.date_from" type="date" @change="loadExpenses(1)" class="field-input h-10 w-auto text-xs" />
          <input v-model="filters.date_to" type="date" @change="loadExpenses(1)" class="field-input h-10 w-auto text-xs" />
          <select v-model="filters.expense_category_id" @change="loadExpenses(1)" class="field-input h-10 w-auto text-xs">
            <option value="">Semua Kategori</option>
            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <select v-model="filters.payment_source" @change="loadExpenses(1)" class="field-input h-10 w-auto text-xs">
            <option value="">Semua Sumber Dana</option>
            <option value="cash_drawer">Kas Laci Kasir</option>
            <option value="bank">Transfer Bank</option>
            <option value="other">Lainnya</option>
          </select>
        </template>

        <template #actions>
          <AppButton variant="ghost" size="sm" @click="resetFilters">
            <RotateCcw class="w-3.5 h-3.5" /> Reset
          </AppButton>
        </template>

        <template #emptyAction>
          <AppButton variant="primary" size="md" @click="openCreateExpense">
            <Plus class="w-4 h-4" /> Catat Pengeluaran Pertama
          </AppButton>
        </template>

        <table class="w-full text-sm text-left">
          <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3.5 font-semibold">Tanggal & Ref</th>
              <th class="px-4 py-3.5 font-semibold">Kategori</th>
              <th class="px-4 py-3.5 font-semibold">Sumber Dana</th>
              <th class="px-4 py-3.5 font-semibold">Keterangan</th>
              <th class="px-4 py-3.5 font-semibold text-right">Nominal</th>
              <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="exp in expenses" :key="exp.id" class="hover:bg-slate-50/80">
              <td class="px-4 py-3 whitespace-nowrap">
                <p class="font-mono font-bold text-slate-900">{{ exp.reference_number }}</p>
                <p class="text-xs text-slate-500 pos-num">{{ exp.expense_date }}</p>
              </td>
              <td class="px-4 py-3 font-semibold text-slate-800">{{ exp.category?.name || '—' }}</td>
              <td class="px-4 py-3 whitespace-nowrap">
                <span
                  class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold border"
                  :class="sourceLabel(exp.payment_source).cls"
                >
                  {{ sourceLabel(exp.payment_source).text }}
                </span>
                <p v-if="exp.cash_session" class="text-[11px] text-slate-400 font-mono mt-0.5">
                  Shift: {{ exp.cash_session.session_number }}
                </p>
              </td>
              <td class="px-4 py-3 text-slate-600 max-w-xs">
                <p class="truncate">{{ exp.description || '—' }}</p>
                <p class="text-[11px] text-slate-400">Oleh: {{ exp.user?.name || '—' }}</p>
              </td>
              <td class="px-4 py-3 text-right font-bold text-red-600 whitespace-nowrap pos-num">
                {{ formatIDR(exp.amount) }}
              </td>
              <td class="px-4 py-3 text-right whitespace-nowrap">
                <div class="inline-flex gap-1">
                  <button
                    type="button"
                    @click="openEditExpense(exp)"
                    class="p-2 rounded-lg text-slate-500 hover:bg-indigo-50 hover:text-indigo-600 cursor-pointer"
                    title="Edit"
                  >
                    <Pencil class="w-4 h-4" />
                  </button>
                  <button
                    type="button"
                    @click="deleteTarget = { kind: 'expense', item: exp }"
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
    </template>

    <!-- TAB 2: KATEGORI PENGELUARAN -->
    <template v-else>
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        <form @submit.prevent="submitCategory" class="lg:col-span-4 card-surface p-5 space-y-4">
          <h3 class="text-sm font-bold text-slate-900">
            {{ editingCatId ? 'Edit Kategori' : 'Tambah Kategori Baru' }}
          </h3>
          <div v-if="catForm.error" class="p-2.5 rounded-xl bg-red-50 text-red-700 text-xs font-medium">{{ catForm.error }}</div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Kategori *</label>
            <input v-model="catForm.name" required placeholder="Mis. Listrik & Air" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Deskripsi</label>
            <textarea v-model="catForm.description" rows="2" class="field-input" />
          </div>
          <label class="flex items-center justify-between px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
            <span class="text-xs font-semibold text-slate-700">Kategori Aktif</span>
            <input v-model="catForm.is_active" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
          </label>
          <div class="flex gap-2">
            <AppButton type="submit" variant="primary" size="md" block :loading="catForm.saving">
              {{ editingCatId ? 'Perbarui' : 'Simpan Kategori' }}
            </AppButton>
            <AppButton v-if="editingCatId" variant="secondary" size="md" @click="cancelEditCategory">
              Batal
            </AppButton>
          </div>
        </form>

        <div class="lg:col-span-8 card-surface divide-y divide-slate-100 overflow-hidden">
          <div v-if="!categories.length" class="p-10 text-center text-xs text-slate-400">Belum ada kategori pengeluaran.</div>
          <div v-for="cat in categories" :key="cat.id" class="p-4 flex items-center justify-between gap-3 hover:bg-slate-50/60">
            <div>
              <div class="flex items-center gap-2">
                <p class="font-bold text-sm text-slate-900">{{ cat.name }}</p>
                <StatusBadge :status="cat.is_active ? 'active' : 'inactive'" />
              </div>
              <p class="text-xs text-slate-500 mt-1 pos-num">{{ cat.description || '—' }} • {{ cat.expenses_count ?? 0 }} catatan</p>
            </div>
            <div class="flex items-center gap-1">
              <button type="button" @click="editCategory(cat)" class="p-2 text-slate-500 hover:bg-indigo-50 hover:text-indigo-600 rounded-lg cursor-pointer">
                <Pencil class="w-4 h-4" />
              </button>
              <button type="button" @click="deleteTarget = { kind: 'category', item: cat }" class="p-2 text-slate-400 hover:bg-red-50 hover:text-red-600 rounded-lg cursor-pointer">
                <Trash2 class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>
      </div>
    </template>

    <!-- SLIDE-OVER TAMBAH / EDIT PENGELUARAN -->
    <SlideOverDrawer
      :show="showExpenseDrawer"
      :title="editingExpenseId ? 'Edit Pengeluaran' : 'Catat Pengeluaran Baru'"
      subtitle="Pengeluaran dari laci kasir otomatis memotong estimasi kas shift aktif"
      width="md"
      @close="showExpenseDrawer = false"
    >
      <div v-if="expenseForm.error" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ expenseForm.error }}
      </div>
      <form id="expense-drawer-form" @submit.prevent="submitExpense" class="space-y-4">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kategori *</label>
          <select v-model="expenseForm.expense_category_id" required class="field-input">
            <option value="">-- Pilih Kategori --</option>
            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Tanggal *</label>
            <input v-model="expenseForm.expense_date" type="date" required class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nominal (Rp) *</label>
            <input v-model.number="expenseForm.amount" type="number" min="1" step="100" required class="field-input font-bold pos-num" />
          </div>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Sumber Pembayaran *</label>
          <select v-model="expenseForm.payment_source" class="field-input">
            <option value="cash_drawer">Kas Laci Kasir (Otomatis potong kas shift)</option>
            <option value="bank">Transfer Bank</option>
            <option value="other">Lainnya</option>
          </select>
        </div>

        <div
          v-if="expenseForm.payment_source === 'cash_drawer' && !hasOpenShift"
          class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs space-y-1"
        >
          <p class="font-bold">Shift kasir belum dibuka!</p>
          <p>
            Untuk pengeluaran dari Kas Laci Kasir, buka shift terlebih dahulu di halaman
            <RouterLink to="/cash-sessions" class="underline font-bold text-indigo-700">Shift Kasir</RouterLink>.
          </p>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Keterangan</label>
          <textarea v-model="expenseForm.description" rows="3" placeholder="Detail keperluan pengeluaran..." class="field-input" />
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showExpenseDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="expense-drawer-form" variant="primary" :loading="expenseForm.saving">
            {{ editingExpenseId ? 'Simpan Perubahan' : 'Simpan Pengeluaran' }}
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
              <h3 class="text-base font-bold text-slate-900">
                {{ deleteTarget.kind === 'expense' ? 'Hapus Pengeluaran?' : 'Hapus Kategori?' }}
              </h3>
              <p class="text-xs text-slate-500 mt-1">
                Data <strong class="text-slate-800">{{ deleteTarget.kind === 'expense' ? deleteTarget.item.reference_number : deleteTarget.item.name }}</strong> akan dihapus.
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
