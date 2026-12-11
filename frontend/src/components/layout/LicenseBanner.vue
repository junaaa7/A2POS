<script setup lang="ts">
import { computed } from 'vue';
import { AlertTriangle, ShieldAlert, KeyRound, Download, Loader2 } from 'lucide-vue-next';
import { useLicenseStore } from '../../stores/license';
import { useAuthStore } from '../../stores/auth';

const license = useLicenseStore();
const auth = useAuthStore();

const isOwner = computed(() => auth.user?.roles?.includes('owner') ?? false);
</script>

<template>
  <template v-if="!license.isSuperAdmin && auth.isAuthenticated">
    <!-- Mode Terbatas / Kedaluwarsa / Ditangguhkan -->
    <div
      v-if="license.isReadOnlyMode"
      class="bg-red-50 border-b border-red-200 px-4 lg:px-8 py-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs text-red-900"
    >
      <div class="flex items-center gap-2">
        <ShieldAlert class="w-4 h-4 text-red-600 shrink-0" />
        <span>
          <strong>Mode Terbatas (Baca Saja):</strong>
          <template v-if="isOwner">
            {{ license.statusMessage || 'Lisensi toko telah berakhir atau tidak aktif. Data Anda tetap aman dan dapat diunduh.' }}
          </template>
          <template v-else>
            Lisensi toko telah berakhir atau tidak aktif. Silakan hubungi Pemilik Toko (Owner) untuk memperpanjang masa aktif lisensi.
          </template>
        </span>
      </div>
      <div v-if="isOwner" class="flex items-center gap-2 shrink-0">
        <button
          type="button"
          :disabled="license.downloadingBackup"
          @click="license.downloadBackup()"
          class="px-3 py-1.5 rounded-lg border border-red-300 bg-white hover:bg-red-50 text-red-700 font-semibold inline-flex items-center gap-1.5 cursor-pointer"
        >
          <Loader2 v-if="license.downloadingBackup" class="w-3.5 h-3.5 animate-spin" />
          <Download v-else class="w-3.5 h-3.5" />
          <span>Unduh Backup (.zip)</span>
        </button>
        <RouterLink
          to="/settings/license"
          class="px-3 py-1.5 rounded-lg bg-red-600 hover:bg-red-700 text-white font-semibold inline-flex items-center gap-1.5"
        >
          <KeyRound class="w-3.5 h-3.5" />
          <span>Kelola Lisensi</span>
        </RouterLink>
      </div>
    </div>

    <!-- Peringatan Segera Berakhir / Offline Grace <= 2 Hari -->
    <div
      v-else-if="license.isExpiringSoon"
      class="bg-amber-50 border-b border-amber-200 px-4 lg:px-8 py-2 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs text-amber-900"
    >
      <div class="flex items-center gap-2">
        <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0" />
        <span v-if="license.daysRemaining !== null && license.daysRemaining <= 7">
          Masa berlaku lisensi toko Anda tersisa <strong>{{ license.daysRemaining }} hari</strong>.
          <template v-if="isOwner">Segera perpanjang agar operasional tidak terhenti.</template>
          <template v-else>Silakan hubungi Pemilik Toko (Owner) untuk memperpanjang masa aktif lisensi.</template>
        </span>
        <span v-else>
          Masa tenggang offline tersisa <strong>{{ license.graceDaysRemaining }} hari</strong>. Pastikan perangkat terhubung ke internet untuk validasi ulang otomatis.
        </span>
      </div>
      <RouterLink
        v-if="isOwner"
        to="/settings/license"
        class="px-3 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white font-semibold self-start sm:self-auto"
      >
        Kelola Lisensi
      </RouterLink>
    </div>
  </template>
</template>
