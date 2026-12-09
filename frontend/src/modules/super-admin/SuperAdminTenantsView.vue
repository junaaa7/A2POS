<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { Plus, Ban, CheckCircle2, X, Building2 } from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import AppButton from '../../components/ui/AppButton.vue';

const toast = useToast();
const loading = ref(true);
const tenants = ref<any[]>([]);
const plans = ref<any[]>([]);
const search = ref('');
const statusFilter = ref('');
const showModal = ref(false);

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
              <button
                type="button"
                @click="toggleTenantStatus(t)"
                class="px-3 py-1.5 rounded-xl border text-xs font-semibold inline-flex items-center gap-1 transition-colors"
                :class="
                  t.status === 'suspended'
                    ? 'border-green-200 bg-green-50 text-green-700 hover:bg-green-100'
                    : 'border-red-200 bg-red-50 text-red-700 hover:bg-red-100'
                "
              >
                <CheckCircle2 v-if="t.status === 'suspended'" class="w-3.5 h-3.5" />
                <Ban v-else class="w-3.5 h-3.5" />
                <span>{{ t.status === 'suspended' ? 'Aktifkan' : 'Suspend' }}</span>
              </button>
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
              <input v-model="form.phone" class="field-input" />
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
  </div>
</template>
