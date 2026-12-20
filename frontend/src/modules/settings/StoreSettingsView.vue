<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import {
  Save,
  Sparkles,
  Shirt,
  UtensilsCrossed,
  ShoppingBag,
  Wrench,
  Store,
  Receipt,
  Building2,
  Users,
  Printer,
  Plus,
  Pencil,
  Layers,
  KeyRound,
  Upload,
  Trash2,
  QrCode,
  ShieldCheck,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import { sanitizePhoneEvent, sanitizePhonePasteEvent } from '../../utils/phone';
import SlideOverDrawer from '../../components/ui/SlideOverDrawer.vue';
import HardwareSettingsView from './HardwareSettingsView.vue';

const auth = useAuthStore();
const toast = useToast();

type SettingsTab = 'profile' | 'tax_receipt' | 'modules' | 'team' | 'hardware';

const activeTab = ref<SettingsTab>('profile');
const loading = ref(true);
const saving = ref(false);
const applyingPreset = ref<string | null>(null);

const canUpdateSettings = computed(() => auth.can('settings.update'));
const canManageBranches = computed(() => auth.can('branches.manage'));
const canManageUsers = computed(() => auth.can('users.manage'));

const navItems = computed(() => {
  const items: Array<{ key: SettingsTab; label: string; desc: string; icon: any }> = [
    { key: 'profile', label: 'Profil Toko', desc: 'Identitas, telepon, alamat', icon: Store },
    { key: 'tax_receipt', label: 'Pajak & Struk', desc: 'Tarif pajak & live preview', icon: Receipt },
    { key: 'modules', label: 'Jenis Usaha & Modul', desc: 'Preset & fitur opsional', icon: Layers },
  ];
  if (canManageBranches.value || canManageUsers.value) {
    items.push({ key: 'team', label: 'Cabang & Karyawan', desc: 'Multi-cabang & RBAC', icon: Users });
  }
  items.push({ key: 'hardware', label: 'Perangkat Keras', desc: 'Printer thermal & scanner', icon: Printer });
  return items;
});

const form = reactive({
  store: {
    name: '',
    legal_name: '',
    phone: '',
    address: '',
    currency: 'IDR',
    timezone: 'Asia/Jakarta',
    logo_path: null as string | null,
    logo_url: null as string | null,
    self_order_qris_enabled: false,
    qris_image_path: null as string | null,
    qris_image_url: null as string | null,
    qris_merchant_name: '',
    qris_instructions: '',
  },
  settings: {
    tax: { enabled: false, rate_percent: 11, inclusive: false, label: 'PPN' },
    receipt: { paper_size: '58mm', header_text: '', footer_text: '', show_logo: true, show_cashier: true },
    modules: { retail_fashion: false, cafe_restaurant: false, grocery_minimarket: false, service_business: false },
  },
});

// Store Logo Upload & Delete state
const logoInputRef = ref<HTMLInputElement | null>(null);
const logoUploading = ref(false);
const logoDeleting = ref(false);
const logoLocalPreview = ref<string | null>(null);
const logoPreviewError = ref(false);
const showDeleteLogoConfirm = ref(false);

// Store Static QRIS Upload & Delete state
const qrisInputRef = ref<HTMLInputElement | null>(null);
const qrisUploading = ref(false);
const qrisDeleting = ref(false);
const qrisLocalPreview = ref<string | null>(null);
const qrisPreviewError = ref(false);
const showDeleteQrisConfirm = ref(false);

const displayedLogoUrl = computed(() => logoLocalPreview.value || form.store.logo_url || null);
const displayedQrisUrl = computed(() => qrisLocalPreview.value || form.store.qris_image_url || null);

const storeInitials = computed(() => {
  const name = (form.store.name || auth.user?.store?.name || 'TK').trim();
  const words = name.split(/\s+/).filter(Boolean);
  if (words.length >= 2) {
    return ((words[0]?.[0] || '') + (words[1]?.[0] || '')).toUpperCase();
  }
  return name.slice(0, 2).toUpperCase() || 'TK';
});

function clearLocalLogoPreview() {
  if (logoLocalPreview.value) {
    URL.revokeObjectURL(logoLocalPreview.value);
    logoLocalPreview.value = null;
  }
}

function triggerLogoPicker() {
  if (!canUpdateSettings.value || logoUploading.value) return;
  logoInputRef.value?.click();
}

async function handleLogoSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;

  const allowedTypes = ['image/png', 'image/jpeg', 'image/webp'];
  if (!allowedTypes.includes(file.type)) {
    toast.error('Format file harus PNG, JPG, atau WEBP.');
    return;
  }
  if (file.size > 2 * 1024 * 1024) {
    toast.error('Ukuran file logo maksimal 2 MB.');
    return;
  }

  clearLocalLogoPreview();
  logoPreviewError.value = false;
  logoLocalPreview.value = URL.createObjectURL(file);
  logoUploading.value = true;

  try {
    const fd = new FormData();
    fd.append('logo', file);
    const { data } = await http.post('/store/logo', fd);
    if (data?.store) {
      form.store.logo_path = data.store.logo_path ?? null;
      form.store.logo_url = data.store.logo_url ?? null;
    }
    clearLocalLogoPreview();
    await auth.fetchMe();
    await auth.refreshTerminalRoster();
    toast.success('Logo toko berhasil diperbarui.');
  } catch (err: any) {
    clearLocalLogoPreview();
    const errors = err.response?.data?.errors;
    const first = errors ? Object.values(errors).flat()[0] : null;
    toast.error(String(first || err.response?.data?.message || 'Gagal mengunggah logo toko.'));
  } finally {
    logoUploading.value = false;
  }
}

async function confirmDeleteLogo() {
  if (!canUpdateSettings.value || logoDeleting.value) return;
  logoDeleting.value = true;
  try {
    await http.delete('/store/logo');
    clearLocalLogoPreview();
    form.store.logo_path = null;
    form.store.logo_url = null;
    logoPreviewError.value = false;
    showDeleteLogoConfirm.value = false;
    await auth.fetchMe();
    await auth.refreshTerminalRoster();
    toast.success('Logo toko berhasil dihapus.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus logo toko.');
  } finally {
    logoDeleting.value = false;
  }
}

function clearLocalQrisPreview() {
  if (qrisLocalPreview.value) {
    URL.revokeObjectURL(qrisLocalPreview.value);
    qrisLocalPreview.value = null;
  }
}

function triggerQrisPicker() {
  if (!canUpdateSettings.value || qrisUploading.value) return;
  qrisInputRef.value?.click();
}

async function handleQrisSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;

  const allowedTypes = ['image/png', 'image/jpeg', 'image/webp'];
  if (!allowedTypes.includes(file.type)) {
    toast.error('Format gambar QRIS harus PNG, JPG, atau WEBP.');
    return;
  }
  if (file.size > 2 * 1024 * 1024) {
    toast.error('Ukuran file gambar QRIS maksimal 2 MB.');
    return;
  }

  clearLocalQrisPreview();
  qrisPreviewError.value = false;
  qrisLocalPreview.value = URL.createObjectURL(file);
  qrisUploading.value = true;

  try {
    const fd = new FormData();
    fd.append('qris_image', file);
    const { data } = await http.post('/store/qris', fd);
    if (data?.store) {
      form.store.qris_image_path = data.store.qris_image_path ?? null;
      form.store.qris_image_url = data.store.qris_image_url ?? null;
    }
    clearLocalQrisPreview();
    await auth.fetchMe();
    toast.success('Gambar QRIS statis berhasil diunggah.');
  } catch (err: any) {
    clearLocalQrisPreview();
    const errors = err.response?.data?.errors;
    const first = errors ? Object.values(errors).flat()[0] : null;
    toast.error(String(first || err.response?.data?.message || 'Gagal mengunggah gambar QRIS.'));
  } finally {
    qrisUploading.value = false;
  }
}

async function confirmDeleteQris() {
  if (!canUpdateSettings.value || qrisDeleting.value) return;
  qrisDeleting.value = true;
  try {
    await http.delete('/store/qris');
    clearLocalQrisPreview();
    form.store.qris_image_path = null;
    form.store.qris_image_url = null;
    form.store.self_order_qris_enabled = false;
    qrisPreviewError.value = false;
    showDeleteQrisConfirm.value = false;
    await auth.fetchMe();
    toast.success('Gambar QRIS statis dihapus dan pembayaran QRIS Self-Order dinonaktifkan.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus gambar QRIS.');
  } finally {
    qrisDeleting.value = false;
  }
}

const businessPresets = [
  {
    key: 'fashion',
    title: 'Toko Retail / Fashion',
    desc: 'Generator matriks ukuran & warna serta pemilih varian di kasir.',
    icon: Shirt,
  },
  {
    key: 'cafe_restaurant',
    title: 'Cafe & Restoran',
    desc: 'Denah meja, dine-in/takeaway, topping, dan papan dapur (KDS).',
    icon: UtensilsCrossed,
  },
  {
    key: 'grocery',
    title: 'Grocery & Minimarket',
    desc: 'Multi-satuan (pcs/pack/dus) dan harga bertingkat grosir.',
    icon: ShoppingBag,
  },
  {
    key: 'service',
    title: 'Usaha Jasa',
    desc: 'Item jasa non-stok, penugasan staf/teknisi, dan riwayat servis.',
    icon: Wrench,
  },
  {
    key: 'general',
    title: 'Toko Umum (Ringkas)',
    desc: 'Nonaktifkan semua modul tambahan untuk antarmuka POS paling ringan.',
    icon: Store,
  },
];

// Live Receipt Preview calculations
const sampleSubtotal = 65000;
const sampleTaxAmount = computed(() => {
  if (!form.settings.tax.enabled) return 0;
  const rate = Number(form.settings.tax.rate_percent) || 0;
  if (rate <= 0) return 0;
  if (form.settings.tax.inclusive) {
    return Math.round(sampleSubtotal - sampleSubtotal / (1 + rate / 100));
  }
  return Math.round((sampleSubtotal * rate) / 100);
});
const sampleGrandTotal = computed(() =>
  form.settings.tax.enabled && !form.settings.tax.inclusive
    ? sampleSubtotal + sampleTaxAmount.value
    : sampleSubtotal
);

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: form.store.currency || 'IDR', maximumFractionDigits: 0 }).format(val || 0);

// Branches & Users state
const branches = ref<any[]>([]);
const users = ref<any[]>([]);
const loadingTeam = ref(false);

const showBranchDrawer = ref(false);
const editingBranch = ref<any | null>(null);
const branchSaving = ref(false);
const branchForm = reactive({ code: '', name: '', phone: '', address: '', is_active: true });

const showUserDrawer = ref(false);
const editingUser = ref<any | null>(null);
const userSaving = ref(false);
const userForm = reactive({
  name: '',
  email: '',
  phone: '',
  password: '',
  pin: '',
  clear_pin: false,
  role: 'cashier' as 'owner' | 'admin' | 'cashier',
  branch_id: '' as string | number,
  is_active: true,
});

async function loadSettings() {
  loading.value = true;
  try {
    const { data } = await http.get('/settings/store');
    Object.assign(form.store, {
      ...data.store,
      self_order_qris_enabled: Boolean(data.store?.self_order_qris_enabled),
      qris_merchant_name: data.store?.qris_merchant_name ?? '',
      qris_instructions: data.store?.qris_instructions ?? '',
    });
    Object.assign(form.settings.tax, data.settings.tax);
    Object.assign(form.settings.receipt, data.settings.receipt);
    Object.assign(form.settings.modules, data.settings.modules);
  } catch {
    toast.error('Gagal memuat pengaturan toko.');
  } finally {
    loading.value = false;
  }
}

async function loadTeamData() {
  if (!canManageBranches.value && !canManageUsers.value) return;
  loadingTeam.value = true;
  try {
    const [bRes, uRes] = await Promise.all([
      canManageBranches.value ? http.get('/branches') : Promise.resolve({ data: { data: [] } }),
      canManageUsers.value ? http.get('/users') : Promise.resolve({ data: { data: [] } }),
    ]);
    branches.value = bRes.data.data ?? [];
    users.value = uRes.data.data ?? [];
  } catch {
    toast.error('Gagal memuat data cabang & karyawan.');
  } finally {
    loadingTeam.value = false;
  }
}

async function applyPreset(presetKey: string) {
  if (!canUpdateSettings.value) return;
  applyingPreset.value = presetKey;
  try {
    const { data } = await http.post('/settings/business-preset', { preset: presetKey });
    Object.assign(form.settings.modules, data.settings.modules);
    await auth.fetchMe();
    const title = businessPresets.find((p) => p.key === presetKey)?.title || presetKey;
    toast.success(`Profil bisnis "${title}" diterapkan.`);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menerapkan preset jenis usaha.');
  } finally {
    applyingPreset.value = null;
  }
}

async function save() {
  if (!canUpdateSettings.value) return;
  saving.value = true;
  try {
    await http.put('/settings/store', form);
    await auth.fetchMe();
    toast.success('Pengaturan toko berhasil disimpan.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menyimpan pengaturan.');
  } finally {
    saving.value = false;
  }
}

function openCreateBranch() {
  editingBranch.value = null;
  Object.assign(branchForm, { code: '', name: '', phone: '', address: '', is_active: true });
  showBranchDrawer.value = true;
}

function openEditBranch(b: any) {
  editingBranch.value = b;
  Object.assign(branchForm, {
    code: b.code || '',
    name: b.name || '',
    phone: b.phone || '',
    address: b.address || '',
    is_active: Boolean(b.is_active ?? true),
  });
  showBranchDrawer.value = true;
}

async function saveBranch() {
  branchSaving.value = true;
  try {
    if (editingBranch.value) {
      await http.put(`/branches/${editingBranch.value.id}`, {
        name: branchForm.name,
        phone: branchForm.phone || null,
        address: branchForm.address || null,
        is_active: branchForm.is_active,
      });
      toast.success('Cabang berhasil diperbarui.');
    } else {
      await http.post('/branches', {
        code: branchForm.code.toUpperCase(),
        name: branchForm.name,
        phone: branchForm.phone || null,
        address: branchForm.address || null,
      });
      toast.success('Cabang baru berhasil ditambahkan.');
    }
    showBranchDrawer.value = false;
    await loadTeamData();
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menyimpan cabang.');
  } finally {
    branchSaving.value = false;
  }
}

function openCreateUser() {
  editingUser.value = null;
  Object.assign(userForm, {
    name: '',
    email: '',
    phone: '',
    password: '',
    pin: '',
    clear_pin: false,
    role: 'cashier',
    branch_id: branches.value[0]?.id ?? auth.user?.branch?.id ?? '',
    is_active: true,
  });
  showUserDrawer.value = true;
}

function openEditUser(u: any) {
  editingUser.value = u;
  const roleName = u.roles?.[0]?.name || 'cashier';
  Object.assign(userForm, {
    name: u.name || '',
    email: u.email || '',
    phone: u.phone || '',
    password: '',
    pin: '',
    clear_pin: false,
    role: (['owner', 'admin', 'cashier'].includes(roleName) ? roleName : 'cashier') as any,
    branch_id: u.branch_id ?? u.branch?.id ?? '',
    is_active: Boolean(u.is_active ?? true),
  });
  showUserDrawer.value = true;
}

async function saveUser() {
  userSaving.value = true;
  try {
    if (editingUser.value) {
      const payload: Record<string, unknown> = {
        name: userForm.name,
        phone: userForm.phone || null,
        role: userForm.role,
        branch_id: Number(userForm.branch_id),
        is_active: userForm.is_active,
      };
      if (userForm.clear_pin) {
        payload.clear_pin = true;
      } else if (userForm.pin.trim()) {
        payload.pin = userForm.pin.trim();
      }
      await http.put(`/users/${editingUser.value.id}`, payload);
      toast.success('Data karyawan & pengaturan PIN diperbarui.');
    } else {
      await http.post('/users', {
        name: userForm.name,
        email: userForm.email,
        phone: userForm.phone || null,
        password: userForm.password,
        pin: userForm.pin.trim() || undefined,
        role: userForm.role,
        branch_id: Number(userForm.branch_id),
      });
      toast.success('Karyawan baru berhasil ditambahkan.');
    }
    showUserDrawer.value = false;
    await loadTeamData();
    void auth.refreshTerminalRoster();
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const first = errors ? Object.values(errors).flat()[0] : null;
    toast.error(String(first || err.response?.data?.message || 'Gagal menyimpan karyawan.'));
  } finally {
    userSaving.value = false;
  }
}

function selectTab(key: SettingsTab) {
  activeTab.value = key;
  if (key === 'team' && branches.value.length === 0 && users.value.length === 0) {
    loadTeamData();
  }
}

onMounted(async () => {
  await loadSettings();
});

onBeforeUnmount(() => {
  clearLocalLogoPreview();
  clearLocalQrisPreview();
});
</script>

<template>
  <div class="flex flex-col lg:flex-row gap-6 items-start">
    <!-- Left Vertical Sub-Menu (Desktop) / Horizontal Pills (Mobile & Tablet) -->
    <aside class="w-full lg:w-60 shrink-0">
      <div class="flex lg:flex-col gap-1.5 overflow-x-auto no-scrollbar pb-1 lg:pb-0 lg:sticky lg:top-20">
        <button
          v-for="item in navItems"
          :key="item.key"
          type="button"
          @click="selectTab(item.key)"
          class="flex items-center gap-3 px-3.5 py-3 rounded-2xl text-left border transition-all whitespace-nowrap lg:whitespace-normal shrink-0 cursor-pointer"
          :class="
            activeTab === item.key
              ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
              : 'bg-white text-slate-700 border-slate-200/80 hover:border-slate-300 hover:bg-slate-50'
          "
        >
          <div
            class="w-8 h-8 rounded-xl flex items-center justify-center shrink-0"
            :class="activeTab === item.key ? 'bg-white/15 text-white' : 'bg-slate-100 text-slate-500'"
          >
            <component :is="item.icon" class="w-4 h-4" />
          </div>
          <div class="min-w-0">
            <p class="text-xs font-bold truncate">{{ item.label }}</p>
            <p
              class="text-[11px] truncate hidden lg:block"
              :class="activeTab === item.key ? 'text-indigo-100' : 'text-slate-400'"
            >
              {{ item.desc }}
            </p>
          </div>
        </button>
      </div>
    </aside>

    <!-- Main Right Content Area -->
    <div class="flex-1 w-full min-w-0">
      <div v-if="loading && activeTab !== 'hardware'" class="card-surface p-6 animate-pulse space-y-4">
        <div class="h-6 bg-slate-100 rounded-lg w-1/3" />
        <div class="grid grid-cols-2 gap-4">
          <div class="h-12 bg-slate-100 rounded-xl" />
          <div class="h-12 bg-slate-100 rounded-xl" />
        </div>
      </div>

      <!-- TAB 1: PROFIL TOKO -->
      <form v-else-if="activeTab === 'profile'" @submit.prevent="save" class="card-surface p-6 space-y-5">
        <div class="border-b border-slate-100 pb-4">
          <h2 class="text-base font-bold text-slate-900">Profil & Identitas Toko</h2>
          <p class="text-xs text-slate-500 mt-0.5">Informasi ini tampil di sidebar aplikasi, header struk, laporan PDF, dan faktur pelanggan.</p>
        </div>

        <!-- Section Logo Toko (White-Label Branding) -->
        <div class="p-4 rounded-2xl bg-slate-50/80 border border-slate-200/80 flex flex-col sm:flex-row sm:items-center gap-4">
          <div class="w-20 h-20 rounded-2xl border border-slate-200 bg-white flex items-center justify-center overflow-hidden shrink-0 shadow-2xs p-1.5">
            <img
              v-if="displayedLogoUrl && !logoPreviewError"
              :src="displayedLogoUrl"
              :alt="form.store.name || 'Logo Toko'"
              class="w-full h-full object-contain"
              @error="logoPreviewError = true"
            />
            <div
              v-else
              class="w-full h-full rounded-xl bg-indigo-600 text-white font-bold text-xl tracking-tight flex items-center justify-center"
            >
              {{ storeInitials }}
            </div>
          </div>

          <div class="flex-1 min-w-0 space-y-2.5">
            <div>
              <h3 class="text-sm font-bold text-slate-900">Logo Toko</h3>
              <p class="text-xs text-slate-500 mt-0.5 leading-relaxed">
                Format PNG, JPG, atau WEBP (maks. 2 MB). Disarankan rasio 1:1 (persegi) dengan latar transparan. Logo akan tampil di sidebar aplikasi, layar PIN kasir, dan struk belanja.
              </p>
            </div>

            <div v-if="canUpdateSettings" class="flex flex-wrap items-center gap-2">
              <input
                ref="logoInputRef"
                type="file"
                accept="image/png,image/jpeg,image/webp"
                class="hidden"
                @change="handleLogoSelected"
              />
              <AppButton
                type="button"
                variant="secondary"
                size="sm"
                :loading="logoUploading"
                @click="triggerLogoPicker"
              >
                <Upload class="w-3.5 h-3.5" />
                <span>{{ form.store.logo_url ? 'Ganti Logo' : 'Unggah Logo' }}</span>
              </AppButton>

              <template v-if="form.store.logo_url">
                <AppButton
                  v-if="!showDeleteLogoConfirm"
                  type="button"
                  variant="ghost"
                  size="sm"
                  class="text-red-600 hover:bg-red-50 hover:text-red-700"
                  @click="showDeleteLogoConfirm = true"
                >
                  <Trash2 class="w-3.5 h-3.5" />
                  <span>Hapus Logo</span>
                </AppButton>
                <div
                  v-else
                  class="inline-flex items-center gap-2 px-2.5 py-1 rounded-xl bg-red-50 border border-red-200 text-xs"
                >
                  <span class="font-medium text-red-700">Hapus logo ini?</span>
                  <AppButton
                    type="button"
                    variant="danger"
                    size="sm"
                    :loading="logoDeleting"
                    @click="confirmDeleteLogo"
                  >
                    Ya, Hapus
                  </AppButton>
                  <button
                    type="button"
                    class="text-xs font-semibold text-slate-500 hover:text-slate-700 px-1 cursor-pointer"
                    @click="showDeleteLogoConfirm = false"
                  >
                    Batal
                  </button>
                </div>
              </template>
            </div>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Toko *</label>
            <input v-model="form.store.name" required class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Badan Usaha / Legal</label>
            <input v-model="form.store.legal_name" placeholder="Opsional (CV / PT / UD)" class="field-input" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nomor Telepon / WA</label>
            <input
              v-model="form.store.phone"
              type="tel"
              inputmode="numeric"
              maxlength="13"
              pattern="[0-9]*"
              placeholder="081234567890"
              class="field-input pos-num"
              @input="form.store.phone = sanitizePhoneEvent($event, 13)"
              @paste="form.store.phone = sanitizePhonePasteEvent($event, 13)"
            />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Zona Waktu</label>
            <select v-model="form.store.timezone" class="field-input">
              <option value="Asia/Jakarta">WIB (Asia/Jakarta)</option>
              <option value="Asia/Makassar">WITA (Asia/Makassar)</option>
              <option value="Asia/Jayapura">WIT (Asia/Jayapura)</option>
            </select>
          </div>
          <div class="md:col-span-2">
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alamat Lengkap</label>
            <textarea v-model="form.store.address" rows="3" placeholder="Alamat toko yang dicetak di struk..." class="field-input" />
          </div>
        </div>

        <!-- Section QRIS Statis (Self-Order Meja) -->
        <div class="pt-4 border-t border-slate-100 space-y-4">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <h3 class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <QrCode class="w-4 h-4 text-indigo-600" />
                <span>QRIS Statis (Self-Order Meja)</span>
              </h3>
              <p class="text-xs text-slate-500 mt-0.5 leading-relaxed">
                Izinkan pelanggan membayar pesanan QR meja via QRIS statis toko lalu mengunggah bukti transfer untuk diverifikasi manual oleh kasir sebelum masuk ke Dapur (KDS).
              </p>
            </div>
            <StatusBadge
              :status="form.store.self_order_qris_enabled && form.store.qris_image_url ? 'active' : 'inactive'"
              :label="form.store.self_order_qris_enabled && form.store.qris_image_url ? 'QRIS Aktif' : 'QRIS Nonaktif'"
            />
          </div>

          <div class="p-4 rounded-2xl bg-slate-50/80 border border-slate-200/80 space-y-4">
            <label
              class="flex items-start sm:items-center justify-between gap-3 p-3.5 rounded-xl border bg-white transition-colors"
              :class="
                form.store.qris_image_url
                  ? 'border-indigo-200 cursor-pointer'
                  : 'border-slate-200 opacity-75 cursor-not-allowed'
              "
            >
              <div class="min-w-0">
                <p class="text-xs font-bold text-slate-900">Aktifkan Pembayaran QRIS pada Menu Meja Pelanggan</p>
                <p class="text-[11px] text-slate-500 mt-0.5">
                  {{
                    form.store.qris_image_url
                      ? 'Aktifkan agar pelanggan dapat melakukan pemesanan mandiri via QR meja dengan pembayaran QRIS.'
                      : 'Unggah gambar QRIS toko terlebih dahulu sebelum mengaktifkan opsi ini.'
                  }}
                </p>
              </div>
              <input
                v-model="form.store.self_order_qris_enabled"
                type="checkbox"
                :disabled="!canUpdateSettings || !form.store.qris_image_url"
                class="w-4 h-4 accent-indigo-600 rounded shrink-0 mt-0.5 sm:mt-0"
              />
            </label>

            <div class="flex flex-col sm:flex-row sm:items-start gap-4">
              <div class="w-36 h-36 rounded-2xl border border-slate-200 bg-white flex items-center justify-center overflow-hidden shrink-0 shadow-2xs p-2">
                <img
                  v-if="displayedQrisUrl && !qrisPreviewError"
                  :src="displayedQrisUrl"
                  alt="QRIS Statis Toko"
                  class="w-full h-full object-contain"
                  @error="qrisPreviewError = true"
                />
                <div v-else class="text-center space-y-1.5 text-slate-400">
                  <QrCode class="w-8 h-8 mx-auto text-slate-300" />
                  <p class="text-[10px] font-semibold">Belum ada QRIS</p>
                </div>
              </div>

              <div class="flex-1 min-w-0 space-y-3">
                <div>
                  <h4 class="text-xs font-bold text-slate-800">Gambar QRIS Statis Toko</h4>
                  <p class="text-[11px] text-slate-500 mt-0.5 leading-relaxed">
                    Format PNG, JPG, atau WEBP (maks. 2 MB). Pastikan gambar QRIS tajam dan terbaca jelas agar mudah di-scan pelanggan dari galeri HP.
                  </p>
                </div>

                <div v-if="canUpdateSettings" class="flex flex-wrap items-center gap-2">
                  <input
                    ref="qrisInputRef"
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="hidden"
                    @change="handleQrisSelected"
                  />
                  <AppButton
                    type="button"
                    variant="secondary"
                    size="sm"
                    :loading="qrisUploading"
                    @click="triggerQrisPicker"
                  >
                    <Upload class="w-3.5 h-3.5" />
                    <span>{{ form.store.qris_image_url ? 'Ganti Gambar QRIS' : 'Unggah Gambar QRIS' }}</span>
                  </AppButton>

                  <template v-if="form.store.qris_image_url">
                    <AppButton
                      v-if="!showDeleteQrisConfirm"
                      type="button"
                      variant="ghost"
                      size="sm"
                      class="text-red-600 hover:bg-red-50 hover:text-red-700"
                      @click="showDeleteQrisConfirm = true"
                    >
                      <Trash2 class="w-3.5 h-3.5" />
                      <span>Hapus QRIS</span>
                    </AppButton>
                    <div
                      v-else
                      class="inline-flex items-center gap-2 px-2.5 py-1 rounded-xl bg-red-50 border border-red-200 text-xs"
                    >
                      <span class="font-medium text-red-700">Hapus gambar QRIS?</span>
                      <AppButton
                        type="button"
                        variant="danger"
                        size="sm"
                        :loading="qrisDeleting"
                        @click="confirmDeleteQris"
                      >
                        Ya, Hapus
                      </AppButton>
                      <button
                        type="button"
                        class="text-xs font-semibold text-slate-500 hover:text-slate-700 px-1 cursor-pointer"
                        @click="showDeleteQrisConfirm = false"
                      >
                        Batal
                      </button>
                    </div>
                  </template>
                </div>

                <div class="grid grid-cols-1 gap-3 pt-1">
                  <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Nama Merchant pada QRIS</label>
                    <input
                      v-model="form.store.qris_merchant_name"
                      :disabled="!canUpdateSettings"
                      maxlength="150"
                      placeholder="Contoh: Kopi Nusantara / PT Nusantara Jaya"
                      class="field-input bg-white"
                    />
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">Instruksi Pembayaran untuk Pelanggan (Opsional)</label>
                    <textarea
                      v-model="form.store.qris_instructions"
                      :disabled="!canUpdateSettings"
                      rows="2"
                      maxlength="1000"
                      placeholder="Contoh: Transfer sesuai total pesanan lalu unggah tangkapan layar bukti bayar agar pesanan langsung diproses dapur."
                      class="field-input bg-white"
                    />
                  </div>
                </div>

                <p class="text-[11px] text-indigo-700 bg-indigo-50/80 border border-indigo-100 rounded-xl px-3 py-2 flex items-start gap-2">
                  <ShieldCheck class="w-3.5 h-3.5 shrink-0 mt-0.5 text-indigo-600" />
                  <span>
                    Pesanan QRIS yang belum diverifikasi kasir tidak akan masuk ke layar Dapur (KDS) hingga kasir menekan <strong>Konfirmasi Lunas</strong>. Jangan lupa klik <strong>Simpan Profil Toko</strong> setelah mengubah toggle atau teks di atas.
                  </span>
                </p>
              </div>
            </div>
          </div>
        </div>

        <div v-if="canUpdateSettings" class="pt-3 border-t border-slate-100 flex justify-end">
          <AppButton type="submit" variant="primary" size="md" :loading="saving">
            <Save class="w-4 h-4" /> Simpan Profil Toko
          </AppButton>
        </div>
      </form>

      <!-- TAB 2: PAJAK & STRUK + LIVE MINI PREVIEW STRUK -->
      <form v-else-if="activeTab === 'tax_receipt'" @submit.prevent="save" class="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
        <div class="xl:col-span-7 card-surface p-6 space-y-6">
          <!-- Pajak -->
          <div class="space-y-4">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900">Pengaturan Pajak Transaksi</h2>
              <p class="text-xs text-slate-500 mt-0.5">Otomatis diterapkan pada layar kasir & perhitungan laporan penjualan.</p>
            </div>

            <label class="flex items-center justify-between p-3.5 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
              <div>
                <p class="text-xs font-bold text-slate-900">Aktifkan Pajak pada Transaksi</p>
                <p class="text-[11px] text-slate-500">Hitung pajak (mis. PPN / PB1) otomatis di keranjang POS.</p>
              </div>
              <input v-model="form.settings.tax.enabled" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
            </label>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Label Pajak</label>
                <input v-model="form.settings.tax.label" placeholder="PPN / PB1" class="field-input" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Tarif (%)</label>
                <input v-model.number="form.settings.tax.rate_percent" type="number" step="any" min="0" max="100" class="field-input pos-num" />
              </div>
              <div class="flex items-end">
                <label class="flex items-center justify-between w-full h-[42px] px-3 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
                  <span class="text-xs font-semibold text-slate-700">Inklusif Harga</span>
                  <input v-model="form.settings.tax.inclusive" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
                </label>
              </div>
            </div>
          </div>

          <!-- Struk -->
          <div class="space-y-4 pt-4 border-t border-slate-100">
            <div>
              <h3 class="text-base font-bold text-slate-900">Format Kertas & Teks Struk Thermal</h3>
              <p class="text-xs text-slate-500 mt-0.5">Perubahan langsung terlihat pada Live Preview di samping.</p>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Lebar Kertas Default</label>
                <select v-model="form.settings.receipt.paper_size" class="field-input">
                  <option value="58mm">58mm (Thermal Mini / Bluetooth)</option>
                  <option value="80mm">80mm (Thermal Kasir Desktop)</option>
                </select>
              </div>
              <div class="flex flex-col justify-end gap-2">
                <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                  <input v-model="form.settings.receipt.show_logo" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
                  Tampilkan badge / logo toko di header
                </label>
                <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                  <input v-model="form.settings.receipt.show_cashier" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
                  Tampilkan nama kasir pada struk
                </label>
              </div>
              <div class="sm:col-span-2">
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Teks Header Tambahan</label>
                <input v-model="form.settings.receipt.header_text" placeholder="Contoh: Buka Setiap Hari 08.00 - 21.00" class="field-input" />
              </div>
              <div class="sm:col-span-2">
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Teks Footer Struk</label>
                <textarea v-model="form.settings.receipt.footer_text" rows="2" placeholder="Contoh: Terima kasih atas kunjungan Anda! Barang yang dibeli dapat ditukar maks 3 hari." class="field-input" />
              </div>
            </div>
          </div>

          <div v-if="canUpdateSettings" class="pt-3 border-t border-slate-100 flex justify-end">
            <AppButton type="submit" variant="primary" size="md" :loading="saving">
              <Save class="w-4 h-4" /> Simpan Pajak & Struk
            </AppButton>
          </div>
        </div>

        <!-- LIVE MINI PREVIEW STRUK -->
        <div class="xl:col-span-5 card-surface p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500">Live Preview Struk</h3>
              <p class="text-[11px] text-slate-400">Simulasi ukuran {{ form.settings.receipt.paper_size }}</p>
            </div>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700">
              {{ form.settings.receipt.paper_size }}
            </span>
          </div>

          <div class="p-4 rounded-2xl bg-slate-100/90 flex justify-center overflow-x-auto">
            <div
              class="bg-white shadow-md border border-slate-200 rounded-sm p-4 font-mono text-[11px] text-slate-800 space-y-2 transition-all duration-200"
              :class="form.settings.receipt.paper_size === '80mm' ? 'w-[285px]' : 'w-[225px]'"
            >
              <div class="text-center space-y-0.5">
                <div v-if="form.settings.receipt.show_logo" class="flex justify-center mb-1.5">
                  <img
                    v-if="displayedLogoUrl && !logoPreviewError"
                    :src="displayedLogoUrl"
                    :alt="form.store.name || 'Logo Toko'"
                    class="max-h-12 mx-auto object-contain"
                  />
                  <div
                    v-else
                    class="w-8 h-8 rounded-lg bg-slate-900 text-white font-sans font-extrabold text-xs flex items-center justify-center mx-auto"
                  >
                    {{ storeInitials }}
                  </div>
                </div>
                <p class="font-bold text-xs uppercase">{{ form.store.name || 'NAMA TOKO ANDA' }}</p>
                <p v-if="form.store.address" class="text-[10px] text-slate-600 leading-tight">{{ form.store.address }}</p>
                <p v-if="form.store.phone" class="text-[10px] text-slate-600">Telp: {{ form.store.phone }}</p>
                <p v-if="form.settings.receipt.header_text" class="text-[10px] text-slate-700 pt-0.5">
                  {{ form.settings.receipt.header_text }}
                </p>
              </div>

              <div class="border-t border-dashed border-slate-400 my-1.5" />

              <div class="text-[10px] space-y-0.5 text-slate-600">
                <div class="flex justify-between"><span>No:</span><span>INV-20261214-001</span></div>
                <div v-if="form.settings.receipt.show_cashier" class="flex justify-between">
                  <span>Kasir:</span><span>{{ auth.user?.name || 'Kasir' }}</span>
                </div>
              </div>

              <div class="border-t border-dashed border-slate-400 my-1.5" />

              <div class="space-y-1.5">
                <div>
                  <p class="font-semibold">Kopi Susu Gula Aren</p>
                  <div class="flex justify-between text-[10px] text-slate-600 pos-num">
                    <span>2 x 22.500</span><span>45.000</span>
                  </div>
                </div>
                <div>
                  <p class="font-semibold">Croissant Butter</p>
                  <div class="flex justify-between text-[10px] text-slate-600 pos-num">
                    <span>1 x 20.000</span><span>20.000</span>
                  </div>
                </div>
              </div>

              <div class="border-t border-dashed border-slate-400 my-1.5" />

              <div class="space-y-0.5 text-[10px] pos-num">
                <div class="flex justify-between">
                  <span>Subtotal</span>
                  <span>{{ formatIDR(sampleSubtotal) }}</span>
                </div>
                <div v-if="form.settings.tax.enabled" class="flex justify-between">
                  <span>
                    {{ form.settings.tax.label || 'PPN' }} ({{ form.settings.tax.rate_percent }}%{{ form.settings.tax.inclusive ? ' incl' : '' }})
                  </span>
                  <span>{{ formatIDR(sampleTaxAmount) }}</span>
                </div>
                <div class="flex justify-between font-bold text-xs pt-1 border-t border-dashed border-slate-300 text-slate-950">
                  <span>TOTAL</span>
                  <span>{{ formatIDR(sampleGrandTotal) }}</span>
                </div>
                <div class="flex justify-between text-slate-600 pt-0.5">
                  <span>Tunai</span>
                  <span>{{ formatIDR(100000) }}</span>
                </div>
                <div class="flex justify-between text-slate-600">
                  <span>Kembali</span>
                  <span>{{ formatIDR(Math.max(0, 100000 - sampleGrandTotal)) }}</span>
                </div>
              </div>

              <div class="border-t border-dashed border-slate-400 my-1.5" />

              <p class="text-center text-[10px] text-slate-600 leading-snug">
                {{ form.settings.receipt.footer_text || 'Terima kasih telah berbelanja!' }}
              </p>
            </div>
          </div>
        </div>
      </form>

      <!-- TAB 3: JENIS USAHA & MODUL -->
      <form v-else-if="activeTab === 'modules'" @submit.prevent="save" class="card-surface p-6 space-y-6">
        <div class="flex items-start gap-2.5 border-b border-slate-100 pb-4">
          <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
            <Sparkles class="w-4 h-4" />
          </div>
          <div>
            <h2 class="text-base font-bold text-slate-900">Profil Jenis Usaha (Preset Sekali Klik)</h2>
            <p class="text-xs text-slate-500 mt-0.5">
              Aktifkan hanya modul yang relevan agar tampilan kasir tetap bersih, ringan, dan cepat digunakan.
            </p>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
          <button
            v-for="preset in businessPresets"
            :key="preset.key"
            type="button"
            :disabled="!canUpdateSettings || applyingPreset !== null"
            @click="applyPreset(preset.key)"
            class="text-left p-4 rounded-2xl border border-slate-200/90 hover:border-indigo-400 hover:bg-indigo-50/40 transition-all disabled:opacity-60 cursor-pointer"
          >
            <div class="flex items-center gap-2.5 text-sm font-bold text-slate-900">
              <div class="w-8 h-8 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
                <component :is="preset.icon" class="w-4 h-4" />
              </div>
              <span>{{ preset.title }}</span>
            </div>
            <p class="text-xs text-slate-500 mt-2 leading-relaxed">{{ preset.desc }}</p>
            <p v-if="applyingPreset === preset.key" class="text-[11px] text-indigo-600 font-bold mt-2">Menerapkan preset...</p>
          </button>
        </div>

        <div class="pt-4 border-t border-slate-100 space-y-3">
          <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Kontrol Modul Manual</p>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <label class="flex items-start gap-3 p-4 rounded-2xl border border-slate-200/90 cursor-pointer hover:bg-slate-50/80">
              <input v-model="form.settings.modules.retail_fashion" type="checkbox" class="mt-0.5 w-4 h-4 accent-indigo-600 rounded" />
              <div>
                <p class="text-sm font-bold text-slate-900">Retail & Fashion</p>
                <p class="text-xs text-slate-500 mt-0.5">Generator matriks ukuran/warna & pemilih varian cepat di POS.</p>
              </div>
            </label>
            <label class="flex items-start gap-3 p-4 rounded-2xl border border-slate-200/90 cursor-pointer hover:bg-slate-50/80">
              <input v-model="form.settings.modules.cafe_restaurant" type="checkbox" class="mt-0.5 w-4 h-4 accent-indigo-600 rounded" />
              <div>
                <p class="text-sm font-bold text-slate-900">Cafe & Restoran</p>
                <p class="text-xs text-slate-500 mt-0.5">Denah meja, dine-in/takeaway, topping, dan papan dapur (KDS).</p>
              </div>
            </label>
            <label class="flex items-start gap-3 p-4 rounded-2xl border border-slate-200/90 cursor-pointer hover:bg-slate-50/80">
              <input v-model="form.settings.modules.grocery_minimarket" type="checkbox" class="mt-0.5 w-4 h-4 accent-indigo-600 rounded" />
              <div>
                <p class="text-sm font-bold text-slate-900">Grocery & Minimarket</p>
                <p class="text-xs text-slate-500 mt-0.5">Multi-satuan (pcs/pack/dus) dan harga bertingkat grosir otomatis.</p>
              </div>
            </label>
            <label class="flex items-start gap-3 p-4 rounded-2xl border border-slate-200/90 cursor-pointer hover:bg-slate-50/80">
              <input v-model="form.settings.modules.service_business" type="checkbox" class="mt-0.5 w-4 h-4 accent-indigo-600 rounded" />
              <div>
                <p class="text-sm font-bold text-slate-900">Usaha Jasa</p>
                <p class="text-xs text-slate-500 mt-0.5">Item jasa non-stok, penugasan staf/teknisi, dan riwayat layanan.</p>
              </div>
            </label>
          </div>
        </div>

        <div v-if="canUpdateSettings" class="pt-3 border-t border-slate-100 flex justify-end">
          <AppButton type="submit" variant="primary" size="md" :loading="saving">
            <Save class="w-4 h-4" /> Simpan Pengaturan Modul
          </AppButton>
        </div>
      </form>

      <!-- TAB 4: CABANG & KARYAWAN (RBAC) -->
      <div v-else-if="activeTab === 'team'" class="space-y-6">
        <!-- Cabang -->
        <section v-if="canManageBranches" class="card-surface overflow-hidden">
          <div class="p-5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2.5">
              <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
                <Building2 class="w-4 h-4" />
              </div>
              <div>
                <h2 class="text-sm font-bold text-slate-900">Daftar Cabang Toko</h2>
                <p class="text-xs text-slate-500">Setiap cabang memiliki stok, transaksi, dan shift kasir terpisah.</p>
              </div>
            </div>
            <AppButton variant="primary" size="sm" @click="openCreateBranch">
              <Plus class="w-3.5 h-3.5" /> Tambah Cabang
            </AppButton>
          </div>

          <div v-if="loadingTeam" class="p-6 text-center text-xs text-slate-400">Memuat data cabang...</div>
          <div v-else class="divide-y divide-slate-100">
            <div v-for="b in branches" :key="b.id" class="p-4 flex items-center justify-between gap-3 hover:bg-slate-50/70">
              <div>
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="font-mono text-xs font-bold text-indigo-600">{{ b.code }}</span>
                  <p class="text-sm font-bold text-slate-900">{{ b.name }}</p>
                  <span v-if="b.is_main" class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-[10px] font-bold">UTAMA</span>
                  <StatusBadge :status="b.is_active ? 'active' : 'inactive'" />
                </div>
                <p class="text-xs text-slate-500 mt-0.5">{{ b.address || 'Alamat belum diisi' }} <span v-if="b.phone">• {{ b.phone }}</span></p>
              </div>
              <button
                type="button"
                @click="openEditBranch(b)"
                class="p-2 rounded-lg text-slate-500 hover:bg-indigo-50 hover:text-indigo-600 cursor-pointer"
                title="Edit Cabang"
              >
                <Pencil class="w-4 h-4" />
              </button>
            </div>
          </div>
        </section>

        <!-- Karyawan & RBAC -->
        <section v-if="canManageUsers" class="card-surface overflow-hidden">
          <div class="p-5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2.5">
              <div class="w-9 h-9 rounded-xl bg-green-50 text-green-600 flex items-center justify-center">
                <Users class="w-4 h-4" />
              </div>
              <div>
                <h2 class="text-sm font-bold text-slate-900">Karyawan & Hak Akses (RBAC)</h2>
                <p class="text-xs text-slate-500">Atur akun Owner, Admin, dan Kasir beserta PIN Supervisor untuk otorisasi void/retur.</p>
              </div>
            </div>
            <AppButton variant="primary" size="sm" @click="openCreateUser">
              <Plus class="w-3.5 h-3.5" /> Tambah Karyawan
            </AppButton>
          </div>

          <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
              <thead class="bg-slate-50/80 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
                <tr>
                  <th class="px-4 py-3 font-semibold">Karyawan</th>
                  <th class="px-4 py-3 font-semibold">Role</th>
                  <th class="px-4 py-3 font-semibold">Cabang</th>
                  <th class="px-4 py-3 font-semibold">PIN Kasir</th>
                  <th class="px-4 py-3 font-semibold">Status</th>
                  <th class="px-4 py-3 font-semibold text-right">Aksi</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="u in users" :key="u.id" class="hover:bg-slate-50/70">
                  <td class="px-4 py-3">
                    <p class="font-semibold text-slate-900">{{ u.name }}</p>
                    <p class="text-xs text-slate-500">{{ u.email }} <span v-if="u.phone">• {{ u.phone }}</span></p>
                  </td>
                  <td class="px-4 py-3">
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-indigo-50 text-indigo-700 capitalize">
                      {{ u.roles?.[0]?.label || u.roles?.[0]?.name || '—' }}
                    </span>
                  </td>
                  <td class="px-4 py-3 text-xs text-slate-600">{{ u.branch?.name || '—' }}</td>
                  <td class="px-4 py-3 whitespace-nowrap">
                    <span
                      v-if="u.has_pin"
                      class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-green-50 text-green-700 border border-green-200/80"
                    >
                      <KeyRound class="w-3 h-3" />
                      {{ u.roles?.[0]?.name === 'owner' ? 'PIN Supervisor' : 'PIN Aktif' }}
                    </span>
                    <span
                      v-else
                      class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-slate-100 text-slate-500 border border-slate-200"
                    >
                      Belum Ada PIN
                    </span>
                  </td>
                  <td class="px-4 py-3">
                    <StatusBadge :status="u.is_active ? 'active' : 'inactive'" />
                  </td>
                  <td class="px-4 py-3 text-right">
                    <button
                      type="button"
                      @click="openEditUser(u)"
                      class="p-2 rounded-lg text-slate-500 hover:bg-indigo-50 hover:text-indigo-600 cursor-pointer"
                      title="Edit Karyawan"
                    >
                      <Pencil class="w-4 h-4" />
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </div>

      <!-- TAB 5: PERANGKAT KERAS -->
      <HardwareSettingsView v-else-if="activeTab === 'hardware'" />
    </div>

    <!-- Drawer Cabang -->
    <SlideOverDrawer
      :show="showBranchDrawer"
      :title="editingBranch ? 'Edit Cabang' : 'Tambah Cabang Baru'"
      width="md"
      @close="showBranchDrawer = false"
    >
      <form id="branch-form" @submit.prevent="saveBranch" class="space-y-4">
        <div v-if="!editingBranch">
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kode Cabang *</label>
          <input v-model="branchForm.code" required placeholder="CBG-02" class="field-input font-mono uppercase" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Cabang *</label>
          <input v-model="branchForm.name" required placeholder="Cabang Selatan" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Telepon</label>
          <input
            v-model="branchForm.phone"
            type="tel"
            inputmode="numeric"
            maxlength="13"
            pattern="[0-9]*"
            placeholder="081234567890"
            class="field-input pos-num"
            @input="branchForm.phone = sanitizePhoneEvent($event, 13)"
            @paste="branchForm.phone = sanitizePhonePasteEvent($event, 13)"
          />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alamat</label>
          <textarea v-model="branchForm.address" rows="2" class="field-input" />
        </div>
        <label v-if="editingBranch" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
          <span class="text-xs font-semibold text-slate-700">Cabang Aktif</span>
          <input v-model="branchForm.is_active" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
        </label>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showBranchDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="branch-form" variant="primary" :loading="branchSaving">Simpan Cabang</AppButton>
        </div>
      </template>
    </SlideOverDrawer>

    <!-- Drawer Karyawan -->
    <SlideOverDrawer
      :show="showUserDrawer"
      :title="editingUser ? 'Edit Karyawan' : 'Tambah Karyawan Baru'"
      width="md"
      @close="showUserDrawer = false"
    >
      <form id="user-form" @submit.prevent="saveUser" class="space-y-4">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Lengkap *</label>
          <input v-model="userForm.name" required placeholder="Contoh: Rina Kasir" class="field-input" />
        </div>
        <div v-if="!editingUser">
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Email Login *</label>
          <input v-model="userForm.email" type="email" required placeholder="rina@toko.id" class="field-input" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">No. HP</label>
          <input
            v-model="userForm.phone"
            type="tel"
            inputmode="numeric"
            maxlength="13"
            pattern="[0-9]*"
            placeholder="081234567890"
            class="field-input pos-num"
            @input="userForm.phone = sanitizePhoneEvent($event, 13)"
            @paste="userForm.phone = sanitizePhonePasteEvent($event, 13)"
          />
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Role (Hak Akses) *</label>
            <select v-model="userForm.role" required class="field-input">
              <option value="cashier">Kasir</option>
              <option value="admin">Admin / Supervisor</option>
              <option value="owner">Owner</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Cabang *</label>
            <select v-model="userForm.branch_id" required class="field-input">
              <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
            </select>
          </div>
        </div>
        <template v-if="!editingUser">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Password *</label>
            <input v-model="userForm.password" type="password" minlength="8" required placeholder="Minimal 8 karakter" class="field-input" />
          </div>
        </template>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">
            {{ userForm.role === 'owner' ? 'PIN Supervisor' : 'PIN Kasir / Admin' }}
            (4–6 digit angka{{ editingUser ? ' — isi untuk atur/reset' : ', Opsional' }})
          </label>
          <div class="relative">
            <KeyRound class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
            <input
              v-model="userForm.pin"
              type="password"
              inputmode="numeric"
              pattern="[0-9]{4,6}"
              minlength="4"
              maxlength="6"
              :disabled="userForm.clear_pin"
              :placeholder="
                editingUser
                  ? 'Kosongkan jika tidak mengubah PIN'
                  : userForm.role === 'owner'
                    ? 'Contoh: 123456 (khusus otorisasi void & retur)'
                    : 'Contoh: 654321 (login cepat kasir)'
              "
              class="field-input pl-11 pr-4 pos-num disabled:bg-slate-100 disabled:text-slate-400"
            />
          </div>
          <p
            class="text-[11px] mt-1 leading-snug"
            :class="userForm.role === 'owner' ? 'text-amber-700 font-medium' : 'text-slate-500'"
          >
            {{
              userForm.role === 'owner'
                ? 'Hanya digunakan sebagai PIN Otorisasi Supervisor (Void & Retur), bukan untuk login PIN.'
                : 'Digunakan untuk Quick PIN Login kasir.'
            }}
          </p>
        </div>

        <label
          v-if="editingUser?.has_pin"
          class="flex items-center justify-between px-3.5 py-2.5 rounded-xl border border-amber-200 bg-amber-50/70 cursor-pointer"
        >
          <span class="text-xs font-semibold text-amber-900">
            {{ userForm.role === 'owner' ? 'Hapus PIN Supervisor akun ini' : 'Hapus PIN staf ini (nonaktifkan PIN Login)' }}
          </span>
          <input v-model="userForm.clear_pin" type="checkbox" class="w-4 h-4 accent-amber-600 rounded" />
        </label>

        <label v-if="editingUser" class="flex items-center justify-between px-3.5 py-2.5 rounded-xl border border-slate-200 bg-slate-50/70 cursor-pointer">
          <span class="text-xs font-semibold text-slate-700">Akun Aktif</span>
          <input v-model="userForm.is_active" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
        </label>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showUserDrawer = false">Batal</AppButton>
          <AppButton type="submit" form="user-form" variant="primary" :loading="userSaving">Simpan Karyawan</AppButton>
        </div>
      </template>
    </SlideOverDrawer>
  </div>
</template>
