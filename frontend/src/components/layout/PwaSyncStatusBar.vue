<script setup lang="ts">
import { computed } from 'vue';
import { Wifi, WifiOff, RefreshCw, Download, Sparkles, X, CheckCircle2, CloudUpload } from 'lucide-vue-next';
import { useSyncStore } from '../../stores/sync';
import { useAuthStore } from '../../stores/auth';

const sync = useSyncStore();
const auth = useAuthStore();

const queueBadgeCount = computed(() => sync.pendingCount + sync.failedCount);
</script>

<template>
  <!-- Top Header Inline Status Pills -->
  <div class="flex items-center gap-2">
    <button
      v-if="sync.canInstall"
      type="button"
      @click="sync.installPwa()"
      class="hidden lg:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold shadow-xs transition-all active:scale-[0.98]"
    >
      <Download class="w-3.5 h-3.5" />
      <span>Instal A2POS</span>
    </button>

    <!-- Status Koneksi Pill -->
    <RouterLink
      v-if="auth.can('pos.access')"
      to="/sync"
      class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-xs font-semibold transition-colors"
      :class="
        sync.isOnline
          ? 'bg-green-50 border-green-200/80 text-green-700 hover:bg-green-100/70'
          : 'bg-amber-50 border-amber-300 text-amber-800 hover:bg-amber-100/70'
      "
      :title="sync.isOnline ? 'Koneksi Online — Buka panel sinkronisasi' : 'Mode Offline — Transaksi disimpan lokal'"
    >
      <RefreshCw v-if="sync.isSyncing" class="w-3.5 h-3.5 animate-spin" />
      <Wifi v-else-if="sync.isOnline" class="w-3.5 h-3.5" />
      <WifiOff v-else class="w-3.5 h-3.5" />
      <span class="hidden sm:inline">
        {{ sync.isSyncing ? 'Sinkronisasi...' : sync.isOnline ? 'Online' : 'Mode Offline' }}
      </span>
    </RouterLink>

    <!-- Sync Queue Alert Pill (hanya saat ada pending/failed) -->
    <RouterLink
      v-if="auth.can('pos.access') && queueBadgeCount > 0"
      to="/sync"
      class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-xs font-semibold transition-colors pos-num"
      :class="
        sync.failedCount > 0
          ? 'bg-red-50 border-red-200 text-red-700 hover:bg-red-100'
          : 'bg-amber-50 border-amber-200 text-amber-800 hover:bg-amber-100'
      "
      title="Lihat antrean transaksi yang belum tersinkronisasi"
    >
      <CloudUpload class="w-3.5 h-3.5" />
      <span>{{ queueBadgeCount }}</span>
      <span class="hidden md:inline">{{ sync.failedCount > 0 ? 'Gagal Sync' : 'Pending' }}</span>
    </RouterLink>
  </div>

  <!-- Floating PWA Update / Offline Ready / Mobile Install Prompts -->
  <Teleport to="body">
    <div class="fixed bottom-20 md:bottom-4 right-4 z-50 flex flex-col gap-2 max-w-sm w-[calc(100vw-2rem)] sm:w-auto">
      <div
        v-if="sync.needRefresh"
        class="p-3.5 rounded-2xl bg-indigo-600 text-white shadow-2xl border border-indigo-500 flex items-center justify-between gap-3"
      >
        <div class="flex items-center gap-2.5 text-xs">
          <Sparkles class="w-4 h-4 shrink-0" />
          <div>
            <p class="font-semibold">Pembaruan Aplikasi Tersedia</p>
            <p class="text-indigo-100 text-[11px]">Perbarui A2POS untuk fitur & perbaikan terbaru.</p>
          </div>
        </div>
        <button
          type="button"
          @click="sync.applyPwaUpdate()"
          class="px-3 py-1.5 rounded-xl bg-white text-indigo-700 hover:bg-indigo-50 text-xs font-bold shrink-0"
        >
          Perbarui
        </button>
      </div>

      <div
        v-if="sync.offlineReady && !sync.needRefresh"
        class="p-3 rounded-2xl bg-green-50 text-green-800 shadow-lg border border-green-200 flex items-center justify-between gap-2 text-xs"
      >
        <div class="flex items-center gap-2">
          <CheckCircle2 class="w-4 h-4 text-green-600 shrink-0" />
          <span class="font-medium">A2POS siap digunakan secara offline.</span>
        </div>
        <button type="button" @click="sync.dismissOfflineReady()" class="p-0.5 text-green-600 hover:text-green-800">
          <X class="w-4 h-4" />
        </button>
      </div>

      <div
        v-if="sync.canInstall"
        class="lg:hidden p-3 rounded-2xl bg-white text-slate-800 shadow-xl border border-indigo-200 flex items-center justify-between gap-2 text-xs"
      >
        <div class="flex items-center gap-2">
          <Download class="w-4 h-4 text-indigo-600 shrink-0" />
          <span class="font-medium">Instal aplikasi A2POS di layar utama</span>
        </div>
        <button
          type="button"
          @click="sync.installPwa()"
          class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white text-xs font-semibold shrink-0"
        >
          Instal
        </button>
      </div>
    </div>
  </Teleport>
</template>
