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
  CalendarClock,
  WifiOff,
  CheckCircle2,
} from 'lucide-vue-next';
import { useLicenseStore } from '../../stores/license';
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

const canActivate = computed(
  () => auth.can('settings.update') || auth.user?.roles.some((r) => ['owner', 'admin'].includes(r))
);
const canBackup = computed(() => auth.can('reports.view') || auth.can('settings.view'));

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
  if (!licenseKeyInput.value.trim()) return;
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
              Masukkan license key komersial A2POS untuk mengikat perangkat ini dan menerbitkan token Ed25519 offline.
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
  </div>
</template>
