<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { sanitizePhoneEvent, sanitizePhonePasteEvent } from '../../utils/phone';
import {
  Plus,
  Pencil,
  Trash2,
  Copy,
  Phone,
  Mail,
  MapPin,
  Receipt,
  Wrench,
  AlertTriangle,
  Eye,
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

const isServiceEnabled = computed(() => Boolean(auth.user?.settings?.modules?.service_business));

const customers = ref<any[]>([]);
const loading = ref(false);
const search = ref('');
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);

// CRUD Drawer
const showFormDrawer = ref(false);
const editingCustomer = ref<any | null>(null);
const saving = ref(false);
const formError = ref('');
const form = reactive({
  name: '',
  phone: '',
  email: '',
  address: '',
  notes: '',
});

// Detail Drawer (Riwayat Belanja & Layanan Jasa)
const detailCustomer = ref<any | null>(null);
const detailLoading = ref(false);
const detailTransactions = ref<any[]>([]);
const detailServiceHistory = ref<any[]>([]);

// Delete Modal
const deleteTarget = ref<any | null>(null);
const deleting = ref(false);

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

const formatDate = (val?: string | null) => {
  if (!val) return '—';
  return new Date(val).toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

function initials(name?: string): string {
  const parts = (name || 'P').trim().split(/\s+/);
  return ((parts[0]?.[0] || '') + (parts[1]?.[0] || '')).toUpperCase() || 'P';
}

async function loadCustomers(targetPage = 1) {
  loading.value = true;
  try {
    const { data } = await http.get('/customers', {
      params: { page: targetPage, search: search.value || undefined },
    });
    customers.value = data.data ?? [];
    page.value = data.current_page ?? 1;
    lastPage.value = data.last_page ?? 1;
    total.value = data.total ?? customers.value.length;
  } catch {
    toast.error('Gagal memuat daftar pelanggan.');
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  editingCustomer.value = null;
  formError.value = '';
  Object.assign(form, { name: '', phone: '', email: '', address: '', notes: '' });
  showFormDrawer.value = true;
}

function openEdit(c: any) {
  editingCustomer.value = c;
  formError.value = '';
  Object.assign(form, {
    name: c.name || '',
    phone: c.phone || '',
    email: c.email || '',
    address: c.address || '',
    notes: c.notes || '',
  });
  showFormDrawer.value = true;
}

async function saveCustomer() {
  saving.value = true;
  formError.value = '';
  try {
    const payload = {
      name: form.name,
      phone: form.phone || null,
      email: form.email || null,
      address: form.address || null,
      notes: form.notes || null,
    };
    if (editingCustomer.value) {
      await http.put(`/customers/${editingCustomer.value.id}`, payload);
      toast.success('Data pelanggan diperbarui.');
    } else {
      await http.post('/customers', payload);
      toast.success('Pelanggan baru ditambahkan.');
    }
    showFormDrawer.value = false;
    sync.markCatalogDirty(true);
    await loadCustomers(page.value);
  } catch (err: any) {
    formError.value = err.response?.data?.message || 'Gagal menyimpan pelanggan.';
    toast.error(formError.value);
  } finally {
    saving.value = false;
  }
}

async function openDetail(c: any) {
  detailCustomer.value = c;
  detailTransactions.value = [];
  detailServiceHistory.value = [];
  detailLoading.value = true;
  try {
    const reqs: Promise<any>[] = [
      http.get('/transactions', { params: { customer_id: c.id, per_page: 20 } }).catch(() => ({ data: { data: [] } })),
    ];
    if (isServiceEnabled.value) {
      reqs.push(
        http.get(`/modules/service/customers/${c.id}/history`).catch(() => ({ data: { data: [] } }))
      );
    }
    const [trxRes, svcRes] = await Promise.all(reqs);
    detailTransactions.value = trxRes.data.data ?? [];
    detailServiceHistory.value = svcRes?.data?.data ?? [];
  } finally {
    detailLoading.value = false;
  }
}

async function copyPhone(phone: string) {
  try {
    await navigator.clipboard.writeText(phone);
    toast.success(`Nomor ${phone} disalin.`);
  } catch {
    toast.info(phone);
  }
}

async function confirmDelete() {
  if (!deleteTarget.value) return;
  deleting.value = true;
  try {
    await http.delete(`/customers/${deleteTarget.value.id}`);
    toast.success(`Pelanggan "${deleteTarget.value.name}" dihapus.`);
    deleteTarget.value = null;
    await loadCustomers(page.value);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus pelanggan.');
  } finally {
    deleting.value = false;
  }
}

onMounted(() => loadCustomers(1));
</script>

<template>
  <div class="space-y-5">
    <DataTableShell
      v-model:search="search"
      search-placeholder="Cari nama atau nomor HP pelanggan..."
      :loading="loading"
      :empty="customers.length === 0"
      empty-title="Belum ada pelanggan"
      empty-description="Simpan data pelanggan tetap untuk melacak riwayat belanja dan layanan."
      :page="page"
      :last-page="lastPage"
      :total="total"
      @search="loadCustomers(1)"
      @page-change="loadCustomers"
    >
      <template #actions>
        <AppButton variant="primary" size="md" @click="openCreate">
          <Plus class="w-4 h-4" /> Tambah Pelanggan
        </AppButton>
      </template>

      <template #emptyAction>
        <AppButton variant="primary" size="md" @click="openCreate">
          <Plus class="w-4 h-4" /> Tambah Pelanggan Pertama
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">Pelanggan</th>
            <th class="px-4 py-3.5 font-semibold">Kontak</th>
            <th class="px-4 py-3.5 font-semibold">Alamat</th>
            <th class="px-4 py-3.5 font-semibold text-right">Transaksi</th>
            <th class="px-4 py-3.5 font-semibold text-right">Total Belanja</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr
            v-for="c in customers"
            :key="c.id"
            @click="openDetail(c)"
            class="hover:bg-slate-50/80 transition-colors cursor-pointer"
          >
            <td class="px-4 py-3">
              <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-full bg-indigo-50 text-indigo-700 font-bold text-xs flex items-center justify-center shrink-0">
                  {{ initials(c.name) }}
                </div>
                <div>
                  <p class="font-semibold text-slate-900">{{ c.name }}</p>
                  <p v-if="c.email" class="text-xs text-slate-500">{{ c.email }}</p>
                </div>
              </div>
            </td>
            <td class="px-4 py-3 whitespace-nowrap" @click.stop>
              <div v-if="c.phone" class="inline-flex items-center gap-1.5 text-slate-700 pos-num">
                <span>{{ c.phone }}</span>
                <button
                  type="button"
                  @click="copyPhone(c.phone)"
                  class="p-1 rounded-md text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors cursor-pointer"
                  title="Salin nomor HP"
                >
                  <Copy class="w-3.5 h-3.5" />
                </button>
              </div>
              <span v-else class="text-slate-400">—</span>
            </td>
            <td class="px-4 py-3 text-slate-500 max-w-[220px] truncate">{{ c.address || '—' }}</td>
            <td class="px-4 py-3 text-right font-semibold text-slate-700 pos-num">
              {{ c.total_transactions ?? 0 }}x
            </td>
            <td class="px-4 py-3 text-right font-bold text-slate-900 pos-num whitespace-nowrap">
              {{ formatIDR(c.total_spent) }}
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap" @click.stop>
              <div class="inline-flex items-center gap-1">
                <button
                  type="button"
                  @click="openDetail(c)"
                  class="p-2 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-indigo-600 cursor-pointer"
                  title="Lihat Riwayat"
                >
                  <Eye class="w-4 h-4" />
                </button>
                <button
                  type="button"
                  @click="openEdit(c)"
                  class="p-2 rounded-lg text-slate-500 hover:bg-slate-100 hover:text-indigo-600 cursor-pointer"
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

    <!-- Slide-Over Detail Pelanggan + Riwayat -->
    <SlideOverDrawer
      :show="Boolean(detailCustomer)"
      :title="detailCustomer?.name || 'Detail Pelanggan'"
      subtitle="Profil pelanggan dan riwayat transaksi di toko Anda"
      width="lg"
      @close="detailCustomer = null"
    >
      <div v-if="detailCustomer" class="space-y-5">
        <!-- Profile & Stats -->
        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200/80 space-y-3">
          <div class="grid grid-cols-2 gap-3">
            <div class="p-3 rounded-xl bg-white border border-slate-200/70">
              <p class="text-[11px] font-medium text-slate-500">Total Transaksi</p>
              <p class="text-lg font-bold text-slate-900 pos-num mt-0.5">{{ detailCustomer.total_transactions ?? 0 }}x</p>
            </div>
            <div class="p-3 rounded-xl bg-white border border-slate-200/70">
              <p class="text-[11px] font-medium text-slate-500">Total Belanja</p>
              <p class="text-lg font-bold text-indigo-600 pos-num mt-0.5">{{ formatIDR(detailCustomer.total_spent) }}</p>
            </div>
          </div>

          <div class="space-y-1.5 text-xs text-slate-600 pt-1">
            <p v-if="detailCustomer.phone" class="flex items-center gap-2">
              <Phone class="w-3.5 h-3.5 text-slate-400" /> {{ detailCustomer.phone }}
            </p>
            <p v-if="detailCustomer.email" class="flex items-center gap-2">
              <Mail class="w-3.5 h-3.5 text-slate-400" /> {{ detailCustomer.email }}
            </p>
            <p v-if="detailCustomer.address" class="flex items-start gap-2">
              <MapPin class="w-3.5 h-3.5 text-slate-400 mt-0.5 shrink-0" /> {{ detailCustomer.address }}
            </p>
            <p v-if="detailCustomer.notes" class="text-slate-500 italic pt-1">"{{ detailCustomer.notes }}"</p>
          </div>
        </div>

        <!-- Riwayat Belanja -->
        <div class="space-y-2.5">
          <div class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-500">
            <Receipt class="w-3.5 h-3.5 text-indigo-600" /> Riwayat Belanja ({{ detailTransactions.length }})
          </div>
          <div v-if="detailLoading" class="space-y-2 animate-pulse">
            <div v-for="n in 3" :key="n" class="h-14 rounded-xl bg-slate-100" />
          </div>
          <div v-else-if="detailTransactions.length === 0" class="p-5 rounded-xl border border-dashed border-slate-200 text-center text-xs text-slate-400">
            Belum ada riwayat transaksi untuk pelanggan ini.
          </div>
          <div v-else class="divide-y divide-slate-100 rounded-xl border border-slate-200/80 overflow-hidden">
            <div v-for="trx in detailTransactions" :key="trx.id" class="p-3 bg-white flex items-center justify-between gap-3">
              <div>
                <p class="text-xs font-bold text-slate-900 font-mono">{{ trx.invoice_number }}</p>
                <p class="text-[11px] text-slate-500 mt-0.5">{{ formatDate(trx.created_at) }}</p>
              </div>
              <div class="text-right">
                <p class="text-xs font-bold text-slate-900 pos-num">{{ formatIDR(trx.grand_total) }}</p>
                <div class="mt-1"><StatusBadge :status="trx.status" /></div>
              </div>
            </div>
          </div>
        </div>

        <!-- Riwayat Layanan Jasa (Hanya jika modul Jasa aktif) -->
        <div v-if="isServiceEnabled" class="space-y-2.5">
          <div class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-500">
            <Wrench class="w-3.5 h-3.5 text-amber-600" /> Riwayat Layanan Jasa ({{ detailServiceHistory.length }})
          </div>
          <div v-if="detailServiceHistory.length === 0" class="p-4 rounded-xl border border-dashed border-slate-200 text-center text-xs text-slate-400">
            Belum ada riwayat pengerjaan jasa.
          </div>
          <div v-else class="divide-y divide-slate-100 rounded-xl border border-slate-200/80 overflow-hidden">
            <div v-for="svc in detailServiceHistory" :key="svc.id" class="p-3 bg-white flex items-center justify-between gap-3">
              <div>
                <p class="text-xs font-semibold text-slate-900">{{ svc.service_name }}</p>
                <p class="text-[11px] text-slate-500 mt-0.5">
                  Staf: {{ svc.assigned_user?.name || 'Belum ditugaskan' }} • {{ formatDate(svc.created_at) }}
                </p>
              </div>
              <div class="text-right">
                <p class="text-xs font-bold text-slate-900 pos-num">{{ formatIDR(svc.service_price) }}</p>
                <div class="mt-1"><StatusBadge :status="svc.status" /></div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="detailCustomer = null">Tutup</AppButton>
          <AppButton variant="primary" @click="openEdit(detailCustomer); detailCustomer = null">
            <Pencil class="w-3.5 h-3.5" /> Edit Profil
          </AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Slide-Over Form Tambah / Edit Pelanggan -->
    <SlideOverDrawer
      :show="showFormDrawer"
      :title="editingCustomer ? 'Edit Pelanggan' : 'Tambah Pelanggan Baru'"
      subtitle="Data pelanggan langsung tersedia di layar kasir POS"
      width="md"
      @close="showFormDrawer = false"
    >
      <div v-if="formError" class="mb-4 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
        {{ formError }}
      </div>
      <form id="customer-form" @submit.prevent="saveCustomer" class="space-y-4">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Lengkap *</label>
          <input v-model="form.name" required placeholder="Contoh: Ibu Siti Rahma" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nomor HP / WhatsApp</label>
          <input
            v-model="form.phone"
            type="tel"
            inputmode="numeric"
            maxlength="13"
            pattern="[0-9]*"
            placeholder="081234567890"
            class="field-input pos-num"
            @input="form.phone = sanitizePhoneEvent($event, 13)"
            @paste="form.phone = sanitizePhonePasteEvent($event, 13)"
          />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Email</label>
          <input v-model="form.email" type="email" placeholder="nama@email.com" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alamat</label>
          <textarea v-model="form.address" rows="2" placeholder="Alamat pengiriman atau domisili..." class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan</label>
          <textarea v-model="form.notes" rows="2" placeholder="Preferensi pelanggan, member, dll..." class="field-input" />
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showFormDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="customer-form" variant="primary" :loading="saving">
            {{ editingCustomer ? 'Simpan Perubahan' : 'Simpan Pelanggan' }}
          </AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Delete Modal -->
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
              <h3 class="text-base font-bold text-slate-900">Hapus Pelanggan?</h3>
              <p class="text-xs text-slate-500 mt-1">
                Data <strong class="text-slate-800">{{ deleteTarget.name }}</strong> akan dihapus dari daftar aktif.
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
