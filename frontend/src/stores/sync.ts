import { defineStore } from 'pinia';
import { ref, watch } from 'vue';
import { registerSW } from 'virtual:pwa-register';
import { useAuthStore } from './auth';
import { useLicenseStore } from './license';
import {
  clearSyncedOutboxItems,
  getOutboxStats,
  pullCatalogToLocal,
  pushOutboxToServer,
  retryOutboxItem,
} from '../services/sync/SyncEngine';

interface BeforeInstallPromptEvent extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

export const useSyncStore = defineStore('sync', () => {
  const auth = useAuthStore();
  const license = useLicenseStore();

  const isOnline = ref<boolean>(typeof navigator !== 'undefined' ? navigator.onLine : true);
  const isSyncing = ref<boolean>(false);
  const pendingCount = ref<number>(0);
  const failedCount = ref<number>(0);
  const syncedCount = ref<number>(0);
  const conflictCount = ref<number>(0);
  const lastSyncedAt = ref<string | null>(null);
  const lastSyncError = ref<string | null>(null);
  const catalogDirty = ref<boolean>(false);
  const catalogVersion = ref<number>(0);

  // PWA Installation & Service Worker state
  const deferredInstallPrompt = ref<BeforeInstallPromptEvent | null>(null);
  const canInstall = ref<boolean>(false);
  const needRefresh = ref<boolean>(false);
  const offlineReady = ref<boolean>(false);
  let updateServiceWorkerFn: ((reloadPage?: boolean) => Promise<void>) | null = null;

  let initialized = false;
  let syncTimer: number | null = null;
  let activePullPromise: Promise<{ serverTime: string; syncType: 'full' | 'delta'; productCount: number } | null> | null = null;
  let lastTenantId: number | null = auth.user?.tenant?.id ?? null;

  watch(
    () => auth.user?.tenant?.id ?? null,
    (nextTenantId) => {
      if (nextTenantId !== lastTenantId) {
        catalogDirty.value = false;
        lastSyncedAt.value = null;
        lastSyncError.value = null;
        activePullPromise = null;
        lastTenantId = nextTenantId;
      }
    }
  );

  async function refreshStats() {
    const tenantId = auth.user?.tenant?.id;
    if (!tenantId) {
      pendingCount.value = 0;
      failedCount.value = 0;
      syncedCount.value = 0;
      conflictCount.value = 0;
      return;
    }

    const stats = await getOutboxStats(tenantId);
    pendingCount.value = stats.pending;
    failedCount.value = stats.failed;
    syncedCount.value = stats.synced;
    conflictCount.value = stats.conflicts;
  }

  async function pullCatalog(forceFull = false) {
    const tenantId = auth.user?.tenant?.id;
    const branchId = auth.user?.branch?.id ?? null;
    if (!tenantId || !auth.isAuthenticated || !isOnline.value || !auth.can('pos.access')) {
      return null;
    }

    if (activePullPromise) {
      await activePullPromise.catch(() => null);
      if (!forceFull && !catalogDirty.value) {
        return null;
      }
    }

    const shouldFull = Boolean(forceFull || catalogDirty.value);
    const run = (async () => {
      const pullResult = await pullCatalogToLocal(tenantId, branchId, shouldFull);
      lastSyncedAt.value = pullResult.serverTime;
      lastSyncError.value = null;
      catalogDirty.value = false;
      catalogVersion.value += 1;
      return pullResult;
    })();

    activePullPromise = run;
    try {
      return await run;
    } finally {
      if (activePullPromise === run) {
        activePullPromise = null;
      }
    }
  }

  function markCatalogDirty(refreshInBackground = true) {
    catalogDirty.value = true;
    if (refreshInBackground && isOnline.value && auth.isAuthenticated && auth.can('pos.access')) {
      void pullCatalog(true).catch(() => {
        // Biarkan catalogDirty = true agar PosView otomatis menarik ulang saat dibuka
      });
    }
  }

  function clearCatalogDirty(serverTime?: string | null) {
    catalogDirty.value = false;
    if (serverTime) {
      lastSyncedAt.value = serverTime;
    }
  }

  async function syncNow(forceFullPull = false) {
    const tenantId = auth.user?.tenant?.id;

    if (!tenantId || !auth.isAuthenticated || !isOnline.value || isSyncing.value) {
      await refreshStats();
      return;
    }

    isSyncing.value = true;
    lastSyncError.value = null;

    try {
      // 1. Push seluruh antrean transaksi offline ke server (FIFO)
      await pushOutboxToServer(tenantId);

      // 2. Pull katalog terbaru dari server ke IndexedDB (hanya jika punya pos.access)
      if (auth.can('pos.access')) {
        await pullCatalog(forceFullPull);
      } else {
        lastSyncedAt.value = new Date().toISOString();
      }
    } catch (err: any) {
      if (err.response) {
        lastSyncError.value = err.response?.data?.message || 'Sinkronisasi gagal.';
      }
    } finally {
      await refreshStats();
      isSyncing.value = false;
    }
  }

  async function retryItem(outboxId: number) {
    await retryOutboxItem(outboxId);
    await refreshStats();
    if (isOnline.value) {
      await syncNow(false);
    }
  }

  async function clearSynced() {
    const tenantId = auth.user?.tenant?.id;
    if (!tenantId) return;
    await clearSyncedOutboxItems(tenantId);
    await refreshStats();
  }

  async function installPwa() {
    if (!deferredInstallPrompt.value) return false;
    await deferredInstallPrompt.value.prompt();
    const { outcome } = await deferredInstallPrompt.value.userChoice;
    deferredInstallPrompt.value = null;
    canInstall.value = false;
    return outcome === 'accepted';
  }

  async function applyPwaUpdate() {
    if (updateServiceWorkerFn) {
      await updateServiceWorkerFn(true);
    } else {
      window.location.reload();
    }
  }

  function dismissOfflineReady() {
    offlineReady.value = false;
  }

  function init() {
    if (initialized || typeof window === 'undefined') return;
    initialized = true;

    isOnline.value = navigator.onLine;

    window.addEventListener('online', () => {
      isOnline.value = true;
      void syncNow(catalogDirty.value);
      void license.validateOnline(true);
    });

    window.addEventListener('offline', () => {
      isOnline.value = false;
    });

    window.addEventListener('beforeinstallprompt', (e: Event) => {
      e.preventDefault();
      deferredInstallPrompt.value = e as BeforeInstallPromptEvent;
      canInstall.value = true;
    });

    window.addEventListener('appinstalled', () => {
      deferredInstallPrompt.value = null;
      canInstall.value = false;
    });

    try {
      updateServiceWorkerFn = registerSW({
        immediate: true,
        onNeedRefresh() {
          needRefresh.value = true;
        },
        onOfflineReady() {
          offlineReady.value = true;
        },
      });
    } catch {
      // Abaikan jika browser tidak mendukung Service Worker
    }

    const intervalMs = Math.max(10000, Number(import.meta.env.VITE_SYNC_INTERVAL_MS) || 30000);
    syncTimer = window.setInterval(() => {
      if (isOnline.value && auth.isAuthenticated && pendingCount.value > 0) {
        void syncNow(false);
      }
    }, intervalMs);

    void refreshStats();
    if (isOnline.value && auth.isAuthenticated) {
      void syncNow(false);
    }
  }

  function dispose() {
    if (syncTimer) {
      window.clearInterval(syncTimer);
      syncTimer = null;
    }
  }

  return {
    isOnline,
    isSyncing,
    pendingCount,
    failedCount,
    syncedCount,
    conflictCount,
    lastSyncedAt,
    lastSyncError,
    catalogDirty,
    catalogVersion,
    canInstall,
    needRefresh,
    offlineReady,
    init,
    dispose,
    refreshStats,
    pullCatalog,
    markCatalogDirty,
    clearCatalogDirty,
    syncNow,
    retryItem,
    clearSynced,
    installPwa,
    applyPwaUpdate,
    dismissOfflineReady,
  };
});
