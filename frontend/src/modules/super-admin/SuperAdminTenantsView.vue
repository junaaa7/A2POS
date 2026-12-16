<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Plus, Ban, CheckCircle2, X, Building2, Trash2, AlertTriangle } from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import AppButton from '../../components/ui/AppButton.vue';
import { sanitizePhoneEvent, sanitizePhonePasteEvent } from '../../utils/phone';

const toast = useToast();
const loading = ref(true);
const tenants = ref<any[]>([]);
const plans = ref<any[]>([]);
const search = ref('');
const statusFilter = ref('');
const showModal = ref(false);

// Hard Delete 2-Layer Confirmation Modal
const deleteTarget = ref<any | null>(null);
const confirmCode = ref('');
const deleting = ref(false);
const deleteError = ref('');

const isConfirmCodeMatched = computed(
  () => Boolean(deleteTarget.value && confirmCode.value.trim() === deleteTarget.value.code)
);

const form = reactive({
  name: '',
  code: '',
  business_type: 'retail',
  phone: '',
  address: '',
  owner_name: '',
  owner_email: '',
  owner_password: '',
  plan_id: '' as string | number,
  auto_activate_license: true,
  saving: false,
  error: '',
});

async function loadData() {
  loading.value = true;
  try {
    const [tRes, pRes] = await Promise.all([
      http.get('/super-admin/tenants', {
        params: { search: search.value || undefined, status: statusFilter.value || undefined, per_page: 50 },
      }),
      http.get('/super-admin/plans'),
    ]);
    tenants.value = tRes.data.data ?? [];
    plans.value = pRes.data.data ?? [];
  } finally {
    loading.value = false;
  }
}

async function submitCreate() {
  form.error = '';
  form.saving = true;
  try {
    const { data } = await http.post('/super-admin/tenants', {
      name: form.name.trim(),
      code: form.code.trim() || undefined,
      business_type: form.business_type,
      phone: form.phone.trim() || null,
      address: form.address.trim() || null,
      owner_name: form.owner_name.trim(),
      owner_email: form.owner_email.trim(),
      owner_password: form.owner_password,
      plan_id: form.plan_id ? Number(form.plan_id) : null,
      auto_activate_license: form.auto_activate_license,
    });
    showModal.value = false;
    const keyMsg = data.data?.license?.license_key ? ` | Key: ${data.data.license.license_key}` : '';
    toast.success(`Customer "${form.name}" berhasil dibuat.${keyMsg}`);
    Object.assign(form, {
      name: '', code: '', business_type: 'retail', phone: '', address: '',
      owner_name: '', owner_email: '', owner_password: '', plan_id: '', auto_activate_license: true,
    });
    await loadData();
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const first = errors ? Object.values(errors).flat()[0] : null;
    form.error = String(first || err.response?.data?.message || 'Gagal menambah customer.');
  } finally {
    form.saving = false;
  }
}

async function toggleTenantStatus(tenant: any) {
  const nextStatus = tenant.status === 'suspended' ? 'active' : 'suspended';
  try {
    await http.patch(`/super-admin/tenants/${tenant.id}/status`, { status: nextStatus });
    toast.success(`Status customer "${tenant.name}" diubah menjadi ${nextStatus}.`);
    await loadData();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengubah status customer.');
  }
}

function openDeleteModal(tenant: any) {
  if (tenant.status !== 'suspended') return;
  deleteTarget.value = tenant;
  confirmCode.value = '';
  deleteError.value = '';
}

function closeDeleteModal() {
  if (deleting.value) return;
  deleteTarget.value = null;
  confirmCode.value = '';
  deleteError.value = '';
}

async function confirmHardDelete() {
  if (!deleteTarget.value || !isConfirmCodeMatched.value || deleting.value) return;
  deleting.value = true;
  deleteError.value = '';
  try {
    const target = deleteTarget.value;
    const { data } = await http.delete(`/super-admin/tenants/${target.id}`, {
      data: { confirm_code: confirmCode.value.trim() },
    });
    deleteTarget.value = null;
    confirmCode.value = '';
    toast.success(data.message || `Customer "${target.name}" berhasil dihapus permanen.`);
    await loadData();
  } catch (err: any) {
    deleteError.value = err.response?.data?.message || 'Gagal menghapus customer secara permanen.';
    toast.error(deleteError.value);
  } finally {
    deleting.value = false;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-5">
    <DataTableShell
      v-model:search="search"
      search-placeholder="Cari nama, kode, atau email owner..."
      :loading="loading"
      :empty="tenants.length === 0"
      empty-title="Belum ada customer terdaftar"
      empty-description="Tambahkan tenant / customer baru beserta akun owner dan lisensi awal."
      @search="loadData"
    >
      <template #filters>
        <select v-model="statusFilter" @change="loadData" class="field-input h-10 w-auto min-w-[140px]">
          <option value="">Semua Status</option>
          <option value="active">Aktif</option>
          <option value="expired">Expired</option>
          <option value="suspended">Suspended</option>
        </select>
        <AppButton variant="secondary" size="md" @click="loadData">Terapkan</AppButton>
      </template>

      <template #actions>
        <AppButton variant="primary" size="md" @click="showModal = true">
          <Plus class="w-4 h-4" /> Tambah Customer Baru
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-100">
          <tr>
            <th class="px-5 py-3">Customer / Tenant</th>
            <th class="px-4 py-3">Jenis Usaha</th>
            <th class="px-4 py-3">Cabang & User</th>
            <th class="px-4 py-3">Lisensi Terbaru</th>
            <th class="px-4 py-3 text-center">Status Akun</th>
            <th class="px-5 py-3 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="t in tenants" :key="t.id" class="hover:bg-slate-50/70 transition-colors">
            <td class="px-5 py-3.5">
              <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                  <Building2 class="w-4 h-4" />
                </div>
                <div>
                  <p class="font-semibold text-slate-900">
                    {{ t.name }} <span class="text-xs font-mono text-slate-400">({{ t.code }})</span>
                  </p>
                  <p class="text-xs text-slate-500">{{ t.owner_email }}</p>
                </div>
              </div>
            </td>
            <td class="px-4 py-3.5 uppercase text-xs font-semibold text-slate-600">{{ t.business_type }}</td>
            <td class="px-4 py-3.5 text-xs text-slate-600 whitespace-nowrap pos-num">
              {{ t.branches_count }} cabang • {{ t.users_count }} user
            </td>
            <td class="px-4 py-3.5 text-xs">
              <template v-if="t.latest_license">
                <p class="font-semibold text-slate-800">{{ t.latest_license.plan_name }} ({{ t.latest_license.status }})</p>
                <p class="font-mono text-[11px] text-slate-400">{{ t.latest_license.license_key }}</p>
              </template>
              <span v-else class="text-slate-400">Belum ada lisensi</span>
            </td>
            <td class="px-4 py-3.5 text-center">
              <StatusBadge :status="t.status" />
            </td>
            <td class="px-5 py-3.5 text-right whitespace-nowrap">
              <div class="inline-flex items-center justify-end gap-2">
                <button
                  type="button"
                  @click="toggleTenantStatus(t)"
                  class="px-3 py-1.5 rounded-xl border text-xs font-semibold inline-flex items-center gap-1 transition-colors cursor-pointer"
                  :class="
                    t.status === 'suspended'
                      ? 'border-green-200 bg-green-50 text-green-700 hover:bg-green-100'
                      : 'border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100'
                  "
                >
                  <CheckCircle2 v-if="t.status === 'suspended'" class="w-3.5 h-3.5" />
                  <Ban v-else class="w-3.5 h-3.5" />
                  <span>{{ t.status === 'suspended' ? 'Aktifkan' : 'Suspend' }}</span>
                </button>

                <button
                  type="button"
                  :disabled="t.status !== 'suspended'"
                  :title="
                    t.status === 'suspended'
                      ? 'Hapus permanen customer beserta seluruh data'
                      : 'Tangguhkan (Suspend) customer terlebih dahulu untuk mengaktifkan hapus permanen'
                  "
                  @click="openDeleteModal(t)"
                  class="px-3 py-1.5 rounded-xl border border-red-200 text-red-600 text-xs font-semibold inline-flex items-center gap-1 transition-colors"
                  :class="
                    t.status === 'suspended'
                      ? 'bg-white hover:bg-red-50 cursor-pointer'
                      : 'bg-slate-50 opacity-40 cursor-not-allowed'
                  "
                >
                  <Trash2 class="w-3.5 h-3.5" />
                  <span>Hapus</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- Modal Tambah Customer -->
    <div v-if="showModal" @click.self="showModal = false" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
      <form @submit.prevent="submitCreate" class="bg-white rounded-2xl max-w-xl w-full border border-slate-200 shadow-2xl overflow-hidden flex flex-col max-h-[92vh]">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
          <h3 class="text-base font-bold text-slate-900">Tambah Customer / Tenant Baru</h3>
          <button type="button" @click="showModal = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100"><X class="w-5 h-5" /></button>
        </div>

        <div class="p-5 overflow-y-auto space-y-3.5">
          <div v-if="form.error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs">{{ form.error }}</div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div class="sm:col-span-2">
              <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Usaha / Toko *</label>
              <input v-model="form.name" required class="field-input" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">Kode Tenant (Opsional)</label>
              <input v-model="form.code" placeholder="Otomatis jika kosong" class="field-input uppercase" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">Jenis Usaha *</label>
              <select v-model="form.business_type" class="field-input">
                <option value="retail">Retail</option>
                <option value="fashion">Fashion</option>
                <option value="cafe_restaurant">Cafe & Restoran</option>
                <option value="grocery">Grocery / Minimarket</option>
                <option value="service">Usaha Jasa</option>
                <option value="general">Umum</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Owner *</label>
              <input v-model="form.owner_name" required class="field-input" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">Email Owner *</label>
              <input v-model="form.owner_email" type="email" required class="field-input" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">Password Awal Owner *</label>
              <input v-model="form.owner_password" type="password" minlength="8" required class="field-input" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1">No. Telepon</label>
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
            <div class="sm:col-span-2">
              <label class="block text-xs font-semibold text-slate-700 mb-1">Paket Lisensi Awal (Opsional)</label>
              <select v-model="form.plan_id" class="field-input">
                <option value="">-- Tanpa Lisensi Awal --</option>
                <option v-for="p in plans" :key="p.id" :value="p.id">{{ p.name }} ({{ p.max_devices }} perangkat)</option>
              </select>
            </div>
            <label v-if="form.plan_id" class="sm:col-span-2 flex items-center gap-2 text-xs text-slate-700">
              <input v-model="form.auto_activate_license" type="checkbox" class="rounded text-indigo-600" />
              Langsung aktifkan status lisensi saat dibuat
            </label>
          </div>
        </div>

        <div class="px-5 py-3.5 border-t border-slate-100 bg-slate-50 flex justify-end gap-2">
          <AppButton variant="secondary" size="sm" @click="showModal = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" size="sm" :loading="form.saving">Buat Customer</AppButton>
        </div>
      </form>
    </div>

    <!-- Modal Konfirmasi Hapus Permanen Customer (Lapis Pengaman 2) -->
    <Teleport to="body">
      <div
        v-if="deleteTarget"
        @click.self="closeDeleteModal"
        class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <form
          @submit.prevent="confirmHardDelete"
          class="bg-white rounded-2xl max-w-lg w-full border border-red-200 shadow-2xl overflow-hidden"
        >
          <div class="px-5 py-4 bg-red-50/80 border-b border-red-200/80 flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <div class="w-10 h-10 rounded-xl bg-red-100 text-red-600 flex items-center justify-center shrink-0">
                <AlertTriangle class="w-5 h-5" />
              </div>
              <div>
                <h3 class="text-base font-bold text-red-900">Hapus Permanen Customer</h3>
                <p class="text-xs text-red-700/90">Konfirmasi lapis kedua diperlukan</p>
              </div>
            </div>
            <button
              type="button"
              :disabled="deleting"
              @click="closeDeleteModal"
              class="p-1.5 rounded-xl text-red-400 hover:bg-red-100 hover:text-red-700 cursor-pointer disabled:opacity-40"
            >
              <X class="w-5 h-5" />
            </button>
          </div>

          <div class="p-5 space-y-4">
            <div v-if="deleteError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
              {{ deleteError }}
            </div>

            <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-xs text-red-900 leading-relaxed space-y-1.5">
              <p class="font-bold text-red-700">PERINGATAN: Aksi ini TIDAK DAPAT DIBATALKAN!</p>
              <p>
                Menghapus customer akan menghapus secara permanen: <strong>profil toko, seluruh cabang, seluruh akun karyawan, lisensi, produk, riwayat transaksi, laporan, serta file logo &amp; foto produk</strong> milik:
              </p>
              <p class="font-bold text-slate-900 pt-1">
                {{ deleteTarget.name }}
                <span class="font-normal text-slate-600">({{ deleteTarget.owner_email }})</span>
              </p>
            </div>

            <div class="space-y-1.5">
              <label class="block text-xs text-slate-700 leading-relaxed">
                Ketik kode toko
                <span class="inline-block mx-0.5 px-2 py-0.5 rounded-lg bg-slate-100 border border-slate-200 font-mono font-bold text-slate-900 select-all">
                  {{ deleteTarget.code }}
                </span>
                untuk mengonfirmasi penghapusan:
              </label>
              <input
                v-model="confirmCode"
                type="text"
                autocomplete="off"
                spellcheck="false"
                placeholder="Masukkan kode toko..."
                class="field-input font-mono font-semibold tracking-wide"
                :class="
                  confirmCode.length > 0 && !isConfirmCodeMatched
                    ? 'border-red-300 focus:border-red-500'
                    : isConfirmCodeMatched
                      ? 'border-green-400 focus:border-green-500'
                      : ''
                "
              />
              <p v-if="confirmCode.length > 0 && !isConfirmCodeMatched" class="text-[11px] font-medium text-red-600">
                Kode belum persis sama dengan <span class="font-mono font-bold">{{ deleteTarget.code }}</span> (perhatikan huruf kapital).
              </p>
              <p v-else-if="isConfirmCodeMatched" class="text-[11px] font-medium text-green-700">
                Kode cocok. Tombol hapus permanen kini aktif.
              </p>
            </div>
          </div>

          <div class="px-5 py-3.5 border-t border-slate-100 bg-slate-50 flex justify-end gap-2">
            <AppButton type="button" variant="secondary" size="sm" :disabled="deleting" @click="closeDeleteModal">
              Batal
            </AppButton>
            <button
              type="submit"
              :disabled="!isConfirmCodeMatched || deleting"
              class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 transition-all active:scale-[0.98] disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer shadow-xs"
            >
              <Trash2 class="w-3.5 h-3.5" />
              <span>{{ deleting ? 'Menghapus Permanen...' : 'Ya, Hapus Permanen' }}</span>
            </button>
          </div>
        </form>
      </div>
    </Teleport>
  </div>
</template>
