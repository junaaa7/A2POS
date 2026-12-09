<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { Layers, Rocket, Pencil } from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const toast = useToast();
const tab = ref<'plans' | 'versions'>('plans');
const plans = ref<any[]>([]);
const versions = ref<any[]>([]);

const editingPlanId = ref<number | null>(null);
const planForm = reactive({
  code: '',
  name: '',
  description: '',
  price: 0,
  duration_days: 30 as number | null,
  max_devices: 1,
  max_branches: 1,
  max_users: 3,
  offline_grace_days: 7,
  is_active: true,
  saving: false,
  error: '',
});

const editingVerId = ref<number | null>(null);
const verForm = reactive({
  version: '',
  channel: 'stable' as 'stable' | 'beta',
  min_supported_version: '',
  is_force_update: false,
  is_active: true,
  release_notes: '',
  download_url: '',
  saving: false,
  error: '',
});

const formatIDR = (val: string | number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(val) || 0);

async function loadAll() {
  const [pRes, vRes] = await Promise.all([
    http.get('/super-admin/plans'),
    http.get('/super-admin/versions'),
  ]);
  plans.value = pRes.data.data ?? [];
  versions.value = vRes.data.data ?? [];
}

function editPlan(p: any) {
  editingPlanId.value = p.id;
  Object.assign(planForm, {
    code: p.code, name: p.name, description: p.description ?? '', price: Number(p.price),
    duration_days: p.duration_days, max_devices: p.max_devices, max_branches: p.max_branches,
    max_users: p.max_users, offline_grace_days: p.offline_grace_days, is_active: Boolean(p.is_active), error: '',
  });
}

function resetPlanForm() {
  editingPlanId.value = null;
  Object.assign(planForm, {
    code: '', name: '', description: '', price: 0, duration_days: 30,
    max_devices: 1, max_branches: 1, max_users: 3, offline_grace_days: 7, is_active: true, error: '',
  });
}

async function submitPlan() {
  planForm.error = '';
  planForm.saving = true;
  try {
    const payload = {
      code: planForm.code.trim(),
      name: planForm.name.trim(),
      description: planForm.description.trim() || null,
      price: Number(planForm.price) || 0,
      duration_days: planForm.duration_days ? Number(planForm.duration_days) : null,
      max_devices: Number(planForm.max_devices),
      max_branches: Number(planForm.max_branches),
      max_users: Number(planForm.max_users),
      offline_grace_days: Number(planForm.offline_grace_days),
      is_active: planForm.is_active,
    };
    if (editingPlanId.value) {
      await http.put(`/super-admin/plans/${editingPlanId.value}`, payload);
      toast.success(`Paket "${payload.name}" diperbarui.`);
    } else {
      await http.post('/super-admin/plans', payload);
      toast.success(`Paket "${payload.name}" ditambahkan.`);
    }
    resetPlanForm();
    await loadAll();
  } catch (err: any) {
    planForm.error = err.response?.data?.message || 'Gagal menyimpan paket.';
  } finally {
    planForm.saving = false;
  }
}

function editVersion(v: any) {
  editingVerId.value = v.id;
  Object.assign(verForm, {
    version: v.version, channel: v.channel, min_supported_version: v.min_supported_version ?? '',
    is_force_update: Boolean(v.is_force_update), is_active: Boolean(v.is_active),
    release_notes: v.release_notes ?? '', download_url: v.download_url ?? '', error: '',
  });
}

function resetVerForm() {
  editingVerId.value = null;
  Object.assign(verForm, {
    version: '', channel: 'stable', min_supported_version: '',
    is_force_update: false, is_active: true, release_notes: '', download_url: '', error: '',
  });
}

async function submitVersion() {
  verForm.error = '';
  verForm.saving = true;
  try {
    const payload = {
      version: verForm.version.trim(),
      channel: verForm.channel,
      min_supported_version: verForm.min_supported_version.trim() || null,
      is_force_update: verForm.is_force_update,
      is_active: verForm.is_active,
      release_notes: verForm.release_notes.trim() || null,
      download_url: verForm.download_url.trim() || null,
    };
    if (editingVerId.value) {
      await http.put(`/super-admin/versions/${editingVerId.value}`, payload);
      toast.success(`Versi ${payload.version} diperbarui.`);
    } else {
      await http.post('/super-admin/versions', payload);
      toast.success(`Rilis versi ${payload.version} dipublikasikan.`);
    }
    resetVerForm();
    await loadAll();
  } catch (err: any) {
    verForm.error = err.response?.data?.message || 'Gagal menyimpan versi.';
  } finally {
    verForm.saving = false;
  }
}

onMounted(loadAll);
</script>

<template>
  <div class="space-y-5">
    <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1">
      <button
        type="button"
        @click="tab = 'plans'"
        :class="tab === 'plans' ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:text-slate-900'"
        class="px-4 py-2 rounded-lg text-xs font-semibold inline-flex items-center gap-1.5 transition-all"
      >
        <Layers class="w-4 h-4" /> Paket Lisensi
      </button>
      <button
        type="button"
        @click="tab = 'versions'"
        :class="tab === 'versions' ? 'bg-indigo-600 text-white shadow-xs' : 'text-slate-600 hover:text-slate-900'"
        class="px-4 py-2 rounded-lg text-xs font-semibold inline-flex items-center gap-1.5 transition-all"
      >
        <Rocket class="w-4 h-4" /> Versi & Update Aplikasi
      </button>
    </div>

    <!-- TAB 1: PAKET LISENSI -->
    <div v-if="tab === 'plans'" class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
      <form @submit.prevent="submitPlan" class="lg:col-span-4 card-surface p-5 space-y-3">
        <h3 class="text-sm font-bold text-slate-900">{{ editingPlanId ? 'Edit Paket' : 'Tambah Paket Baru' }}</h3>
        <div v-if="planForm.error" class="p-2.5 rounded-xl bg-red-50 text-red-700 text-xs">{{ planForm.error }}</div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Kode *</label>
            <input v-model="planForm.code" required placeholder="business" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Nama *</label>
            <input v-model="planForm.name" required placeholder="Business" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Harga (Rp) *</label>
            <input v-model.number="planForm.price" type="number" min="0" required class="field-input pos-num" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Durasi (Hari)</label>
            <input v-model.number="planForm.duration_days" type="number" min="1" placeholder="Kosong = Lifetime" class="field-input pos-num" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Maks Perangkat</label>
            <input v-model.number="planForm.max_devices" type="number" min="1" required class="field-input pos-num" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Offline Grace</label>
            <input v-model.number="planForm.offline_grace_days" type="number" min="1" required class="field-input pos-num" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Maks Cabang</label>
            <input v-model.number="planForm.max_branches" type="number" min="1" required class="field-input pos-num" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Maks User</label>
            <input v-model.number="planForm.max_users" type="number" min="1" required class="field-input pos-num" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Deskripsi</label>
          <textarea v-model="planForm.description" rows="2" class="field-input" />
        </div>
        <div class="flex gap-2">
          <AppButton type="submit" variant="primary" size="md" class="flex-1" :loading="planForm.saving">
            {{ editingPlanId ? 'Perbarui Paket' : 'Simpan Paket' }}
          </AppButton>
          <AppButton v-if="editingPlanId" variant="secondary" size="md" @click="resetPlanForm">Batal</AppButton>
        </div>
      </form>

      <div class="lg:col-span-8 card-surface divide-y divide-slate-100">
        <div v-for="p in plans" :key="p.id" class="p-4 flex items-center justify-between gap-3 hover:bg-slate-50/60">
          <div>
            <div class="flex items-center flex-wrap gap-2">
              <p class="font-bold text-slate-900">{{ p.name }}</p>
              <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 font-mono text-[11px]">{{ p.code }}</span>
              <span class="text-xs font-bold text-indigo-600 pos-num">{{ formatIDR(p.price) }}</span>
              <StatusBadge :status="p.is_active ? 'active' : 'inactive'" />
            </div>
            <p class="text-xs text-slate-500 mt-1 pos-num">
              {{ p.duration_days ? `${p.duration_days} hari` : 'Lifetime' }} • {{ p.max_devices }} perangkat •
              {{ p.max_branches }} cabang • {{ p.max_users }} user • Grace {{ p.offline_grace_days }} hari
            </p>
            <p v-if="p.description" class="text-xs text-slate-400 mt-0.5">{{ p.description }}</p>
          </div>
          <button type="button" @click="editPlan(p)" class="p-2 text-indigo-600 hover:bg-indigo-50 rounded-xl shrink-0">
            <Pencil class="w-4 h-4" />
          </button>
        </div>
      </div>
    </div>

    <!-- TAB 2: VERSI APLIKASI -->
    <div v-else class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
      <form @submit.prevent="submitVersion" class="lg:col-span-4 card-surface p-5 space-y-3">
        <h3 class="text-sm font-bold text-slate-900">{{ editingVerId ? 'Edit Versi' : 'Publikasikan Versi Baru' }}</h3>
        <div v-if="verForm.error" class="p-2.5 rounded-xl bg-red-50 text-red-700 text-xs">{{ verForm.error }}</div>
        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Versi *</label>
            <input v-model="verForm.version" required placeholder="1.1.0" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Channel *</label>
            <select v-model="verForm.channel" class="field-input">
              <option value="stable">Stable</option>
              <option value="beta">Beta</option>
            </select>
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Min. Versi Didukung</label>
          <input v-model="verForm.min_supported_version" placeholder="1.0.0" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Catatan Rilis</label>
          <textarea v-model="verForm.release_notes" rows="3" class="field-input" />
        </div>
        <label class="flex items-center gap-2 text-xs text-slate-700">
          <input v-model="verForm.is_force_update" type="checkbox" class="rounded text-indigo-600" />
          Wajibkan Update (Force Update)
        </label>
        <div class="flex gap-2">
          <AppButton type="submit" variant="primary" size="md" class="flex-1" :loading="verForm.saving">
            {{ editingVerId ? 'Perbarui Versi' : 'Publikasikan Versi' }}
          </AppButton>
          <AppButton v-if="editingVerId" variant="secondary" size="md" @click="resetVerForm">Batal</AppButton>
        </div>
      </form>

      <div class="lg:col-span-8 card-surface divide-y divide-slate-100">
        <div v-if="!versions.length" class="p-8 text-center text-xs text-slate-500">Belum ada rilis versi aplikasi.</div>
        <div v-for="v in versions" :key="v.id" class="p-4 flex items-start justify-between gap-3">
          <div>
            <div class="flex items-center gap-2">
              <p class="font-bold text-slate-900 font-mono">v{{ v.version }}</p>
              <StatusBadge status="in_progress" :label="v.channel.toUpperCase()" />
              <StatusBadge v-if="v.is_force_update" status="revoked" label="Force Update" />
            </div>
            <p class="text-xs text-slate-500 mt-1">Min. versi: {{ v.min_supported_version || '-' }}</p>
            <p v-if="v.release_notes" class="text-xs text-slate-600 mt-1 whitespace-pre-line">{{ v.release_notes }}</p>
          </div>
          <button type="button" @click="editVersion(v)" class="p-2 text-indigo-600 hover:bg-indigo-50 rounded-xl shrink-0">
            <Pencil class="w-4 h-4" />
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
