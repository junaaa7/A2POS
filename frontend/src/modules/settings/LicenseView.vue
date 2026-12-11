<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  KeyRound,
  ShieldCheck,
  ShieldAlert,
  RefreshCw,
  Download,
  HardDrive,
  Laptop,
  Monitor,
  Smartphone,
  Unlink,
  CalendarClock,
  WifiOff,
  CheckCircle2,
  AlertTriangle,
} from 'lucide-vue-next';
import { useLicenseStore, type LicenseActivationItem } from '../../stores/license';
import { useAuthStore } from '../../stores/auth';
import { useSyncStore } from '../../stores/sync';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const license = useLicenseStore();
const auth = useAuthStore();
const sync = useSyncStore();
const toast = useToast();

const licenseKeyInput = ref('');
const unbindTarget = ref<LicenseActivationItem | null>(null);

const isOwner = computed(() => auth.user?.roles?.includes('owner') ?? false);
const canActivate = computed(() => isOwner.value);
const canBackup = computed(() => isOwner.value);

function isMobilePlatform(platform: string | null | undefined): boolean {
  const p = (platform || '').toLowerCase();
  return p.includes('android') || p.includes('ios') || p.includes('mobile');
}

const formatShortDateTime = (raw: string | null | undefined) => {
  if (!raw) return '—';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
};

async function confirmUnbindDevice() {
  if (!unbindTarget.value || !isOwner.value) return;
  try {
    const targetName = unbindTarget.value.device_name;
    await license.unbindDevice(unbindTarget.value.id);
    unbindTarget.value = null;
    toast.success(`Perangkat "${targetName}" berhasil dilepas. Slot kuota kini tersedia kembali.`);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal melepas perangkat dari lisensi.');
  }
}

const displayLicense = computed(() => license.serverSummary ?? license.payload ?? auth.user?.license ?? null);

const devicePercent = computed(() => {
  const max = Math.max(1, Number(displayLicense.value?.max_devices ?? 1));
  const used = Number(displayLicense.value?.active_devices ?? 0);
  return Math.min(100, Math.round((used / max) * 100));
});

const validityPercent = computed(() => {
  if (!displayLicense.value?.expires_at) return 100;
  const rem = license.daysRemaining ?? 0;
  if (rem <= 0) return 0;
  return Math.min(100, Math.round((rem / 365) * 100));
});

const statusKey = computed(() => {
  const s = license.status;
  if (s === 'valid' && displayLicense.value?.status === 'active') return 'active';
  if (s === 'expired') return 'expired';
  if (s === 'suspended') return 'suspended';
  if (s === 'revoked') return 'revoked';
  return 'pending';
});

const statusCustomLabel = computed(() => {
  const s = license.status;
  if (s === 'valid' && displayLicense.value?.status === 'active') return 'Aktif & Terverifikasi';
  if (s === 'device_not_bound') return 'Perangkat Belum Terikat';
  if (s === 'grace_expired') return 'Masa Tenggang Offline Habis';
  if (s === 'expired') return 'Kedaluwarsa (Mode Baca)';
  if (s === 'suspended') return 'Ditangguhkan';
  if (s === 'revoked') return 'Dicabut';
  return 'Belum Diaktivasi';
});

const formatDate = (raw: string | null | undefined) => {
  if (!raw) return 'Seumur Hidup (Lifetime)';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'long',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
};

async function handleActivate() {
  if (!canActivate.value || !licenseKeyInput.value.trim()) return;
  try {
    await license.activate(licenseKeyInput.value);
    licenseKeyInput.value = '';
    toast.success('Lisensi diaktivasi pada perangkat ini & ditandatangani secara lokal (Ed25519).');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengaktivasi license key.');
  }
}

async function handleValidate() {
  if (!sync.isOnline) {
    toast.warning('Validasi ulang membutuhkan koneksi internet.');
    return;
  }
  try {
    await license.validateOnline(false);
    await license.fetchServerStatus();
    if (license.signatureVerified) {
      toast.success(license.statusMessage || 'Status lisensi diperbarui dari server.');
    } else {
      toast.warning(license.statusMessage || 'Lisensi membutuhkan perhatian.');
    }
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memvalidasi lisensi ke server.');
  }
}

async function handleDownloadBackup() {
  if (!canBackup.value) return;
  try {
    await license.downloadBackup();
    toast.success('File cadangan data toko (.zip) berhasil diunduh.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengunduh cadangan data.');
  }
}

onMounted(async () => {
  await license.hydrateAndVerify();
  if (sync.isOnline) {
    await license.fetchServerStatus();
  }
});
</script>

<template>
  <div class="space-y-6">
    <!-- Active License Premium Card -->
    <section class="card-surface overflow-hidden">
      <div
        class="p-6 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4"
        :class="license.isReadOnlyMode ? 'bg-red-50/40' : 'bg-gradient-to-r from-indigo-50/70 via-white to-white'"
      >
        <div class="flex items-start gap-4">
          <div
            class="w-12 h-12 rounded-2xl flex items-center justify-center shrink-0"
            :class="license.isReadOnlyMode ? 'bg-red-100 text-red-600' : 'bg-indigo-600 text-white shadow-sm'"
          >
            <ShieldAlert v-if="license.isReadOnlyMode" class="w-6 h-6" />
            <ShieldCheck v-else class="w-6 h-6" />
          </div>
          <div>
            <div class="flex flex-wrap items-center gap-2">
              <h2 class="text-lg font-bold text-slate-900">
                {{ displayLicense?.plan_name || 'Belum Berlisensi' }}
              </h2>
              <StatusBadge :status="statusKey" :label="statusCustomLabel" />
              <span
                v-if="license.signatureVerified"
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-green-100 text-green-800 border border-green-200"
              >
                <CheckCircle2 class="w-3 h-3" /> Ed25519 Verified
              </span>
            </div>
            <p class="text-xs font-mono text-slate-600 mt-1">
              {{ displayLicense?.license_key || 'Masukkan license key komersial untuk mengaktifkan perangkat ini.' }}
            </p>
          </div>
        </div>

        <AppButton
          variant="secondary"
          size="md"
          :loading="license.loading"
          :disabled="!sync.isOnline"
          @click="handleValidate"
        >
          <RefreshCw class="w-4 h-4" /> Validasi Online
        </AppButton>
      </div>

      <div class="p-6 space-y-6">
        <!-- Progress & Metadata Cards -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <!-- Masa Berlaku -->
          <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200/80 space-y-2.5">
            <div class="flex items-center justify-between text-xs text-slate-500">
              <span class="inline-flex items-center gap-1.5 font-semibold"><CalendarClock class="w-3.5 h-3.5 text-indigo-600" /> Masa Berlaku</span>
              <span class="uppercase font-bold text-[11px] text-indigo-700">{{ displayLicense?.type || 'none' }}</span>
            </div>
            <p class="text-sm font-bold text-slate-900 pos-num">{{ formatDate(displayLicense?.expires_at) }}</p>
            <div class="w-full h-2 rounded-full bg-slate-200/80 overflow-hidden">
              <div
                class="h-full rounded-full transition-all"
                :class="validityPercent > 20 ? 'bg-green-500' : validityPercent > 0 ? 'bg-amber-500' : 'bg-red-500'"
                :style="{ width: `${validityPercent}%` }"
              />
            </div>
            <p class="text-[11px] text-slate-500 pos-num">
              {{ license.daysRemaining !== null ? `Sisa ${license.daysRemaining} hari aktif` : 'Tanpa batas waktu (Lifetime)' }}
            </p>
          </div>

          <!-- Kuota Perangkat -->
          <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200/80 space-y-2.5">
            <div class="flex items-center justify-between text-xs text-slate-500">
              <span class="inline-flex items-center gap-1.5 font-semibold"><Laptop class="w-3.5 h-3.5 text-indigo-600" /> Kuota Perangkat</span>
              <span class="font-bold text-slate-800 pos-num">{{ devicePercent }}%</span>
            </div>
            <p class="text-sm font-bold text-slate-900 pos-num">
              {{ displayLicense?.active_devices ?? 0 }} / {{ displayLicense?.max_devices ?? 0 }} Perangkat Terikat
            </p>
            <div class="w-full h-2 rounded-full bg-slate-200/80 overflow-hidden">
              <div
                class="h-full rounded-full transition-all"
                :class="devicePercent >= 100 ? 'bg-amber-500' : 'bg-indigo-600'"
                :style="{ width: `${devicePercent}%` }"
              />
            </div>
            <p class="text-[11px] text-slate-500 font-mono truncate" :title="license.deviceFingerprint">
              FP: {{ license.deviceFingerprint ? license.deviceFingerprint.slice(0, 18) + '...' : '—' }}
            </p>
          </div>

          <!-- Offline Grace -->
          <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200/80 space-y-2.5">
            <div class="flex items-center justify-between text-xs text-slate-500">
              <span class="inline-flex items-center gap-1.5 font-semibold"><WifiOff class="w-3.5 h-3.5 text-indigo-600" /> Mode Offline Grace</span>
              <span
                class="text-[11px] font-bold"
                :class="license.signatureVerified ? 'text-green-700' : 'text-amber-700'"
              >
                {{ license.signatureVerified ? 'Siap Offline' : 'Perlu Aktivasi' }}
              </span>
            </div>
            <p class="text-sm font-bold text-slate-900 pos-num">
              {{ displayLicense?.offline_grace_days ?? 7 }} Hari Toleransi Offline
            </p>
            <p class="text-[11px] text-slate-500 leading-relaxed">
              Valid hingga:
              <strong class="text-slate-700">
                {{ license.payload?.offline_grace_until ? formatDate(license.payload.offline_grace_until) : 'Belum diikat' }}
              </strong>
            </p>
          </div>
        </div>

        <!-- Form Aktivasi / Perbarui License Key -->
        <form
          v-if="canActivate"
          @submit.prevent="handleActivate"
          class="pt-5 border-t border-slate-100 space-y-3"
        >
          <div>
            <h3 class="text-sm font-bold text-slate-900">Aktivasi / Perbarui License Key</h3>
            <p class="text-xs text-slate-500 mt-0.5">
              Perangkat ini otomatis terikat saat Anda login. Gunakan kolom di bawah hanya jika Anda ingin memasukkan License Key baru dari tim A2POS.
            </p>
          </div>
          <div class="flex flex-col sm:flex-row gap-2.5 max-w-2xl">
            <input
              v-model="licenseKeyInput"
              type="text"
              required
              placeholder="A2POS-XXXX-XXXX-XXXX-XXXX"
              class="field-input flex-1 h-11 font-mono uppercase tracking-wider text-sm"
            />
            <AppButton
              type="submit"
              variant="primary"
              size="lg"
              :loading="license.loading"
              :disabled="!sync.isOnline"
            >
              <KeyRound class="w-4 h-4" /> Aktivasi Lisensi
            </AppButton>
          </div>
        </form>
      </div>
    </section>

    <!-- Perangkat Terikat pada Lisensi Ini (Khusus Owner) -->
    <section v-if="isOwner" class="card-surface overflow-hidden">
      <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h3 class="text-base font-bold text-slate-900">Perangkat Terikat pada Lisensi Ini</h3>
          <p class="text-xs text-slate-500 mt-0.5">
            Admin dan Kasir hanya dapat masuk dari perangkat yang sudah diaktifkan oleh Pemilik Toko. Lepas perangkat lama jika sudah tidak digunakan.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <span class="px-3 py-1 rounded-full text-xs font-bold bg-indigo-50 text-indigo-700 border border-indigo-200/80 pos-num">
            {{ displayLicense?.active_devices ?? license.activations.length }} / {{ displayLicense?.max_devices ?? 0 }} Perangkat
          </span>
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="!sync.isOnline || license.loading"
            @click="license.fetchServerStatus()"
          >
            <RefreshCw class="w-3.5 h-3.5" /> Segarkan
          </AppButton>
        </div>
      </div>

      <div v-if="license.activations.length === 0" class="p-8 text-center text-xs text-slate-400">
        Belum ada perangkat yang terikat pada lisensi ini.
      </div>

      <ul v-else class="divide-y divide-slate-100">
        <li
          v-for="act in license.activations"
          :key="act.id"
          class="px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:bg-slate-50/70 transition-colors"
        >
          <div class="flex items-start gap-3.5 min-w-0">
            <div
              class="w-10 h-10 rounded-xl flex items-center justify-center shrink-0"
              :class="act.is_current_device ? 'bg-green-50 text-green-600 border border-green-200/80' : 'bg-slate-100 text-slate-600'"
            >
              <Smartphone v-if="isMobilePlatform(act.platform)" class="w-5 h-5" />
              <Monitor v-else class="w-5 h-5" />
            </div>
            <div class="min-w-0">
              <div class="flex items-center gap-2 flex-wrap">
                <p class="text-sm font-bold text-slate-900 truncate">{{ act.device_name }}</p>
                <span
                  v-if="act.is_current_device"
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-green-100 text-green-800 border border-green-200"
                >
                  Perangkat Ini
                </span>
              </div>
              <p class="text-[11px] font-mono text-slate-400 mt-0.5 truncate" :title="act.device_fingerprint">
                FP: {{ act.device_fingerprint.slice(0, 22) }}{{ act.device_fingerprint.length > 22 ? '...' : '' }}
              </p>
              <p class="text-[11px] text-slate-500 mt-0.5 pos-num">
                Terakhir aktif: {{ formatShortDateTime(act.last_validated_at || act.activated_at) }}
              </p>
            </div>
          </div>

          <button
            type="button"
            :disabled="!sync.isOnline || license.unbindingId === act.id"
            @click="unbindTarget = act"
            class="px-3 py-2 rounded-xl border border-red-200 bg-red-50/70 hover:bg-red-100/80 text-red-700 text-xs font-semibold inline-flex items-center justify-center gap-1.5 self-start sm:self-center transition-colors disabled:opacity-40 cursor-pointer shrink-0"
          >
            <Unlink class="w-3.5 h-3.5" />
            <span>Lepas Perangkat</span>
          </button>
        </li>
      </ul>
    </section>

    <!-- Backup Data Toko (Selalu Tersedia Bahkan Saat Expired!) -->
    <section
      v-if="canBackup"
      class="card-surface p-6 border-2 border-green-200/80 bg-gradient-to-r from-green-50/50 via-white to-white flex flex-col sm:flex-row sm:items-center justify-between gap-4"
    >
      <div class="flex items-start gap-4">
        <div class="w-12 h-12 rounded-2xl bg-green-100 text-green-700 flex items-center justify-center shrink-0">
          <HardDrive class="w-6 h-6" />
        </div>
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h3 class="text-base font-bold text-slate-900">Cadangan & Ekspor Penuh Data Toko</h3>
            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-green-100 text-green-800">SELALU AKTIF</span>
          </div>
          <p class="text-xs text-slate-600 mt-1 max-w-xl leading-relaxed">
            Seluruh data bisnis sepenuhnya milik Anda. Unduh arsip ZIP lengkap berisi profil toko, katalog produk, pelanggan, supplier, riwayat transaksi, dan pengeluaran kapan saja — bahkan ketika masa lisensi berakhir.
          </p>
        </div>
      </div>

      <AppButton
        variant="success"
        size="lg"
        :loading="license.downloadingBackup"
        :disabled="!sync.isOnline"
        @click="handleDownloadBackup"
      >
        <Download class="w-4 h-4" /> Unduh Full Backup (.zip)
      </AppButton>
    </section>

    <!-- Modal Konfirmasi Lepas Perangkat -->
    <Teleport to="body">
      <div
        v-if="unbindTarget"
        @click.self="unbindTarget = null"
        class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl border border-slate-200 space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-red-50 text-red-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Lepas Perangkat Ini?</h3>
              <p class="text-xs font-semibold text-slate-700 mt-1">{{ unbindTarget.device_name }}</p>
              <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                Lepas perangkat ini dari lisensi? Staf di perangkat tersebut tidak akan bisa login lagi sampai diaktifkan ulang oleh Owner.
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <AppButton variant="secondary" size="sm" @click="unbindTarget = null">Batal</AppButton>
            <AppButton
              variant="danger"
              size="sm"
              :loading="license.unbindingId === unbindTarget.id"
              @click="confirmUnbindDevice"
            >
              <Unlink class="w-3.5 h-3.5" /> Ya, Lepas Perangkat
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
