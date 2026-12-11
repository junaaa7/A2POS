<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  KeyRound,
  Plus,
  Copy,
  RefreshCw,
  Ban,
  CheckCircle2,
  RotateCcw,
  Eye,
  X,
  Laptop,
  AlertTriangle,
  Infinity as InfinityIcon,
  CalendarClock,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import DataTableShell from '../../components/ui/DataTableShell.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';

const toast = useToast();

interface PlanItem {
  id: number;
  code: string;
  name: string;
  price: number | string;
  duration_days: number | null;
  max_devices: number;
  offline_grace_days?: number;
}

const loading = ref(true);
const licenses = ref<any[]>([]);
const tenants = ref<any[]>([]);
const plans = ref<PlanItem[]>([]);

const filters = reactive({ search: '', status: '', type: '' });

// Date & formatting helpers (local calendar day to avoid UTC off-by-one shifts)
const startOfLocalDay = (date: Date): Date =>
  new Date(date.getFullYear(), date.getMonth(), date.getDate());

const toDateInputValue = (date: Date): string => {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
};

const parseDateInputValue = (ymd: string): Date | null => {
  if (!ymd) return null;
  const [y, m, d] = ymd.split('-').map(Number);
  if (!y || !m || !d) return null;
  const parsed = new Date(y, m - 1, d);
  return Number.isNaN(parsed.getTime()) ? null : parsed;
};

const toUtcDayMs = (date: Date): number =>
  Date.UTC(date.getFullYear(), date.getMonth(), date.getDate());

const addDaysToDate = (base: Date, days: number): Date => {
  const result = startOfLocalDay(base);
  result.setDate(result.getDate() + Math.max(1, Math.floor(days)));
  return result;
};

const isPlanLifetime = (plan: Partial<PlanItem> | null | undefined): boolean =>
  Boolean(plan && (plan.duration_days === null || plan.duration_days === undefined || plan.code === 'lifetime'));

const formatIDR = (val: number | string | null | undefined): string =>
  new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(Number(val ?? 0));

// Generate modal
const showGenModal = ref(false);
const genForm = reactive({
  tenant_id: '' as string | number,
  plan_id: '' as string | number,
  max_devices: '' as string | number,
  expires_at: '',
  auto_activate: false,
  notes: '',
  saving: false,
  error: '',
});

const selectedGenPlan = computed<PlanItem | null>(() => {
  if (!genForm.plan_id) return null;
  return plans.value.find((p) => Number(p.id) === Number(genForm.plan_id)) ?? null;
});

const isGenPlanLifetime = computed(() => isPlanLifetime(selectedGenPlan.value));

function openGenModal() {
  Object.assign(genForm, {
    tenant_id: '',
    plan_id: '',
    max_devices: '',
    expires_at: '',
    auto_activate: false,
    notes: '',
    error: '',
  });
  showGenModal.value = true;
}

function onGenPlanChange() {
  const plan = selectedGenPlan.value;
  if (!plan) {
    genForm.max_devices = '';
    genForm.expires_at = '';
    return;
  }

  genForm.max_devices = Number(plan.max_devices);

  if (isPlanLifetime(plan)) {
    genForm.expires_at = '';
  } else {
    const duration = Number(plan.duration_days || 30);
    genForm.expires_at = toDateInputValue(addDaysToDate(new Date(), duration));
  }
}

// Renew modal
const renewTarget = ref<any>(null);
const renewForm = reactive({
  extend_days: '' as string | number,
  expires_at: '',
  plan_id: '' as string | number,
  notes: '',
  saving: false,
  error: '',
});

const selectedRenewPlan = computed<PlanItem | null>(() => {
  if (!renewForm.plan_id) return null;
  const matched = plans.value.find((p) => Number(p.id) === Number(renewForm.plan_id));
  if (matched) return matched;
  if (renewTarget.value?.plan && Number(renewTarget.value.plan.id) === Number(renewForm.plan_id)) {
    return renewTarget.value.plan as PlanItem;
  }
  return null;
});

const isRenewPlanLifetime = computed(() => isPlanLifetime(selectedRenewPlan.value));

const renewBaseDateInfo = computed(() => {
  const lic = renewTarget.value;
  const now = new Date();
  if (lic?.expires_at && lic.status !== 'expired') {
    const exp = new Date(lic.expires_at);
    if (!Number.isNaN(exp.getTime()) && exp.getTime() > now.getTime()) {
      return {
        date: exp,
        isFuture: true,
        label: `Dihitung mulai dari ${formatDate(exp.toISOString())}`,
      };
    }
  }
  return {
    date: now,
    isFuture: false,
    label: 'Dihitung mulai dari hari ini',
  };
});

function applyRenewPlanDefaults(planId: string | number) {
  const plan =
    plans.value.find((p) => Number(p.id) === Number(planId)) ??
    (renewTarget.value?.plan && Number(renewTarget.value.plan.id) === Number(planId)
      ? (renewTarget.value.plan as PlanItem)
      : null);

  if (!plan) return;

  if (isPlanLifetime(plan)) {
    renewForm.extend_days = '';
    renewForm.expires_at = '';
    return;
  }

  const days = Math.max(1, Number(plan.duration_days || 30));
  renewForm.extend_days = days;
  renewForm.expires_at = toDateInputValue(addDaysToDate(renewBaseDateInfo.value.date, days));
}

function onRenewDaysInput() {
  if (isRenewPlanLifetime.value) return;
  const days = Number(renewForm.extend_days);
  if (!Number.isFinite(days) || days < 1) {
    renewForm.expires_at = '';
    return;
  }
  renewForm.expires_at = toDateInputValue(addDaysToDate(renewBaseDateInfo.value.date, days));
}

function onRenewDateInput() {
  if (isRenewPlanLifetime.value) return;
  const target = parseDateInputValue(renewForm.expires_at);
  if (!target) {
    renewForm.extend_days = '';
    return;
  }
  const diffDays = Math.max(
    1,
    Math.ceil((toUtcDayMs(target) - toUtcDayMs(renewBaseDateInfo.value.date)) / 86400000),
  );
  renewForm.extend_days = diffDays;
}

// Status change modal (replaces prompt)
const statusActionTarget = ref<{ lic: any; status: 'suspended' | 'revoked' } | null>(null);
const statusReason = ref('');
const statusSaving = ref(false);

// Reset devices confirm modal (replaces confirm)
const resetTarget = ref<{ lic: any; activationId?: number } | null>(null);
const resetting = ref(false);

// Detail SlideOverDrawer
const detailTarget = ref<any>(null);
const detailLogs = ref<any[]>([]);
const loadingDetail = ref(false);

const formatDate = (raw: string | null | undefined) => {
  if (!raw) return 'Lifetime';
  return new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(raw));
};

const formatDateTime = (raw: string | null | undefined) => {
  if (!raw) return '—';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
};

async function loadAll() {
  loading.value = true;
  try {
    const [lRes, tRes, pRes] = await Promise.all([
      http.get('/super-admin/licenses', {
        params: {
          search: filters.search || undefined,
          status: filters.status || undefined,
          type: filters.type || undefined,
          per_page: 50,
        },
      }),
      http.get('/super-admin/tenants', { params: { per_page: 100 } }),
      http.get('/super-admin/plans'),
    ]);
    licenses.value = lRes.data.data ?? [];
    tenants.value = tRes.data.data ?? [];
    plans.value = pRes.data.data ?? [];
  } catch {
    toast.error('Gagal memuat daftar lisensi platform.');
  } finally {
    loading.value = false;
  }
}

async function copyKey(key: string) {
  try {
    await navigator.clipboard.writeText(key);
    toast.success(`License key ${key} disalin.`);
  } catch {
    toast.error('Gagal menyalin key.');
  }
}

async function submitGenerate() {
  genForm.error = '';
  genForm.saving = true;
  try {
    const { data } = await http.post('/super-admin/licenses', {
      tenant_id: Number(genForm.tenant_id),
      plan_id: Number(genForm.plan_id),
      max_devices: genForm.max_devices ? Number(genForm.max_devices) : undefined,
      expires_at: isGenPlanLifetime.value ? undefined : genForm.expires_at || undefined,
      auto_activate: genForm.auto_activate,
      notes: genForm.notes.trim() || null,
    });
    showGenModal.value = false;
    toast.success(`License Key baru dibuat: ${data.data.license_key}`);
    Object.assign(genForm, { tenant_id: '', plan_id: '', max_devices: '', expires_at: '', auto_activate: false, notes: '' });
    await loadAll();
  } catch (err: any) {
    genForm.error = err.response?.data?.message || 'Gagal generate lisensi.';
    toast.error(genForm.error);
  } finally {
    genForm.saving = false;
  }
}

function openRenewModal(lic: any) {
  renewTarget.value = lic;
  Object.assign(renewForm, {
    extend_days: '',
    expires_at: '',
    plan_id: lic.plan_id,
    notes: '',
    error: '',
  });
  applyRenewPlanDefaults(lic.plan_id);
}

async function submitRenew() {
  if (!renewTarget.value) return;
  renewForm.error = '';
  renewForm.saving = true;
  try {
    const payload = isRenewPlanLifetime.value
      ? {
          plan_id: Number(renewForm.plan_id),
          is_lifetime: true,
          extend_days: null,
          expires_at: null,
          notes: renewForm.notes.trim() || null,
        }
      : {
          plan_id: renewForm.plan_id ? Number(renewForm.plan_id) : undefined,
          extend_days: renewForm.extend_days ? Number(renewForm.extend_days) : null,
          expires_at: renewForm.expires_at || null,
          notes: renewForm.notes.trim() || null,
        };

    await http.post(`/super-admin/licenses/${renewTarget.value.id}/renew`, payload);
    toast.success(`Lisensi ${renewTarget.value.license_key} berhasil diperpanjang.`);
    renewTarget.value = null;
    await loadAll();
  } catch (err: any) {
    renewForm.error = err.response?.data?.message || 'Gagal memperpanjang lisensi.';
    toast.error(renewForm.error);
  } finally {
    renewForm.saving = false;
  }
}

async function reactivateLicense(lic: any) {
  try {
    await http.patch(`/super-admin/licenses/${lic.id}/status`, {
      status: 'active',
      reason: 'Diaktifkan kembali oleh Super Admin',
    });
    toast.success(`Lisensi ${lic.license_key} diaktifkan kembali.`);
    await loadAll();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengaktifkan lisensi.');
  }
}

function openStatusReasonModal(lic: any, status: 'suspended' | 'revoked') {
  statusActionTarget.value = { lic, status };
  statusReason.value = '';
}

async function confirmStatusChange() {
  if (!statusActionTarget.value || !statusReason.value.trim()) return;
  statusSaving.value = true;
  try {
    const { lic, status } = statusActionTarget.value;
    await http.patch(`/super-admin/licenses/${lic.id}/status`, {
      status,
      reason: statusReason.value.trim(),
    });
    toast.success(`Status lisensi ${lic.license_key} diubah ke ${status}.`);
    statusActionTarget.value = null;
    if (detailTarget.value?.id === lic.id) {
      detailTarget.value = null;
    }
    await loadAll();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengubah status lisensi.');
  } finally {
    statusSaving.value = false;
  }
}

async function confirmResetDevices() {
  if (!resetTarget.value) return;
  resetting.value = true;
  try {
    const { lic, activationId } = resetTarget.value;
    await http.post(`/super-admin/licenses/${lic.id}/reset-devices`, {
      activation_id: activationId ?? undefined,
    });
    toast.success('Ikatan perangkat berhasil direset.');
    resetTarget.value = null;
    await loadAll();
    if (detailTarget.value?.id === lic.id) {
      await openDetail(lic.id);
    }
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mereset perangkat.');
  } finally {
    resetting.value = false;
  }
}

async function openDetail(id: number) {
  loadingDetail.value = true;
  try {
    const [dRes, logRes] = await Promise.all([
      http.get(`/super-admin/licenses/${id}`),
      http.get(`/super-admin/licenses/${id}/logs`),
    ]);
    detailTarget.value = dRes.data.data;
    detailLogs.value = logRes.data.data ?? [];
  } catch {
    toast.error('Gagal memuat detail lisensi.');
  } finally {
    loadingDetail.value = false;
  }
}

onMounted(loadAll);
</script>

<template>
  <div class="space-y-5">
    <DataTableShell
      v-model:search="filters.search"
      search-placeholder="Cari license key atau nama customer..."
      :loading="loading"
      :empty="licenses.length === 0"
      empty-title="Belum ada lisensi"
      empty-description="Terbitkan license key pertama untuk customer A2POS."
      @search="loadAll"
    >
      <template #filters>
        <select v-model="filters.status" @change="loadAll" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Status</option>
          <option value="active">Active</option>
          <option value="inactive">Inactive</option>
          <option value="expired">Expired</option>
          <option value="suspended">Suspended</option>
          <option value="revoked">Revoked</option>
        </select>
        <select v-model="filters.type" @change="loadAll" class="field-input h-10 w-auto text-xs">
          <option value="">Semua Tipe</option>
          <option value="trial">Trial</option>
          <option value="personal">Personal</option>
          <option value="business">Business</option>
          <option value="enterprise">Enterprise</option>
          <option value="lifetime">Lifetime</option>
        </select>
      </template>

      <template #actions>
        <AppButton variant="primary" size="md" @click="openGenModal">
          <Plus class="w-4 h-4" /> Generate License Key
        </AppButton>
      </template>

      <table class="w-full text-sm text-left">
        <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
          <tr>
            <th class="px-4 py-3.5 font-semibold">License Key</th>
            <th class="px-4 py-3.5 font-semibold">Customer</th>
            <th class="px-4 py-3.5 font-semibold">Paket</th>
            <th class="px-4 py-3.5 font-semibold text-center">Perangkat</th>
            <th class="px-4 py-3.5 font-semibold">Kedaluwarsa</th>
            <th class="px-4 py-3.5 font-semibold">Status</th>
            <th class="px-4 py-3.5 font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr
            v-for="lic in licenses"
            :key="lic.id"
            @click="openDetail(lic.id)"
            class="hover:bg-slate-50/80 transition-colors cursor-pointer"
          >
            <td class="px-4 py-3 whitespace-nowrap" @click.stop>
              <div class="flex items-center gap-1.5">
                <span class="font-mono text-xs font-bold text-slate-900">{{ lic.license_key }}</span>
                <button
                  type="button"
                  @click="copyKey(lic.license_key)"
                  class="p-1 rounded-md text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 cursor-pointer"
                  title="Salin Key"
                >
                  <Copy class="w-3.5 h-3.5" />
                </button>
              </div>
            </td>
            <td class="px-4 py-3">
              <p class="font-semibold text-slate-900">{{ lic.tenant?.name || '—' }}</p>
              <p class="text-xs text-slate-400 font-mono">{{ lic.tenant?.code }}</p>
            </td>
            <td class="px-4 py-3 text-xs">
              <p class="font-bold text-slate-800">{{ lic.plan?.name || lic.type }}</p>
              <p class="uppercase text-slate-400">{{ lic.type }}</p>
            </td>
            <td class="px-4 py-3 text-center text-xs font-bold pos-num">
              {{ lic.active_devices_count ?? 0 }} / {{ lic.max_devices }}
            </td>
            <td class="px-4 py-3 text-xs text-slate-600 whitespace-nowrap pos-num">{{ formatDate(lic.expires_at) }}</td>
            <td class="px-4 py-3 whitespace-nowrap">
              <StatusBadge :status="lic.status" />
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap" @click.stop>
              <div class="inline-flex items-center gap-1">
                <button type="button" @click="openDetail(lic.id)" class="p-2 rounded-lg text-slate-500 hover:bg-indigo-50 hover:text-indigo-600 cursor-pointer" title="Detail Perangkat & Log">
                  <Eye class="w-4 h-4" />
                </button>
                <button type="button" @click="openRenewModal(lic)" class="p-2 rounded-lg text-slate-500 hover:bg-green-50 hover:text-green-600 cursor-pointer" title="Perpanjang">
                  <RefreshCw class="w-4 h-4" />
                </button>
                <button type="button" @click="resetTarget = { lic }" class="p-2 rounded-lg text-slate-500 hover:bg-amber-50 hover:text-amber-600 cursor-pointer" title="Reset Perangkat">
                  <RotateCcw class="w-4 h-4" />
                </button>
                <button
                  v-if="lic.status !== 'suspended'"
                  type="button"
                  @click="openStatusReasonModal(lic, 'suspended')"
                  class="p-2 rounded-lg text-slate-400 hover:bg-red-50 hover:text-red-600 cursor-pointer"
                  title="Suspend Lisensi"
                >
                  <Ban class="w-4 h-4" />
                </button>
                <button
                  v-else
                  type="button"
                  @click="reactivateLicense(lic)"
                  class="p-2 rounded-lg text-green-600 hover:bg-green-50 cursor-pointer"
                  title="Aktifkan Kembali"
                >
                  <CheckCircle2 class="w-4 h-4" />
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </DataTableShell>

    <!-- SLIDE-OVER DETAIL PERANGKAT & LOG -->
    <SlideOverDrawer
      :show="Boolean(detailTarget || loadingDetail)"
      :title="detailTarget?.license_key || 'Detail Lisensi'"
      :subtitle="detailTarget ? `${detailTarget.tenant?.name || ''} • ${detailTarget.plan?.name || ''}` : 'Memuat data...'"
      width="xl"
      @close="detailTarget = null"
    >
      <template #badge>
        <StatusBadge v-if="detailTarget" :status="detailTarget.status" />
      </template>

      <div v-if="loadingDetail" class="space-y-3 animate-pulse">
        <div class="h-24 rounded-2xl bg-slate-100" />
        <div class="h-44 rounded-2xl bg-slate-100" />
      </div>

      <div v-else-if="detailTarget" class="space-y-6">
        <!-- Activations -->
        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
              <Laptop class="w-3.5 h-3.5 text-indigo-600" /> Perangkat Teraktivasi ({{ detailTarget.activations?.length ?? 0 }})
            </h4>
            <button
              type="button"
              @click="resetTarget = { lic: detailTarget }"
              class="text-xs text-amber-700 font-semibold hover:underline cursor-pointer"
            >
              Reset Semua Perangkat
            </button>
          </div>
          <div v-if="!detailTarget.activations?.length" class="p-5 rounded-2xl bg-slate-50 border border-dashed border-slate-200 text-center text-xs text-slate-400">
            Belum ada perangkat yang diaktivasi pada lisensi ini.
          </div>
          <div v-else class="divide-y divide-slate-100 border border-slate-200/80 rounded-2xl overflow-hidden">
            <div v-for="act in detailTarget.activations" :key="act.id" class="p-3.5 flex items-center justify-between gap-2 text-xs bg-white">
              <div class="min-w-0">
                <p class="font-bold text-slate-900">{{ act.device_name || act.platform || 'Perangkat' }}</p>
                <p class="font-mono text-[11px] text-slate-400 truncate">{{ act.device_fingerprint }}</p>
                <p class="text-[11px] text-slate-500 mt-0.5 pos-num">
                  Aktivasi: {{ formatDateTime(act.activated_at) }} • Validasi: {{ formatDateTime(act.last_validated_at) }}
                </p>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <StatusBadge :status="act.is_active ? 'active' : 'inactive'" />
                <button
                  v-if="act.is_active"
                  type="button"
                  @click="resetTarget = { lic: detailTarget, activationId: act.id }"
                  class="text-red-600 hover:underline font-bold cursor-pointer"
                >
                  Lepas
                </button>
              </div>
            </div>
          </div>
        </div>

        <!-- Logs -->
        <div class="space-y-2.5">
          <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500">Riwayat Aktivitas Lisensi</h4>
          <div class="divide-y divide-slate-100 border border-slate-200/80 rounded-2xl max-h-72 overflow-y-auto bg-white">
            <div v-if="!detailLogs.length" class="p-5 text-center text-xs text-slate-400">Belum ada log aktivitas.</div>
            <div v-for="log in detailLogs" :key="log.id" class="p-3 flex items-center justify-between gap-2 text-xs">
              <div class="min-w-0">
                <span class="font-bold uppercase text-indigo-700">{{ log.event }}</span>
                <span class="text-slate-500"> • {{ log.actor?.name || 'Sistem' }}</span>
                <p v-if="log.device_fingerprint" class="font-mono text-[10px] text-slate-400 truncate">FP: {{ log.device_fingerprint }}</p>
              </div>
              <span class="text-slate-400 whitespace-nowrap pos-num">{{ formatDateTime(log.created_at) }}</span>
            </div>
          </div>
        </div>
      </div>

      <template v-if="detailTarget" #footer>
        <div class="flex items-center justify-between gap-2">
          <AppButton
            v-if="detailTarget.status !== 'revoked'"
            variant="danger"
            size="sm"
            @click="openStatusReasonModal(detailTarget, 'revoked')"
          >
            Cabut (Revoke) Lisensi
          </AppButton>
          <div class="flex items-center gap-2 ml-auto">
            <AppButton variant="secondary" size="sm" @click="copyKey(detailTarget.license_key)">
              <Copy class="w-3.5 h-3.5" /> Salin Key
            </AppButton>
            <AppButton variant="primary" size="sm" @click="detailTarget = null">Tutup</AppButton>
          </div>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- MODAL GENERATE LICENSE KEY -->
    <Teleport to="body">
      <div v-if="showGenModal" @click.self="showGenModal = false" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
        <form @submit.prevent="submitGenerate" class="bg-white rounded-2xl max-w-md w-full border border-slate-200 shadow-2xl overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-200/80 flex items-center justify-between">
            <div class="flex items-center gap-2.5">
              <div class="w-8 h-8 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
                <KeyRound class="w-4 h-4" />
              </div>
              <h3 class="text-base font-bold text-slate-900">Generate License Key</h3>
            </div>
            <button type="button" @click="showGenModal = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 cursor-pointer"><X class="w-5 h-5" /></button>
          </div>

          <div class="p-5 space-y-3.5">
            <div v-if="genForm.error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">{{ genForm.error }}</div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Customer *</label>
              <select v-model="genForm.tenant_id" required class="field-input">
                <option value="">-- Pilih Customer --</option>
                <option v-for="t in tenants" :key="t.id" :value="t.id">{{ t.name }} ({{ t.code }})</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Paket Lisensi *</label>
              <select v-model="genForm.plan_id" required @change="onGenPlanChange" class="field-input">
                <option value="">-- Pilih Paket --</option>
                <option v-for="p in plans" :key="p.id" :value="p.id">
                  {{ p.name }} ({{ p.duration_days ? `${p.duration_days} hari` : 'Lifetime' }} • {{ p.max_devices }} perangkat)
                </option>
              </select>
            </div>

            <!-- Ringkasan Paket Generate -->
            <div v-if="selectedGenPlan" class="rounded-xl border border-slate-200/80 bg-slate-50/90 p-3 text-xs space-y-1.5">
              <div class="flex items-center justify-between">
                <span class="font-semibold text-slate-800">{{ selectedGenPlan.name }}</span>
                <span class="font-bold text-indigo-600 pos-num">{{ formatIDR(selectedGenPlan.price) }}</span>
              </div>
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500 pos-num">
                <span>Durasi: <strong class="text-slate-700">{{ selectedGenPlan.duration_days ? `${selectedGenPlan.duration_days} hari` : 'Selamanya' }}</strong></span>
                <span>Kuota: <strong class="text-slate-700">{{ selectedGenPlan.max_devices }} perangkat</strong></span>
                <span>Offline Grace: <strong class="text-slate-700">{{ selectedGenPlan.offline_grace_days ?? 7 }} hari</strong></span>
              </div>
            </div>

            <div
              v-if="isGenPlanLifetime"
              class="flex items-start gap-2.5 p-3 rounded-xl bg-indigo-50/90 border border-indigo-200/80 text-indigo-800 text-xs"
            >
              <InfinityIcon class="w-4 h-4 text-indigo-600 shrink-0 mt-0.5" />
              <p class="leading-relaxed">
                <strong>Lifetime — Tanpa Kedaluwarsa.</strong> Lisensi berlaku selamanya dengan kuota
                <strong class="pos-num">{{ genForm.max_devices || selectedGenPlan?.max_devices }}</strong> perangkat.
              </p>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Maks Perangkat</label>
                <input v-model.number="genForm.max_devices" type="number" min="1" placeholder="Default paket" class="field-input pos-num" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Berlaku Sampai</label>
                <input
                  v-model="genForm.expires_at"
                  type="date"
                  :disabled="isGenPlanLifetime"
                  class="field-input disabled:bg-slate-100 disabled:text-slate-400 disabled:cursor-not-allowed"
                />
              </div>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan</label>
              <input v-model="genForm.notes" placeholder="Catatan invoice/pembayaran..." class="field-input" />
            </div>
            <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
              <input v-model="genForm.auto_activate" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
              Set status langsung aktif
            </label>
          </div>

          <div class="px-5 py-3.5 border-t border-slate-200/80 bg-slate-50/80 flex justify-end gap-2">
            <AppButton variant="secondary" size="sm" @click="showGenModal = false">Batal</AppButton>
            <AppButton type="submit" variant="primary" size="sm" :loading="genForm.saving">Generate Key</AppButton>
          </div>
        </form>
      </div>

      <!-- MODAL RENEW -->
      <div v-if="renewTarget" @click.self="renewTarget = null" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
        <form @submit.prevent="submitRenew" class="bg-white rounded-2xl max-w-md w-full border border-slate-200 shadow-2xl overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-200/80 flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-slate-900">Perpanjang Lisensi</h3>
              <p class="font-mono text-xs text-slate-500">{{ renewTarget.license_key }}</p>
            </div>
            <button type="button" @click="renewTarget = null" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 cursor-pointer"><X class="w-5 h-5" /></button>
          </div>

          <div class="p-5 space-y-3.5">
            <div v-if="renewForm.error" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">{{ renewForm.error }}</div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Paket</label>
              <select v-model="renewForm.plan_id" @change="applyRenewPlanDefaults(renewForm.plan_id)" class="field-input">
                <option v-for="p in plans" :key="p.id" :value="p.id">
                  {{ p.name }} ({{ p.duration_days ? `${p.duration_days} hari` : 'Lifetime' }} • {{ p.max_devices }} perangkat)
                </option>
              </select>
            </div>

            <!-- Ringkasan Paket & Tanggal Dasar Perhitungan -->
            <div v-if="selectedRenewPlan" class="rounded-xl border border-slate-200/80 bg-slate-50/90 p-3 text-xs space-y-1.5">
              <div class="flex items-center justify-between">
                <span class="font-semibold text-slate-800">{{ selectedRenewPlan.name }}</span>
                <span class="font-bold text-indigo-600 pos-num">{{ formatIDR(selectedRenewPlan.price) }}</span>
              </div>
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500 pos-num">
                <span>Durasi default: <strong class="text-slate-700">{{ selectedRenewPlan.duration_days ? `${selectedRenewPlan.duration_days} hari` : 'Lifetime' }}</strong></span>
                <span>Kuota baru: <strong class="text-slate-700">{{ selectedRenewPlan.max_devices }} perangkat</strong></span>
                <span>Offline Grace: <strong class="text-slate-700">{{ selectedRenewPlan.offline_grace_days ?? 7 }} hari</strong></span>
              </div>
              <div v-if="!isRenewPlanLifetime" class="flex items-center gap-1.5 pt-1 text-[11px] text-slate-600 border-t border-slate-200/70">
                <CalendarClock class="w-3.5 h-3.5 text-indigo-500 shrink-0" />
                <span>{{ renewBaseDateInfo.label }}</span>
              </div>
            </div>

            <!-- Callout khusus Paket Lifetime -->
            <div
              v-if="isRenewPlanLifetime"
              class="flex items-start gap-2.5 p-3 rounded-xl bg-emerald-50/90 border border-emerald-200 text-emerald-800 text-xs"
            >
              <InfinityIcon class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" />
              <p class="leading-relaxed">
                <strong>Paket Lifetime</strong> — Masa aktif selamanya (tanpa tanggal kedaluwarsa), kuota
                <strong class="pos-num">{{ selectedRenewPlan?.max_devices ?? 10 }}</strong> perangkat.
              </p>
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Tambah Hari</label>
                <input
                  v-model="renewForm.extend_days"
                  type="number"
                  min="1"
                  max="3650"
                  :disabled="isRenewPlanLifetime"
                  :placeholder="isRenewPlanLifetime ? 'Selamanya' : 'Jumlah hari'"
                  @input="onRenewDaysInput"
                  class="field-input pos-num disabled:bg-slate-100 disabled:text-slate-400 disabled:cursor-not-allowed"
                />
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Sampai Tanggal</label>
                <input
                  v-model="renewForm.expires_at"
                  type="date"
                  :disabled="isRenewPlanLifetime"
                  @input="onRenewDateInput"
                  @change="onRenewDateInput"
                  class="field-input pos-num disabled:bg-slate-100 disabled:text-slate-400 disabled:cursor-not-allowed"
                />
              </div>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan</label>
              <input v-model="renewForm.notes" placeholder="Referensi transfer / invoice" class="field-input" />
            </div>
          </div>

          <div class="px-5 py-3.5 border-t border-slate-200/80 bg-slate-50/80 flex justify-end gap-2">
            <AppButton variant="secondary" size="sm" @click="renewTarget = null">Batal</AppButton>
            <AppButton type="submit" variant="success" size="sm" :loading="renewForm.saving">Perpanjang Sekarang</AppButton>
          </div>
        </form>
      </div>

      <!-- MODAL REASON SUSPEND / REVOKE -->
      <div v-if="statusActionTarget" @click.self="statusActionTarget = null" class="fixed inset-0 z-[60] bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
        <form @submit.prevent="confirmStatusChange" class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">
                {{ statusActionTarget.status === 'revoked' ? 'Cabut (Revoke) Lisensi?' : 'Tangguhkan (Suspend) Lisensi?' }}
              </h3>
              <p class="text-xs text-slate-500 mt-0.5 font-mono">{{ statusActionTarget.lic.license_key }}</p>
            </div>
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alasan *</label>
            <input v-model="statusReason" required minlength="3" placeholder="Masukkan alasan tindakan..." class="field-input" />
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <AppButton variant="secondary" size="sm" @click="statusActionTarget = null">Batal</AppButton>
            <AppButton type="submit" variant="danger" size="sm" :loading="statusSaving">Konfirmasi</AppButton>
          </div>
        </form>
      </div>

      <!-- MODAL RESET PERANGKAT -->
      <div v-if="resetTarget" @click.self="resetTarget = null" class="fixed inset-0 z-[60] bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
              <RotateCcw class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">
                {{ resetTarget.activationId ? 'Lepas Perangkat Ini?' : 'Reset Semua Perangkat?' }}
              </h3>
              <p class="text-xs text-slate-500 mt-1">
                Perangkat yang dilepas harus melakukan aktivasi ulang dengan license key
                <strong class="font-mono text-slate-800">{{ resetTarget.lic.license_key }}</strong>.
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <AppButton variant="secondary" size="sm" @click="resetTarget = null">Batal</AppButton>
            <AppButton variant="primary" size="sm" :loading="resetting" @click="confirmResetDevices">Ya, Reset</AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
