import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { db } from '../db/database';
import { http } from '../services/api/http';
import { getDeviceFingerprint } from '../services/license/DeviceFingerprint';
import {
  verifySignedLicenseToken,
  type LicenseVerificationStatus,
  type SignedLicensePayload,
} from '../services/license/LicenseVerifier';
import { getAppVersion, getDevicePlatform, getReadableDeviceName } from '../services/sync/DeviceIdentity';
import { useAuthStore } from './auth';

export interface LicenseActivationItem {
  id: number;
  device_fingerprint: string;
  device_name: string;
  platform: string | null;
  app_version: string | null;
  ip_address: string | null;
  activated_at: string | null;
  last_validated_at: string | null;
  is_current_device: boolean;
}

const TOKEN_META_KEY = 'license_token';
const VALIDATED_META_KEY = 'license_last_validated_at';

export const useLicenseStore = defineStore('license', () => {
  const auth = useAuthStore();

  const status = ref<LicenseVerificationStatus | 'device_not_bound'>('valid');
  const payload = ref<SignedLicensePayload | null>(null);
  const serverSummary = ref<any>(null);
  const activations = ref<LicenseActivationItem[]>([]);
  const latestVersion = ref<any>(null);
  const lastValidatedAt = ref<string | null>(null);
  const daysRemaining = ref<number | null>(null);
  const graceDaysRemaining = ref<number | null>(null);
  const signatureVerified = ref<boolean>(false);
  const statusMessage = ref<string>('');
  const deviceFingerprint = ref<string>('');
  const loading = ref<boolean>(false);
  const unbindingId = ref<number | null>(null);
  const downloadingBackup = ref<boolean>(false);

  let listenerRegistered = false;

  const isSuperAdmin = computed(() => auth.user?.roles?.includes('super_admin') ?? false);
  const isEnforced = computed(() => auth.user?.license_enforced ?? true);

  const isReadOnlyMode = computed(() => {
    if (isSuperAdmin.value || !auth.isAuthenticated || !isEnforced.value) {
      return false;
    }
    return ['expired', 'suspended', 'revoked', 'grace_expired', 'unlicensed'].includes(status.value);
  });

  const isExpiringSoon = computed(() => {
    if (isSuperAdmin.value || isReadOnlyMode.value) return false;
    const expWarn = daysRemaining.value !== null && daysRemaining.value <= 7 && daysRemaining.value > 0;
    const graceWarn =
      graceDaysRemaining.value !== null && graceDaysRemaining.value <= 2 && graceDaysRemaining.value > 0;
    return expWarn || graceWarn;
  });

  function applyServerSummaryStatus(summary: any) {
    serverSummary.value = summary;
    if (!summary) {
      if (!signatureVerified.value) {
        status.value = 'unlicensed';
        statusMessage.value = 'Toko belum memiliki lisensi aktif.';
      }
      return;
    }

    if (summary.expires_at) {
      const diff = Math.ceil((new Date(summary.expires_at).getTime() - Date.now()) / (1000 * 60 * 60 * 24));
      daysRemaining.value = Math.max(0, diff);
    } else {
      daysRemaining.value = null;
    }

    if (summary.status === 'expired' || summary.is_expired) {
      status.value = 'expired';
      statusMessage.value = 'Lisensi toko telah kedaluwarsa. Mode baca & backup tetap tersedia.';
    } else if (summary.status === 'suspended') {
      status.value = 'suspended';
      statusMessage.value = 'Lisensi toko sedang ditangguhkan oleh administrator.';
    } else if (summary.status === 'revoked') {
      status.value = 'revoked';
      statusMessage.value = 'Lisensi toko telah dicabut.';
    } else if (summary.status === 'active' && !signatureVerified.value) {
      status.value = 'valid';
      statusMessage.value = 'Lisensi aktif di server. Aktivasi perangkat disarankan untuk dukungan offline penuh.';
    }
  }

  function registerBlockedEventListener() {
    if (listenerRegistered || typeof window === 'undefined') return;
    listenerRegistered = true;

    window.addEventListener('a2pos:license-blocked', (evt: Event) => {
      const detail = (evt as CustomEvent<{ code?: string; message?: string }>).detail;
      if (detail?.code === 'LICENSE_SUSPENDED') {
        status.value = 'suspended';
      } else if (detail?.code === 'LICENSE_REVOKED') {
        status.value = 'revoked';
      } else {
        status.value = 'expired';
      }
      statusMessage.value =
        detail?.message || 'Lisensi toko telah berakhir. Anda tetap dapat melihat data & mengunduh backup.';
    });
  }

  async function hydrateAndVerify() {
    registerBlockedEventListener();
    if (!auth.isAuthenticated || isSuperAdmin.value) {
      status.value = 'valid';
      return;
    }

    loading.value = true;
    try {
      deviceFingerprint.value = await getDeviceFingerprint();
      const [tokenMeta, validatedMeta] = await Promise.all([
        db.meta.get(TOKEN_META_KEY),
        db.meta.get(VALIDATED_META_KEY),
      ]);

      lastValidatedAt.value = (validatedMeta?.value as string) ?? null;
      const isOnline = typeof navigator !== 'undefined' ? navigator.onLine : true;

      if (tokenMeta?.value) {
        const result = verifySignedLicenseToken(
          String(tokenMeta.value),
          deviceFingerprint.value,
          isOnline
        );
        payload.value = result.payload;
        signatureVerified.value = result.valid;
        daysRemaining.value = result.daysRemaining;
        graceDaysRemaining.value = result.graceDaysRemaining;
        status.value = result.status;
        statusMessage.value = result.message;
      } else if (auth.user?.license) {
        applyServerSummaryStatus(auth.user.license);
      } else {
        status.value = 'unlicensed';
        statusMessage.value = 'Lisensi belum diaktivasi pada perangkat ini.';
      }

      if (auth.user?.latest_app_version) {
        latestVersion.value = auth.user.latest_app_version;
      }

      // Validasi periodik online jika > 12 jam atau belum pernah divalidasi
      if (isOnline) {
        const twelveHoursMs = 12 * 60 * 60 * 1000;
        const stale =
          !lastValidatedAt.value || Date.now() - new Date(lastValidatedAt.value).getTime() > twelveHoursMs;
        if (stale || !tokenMeta?.value) {
          await validateOnline(true);
        }
      }
    } finally {
      loading.value = false;
    }
  }

  async function applySignedToken(signedToken: string, serverLicense?: any, serverPayload?: any) {
    const fp = await getDeviceFingerprint();
    deviceFingerprint.value = fp;

    if (serverLicense) {
      serverSummary.value = serverLicense;
    }

    const verified = verifySignedLicenseToken(signedToken, fp, true);
    payload.value = verified.payload ?? serverPayload ?? null;
    signatureVerified.value = verified.valid;
    daysRemaining.value = verified.daysRemaining;
    graceDaysRemaining.value = verified.graceDaysRemaining;
    status.value = verified.valid ? 'valid' : verified.status;
    statusMessage.value = verified.message;

    const nowIso = new Date().toISOString();
    lastValidatedAt.value = nowIso;
    await db.meta.bulkPut([
      { key: TOKEN_META_KEY, value: signedToken, updated_at: nowIso },
      { key: VALIDATED_META_KEY, value: nowIso, updated_at: nowIso },
    ]);
  }

  async function fetchServerStatus() {
    if (!auth.isAuthenticated || isSuperAdmin.value || !navigator.onLine) return;
    const { data } = await http.get('/licenses/status');
    latestVersion.value = data.latest_version ?? null;
    activations.value = Array.isArray(data.activations) ? data.activations : [];
    applyServerSummaryStatus(data.license ?? null);
  }

  async function unbindDevice(activationId: number) {
    unbindingId.value = activationId;
    try {
      const { data } = await http.delete(`/licenses/devices/${activationId}`);
      activations.value = Array.isArray(data.activations) ? data.activations : [];
      applyServerSummaryStatus(data.license ?? null);
      await auth.fetchMe();
      return data;
    } finally {
      unbindingId.value = null;
    }
  }

  async function activate(licenseKey: string) {
    loading.value = true;
    try {
      const fp = await getDeviceFingerprint();
      deviceFingerprint.value = fp;

      const { data } = await http.post('/licenses/activate', {
        license_key: licenseKey.trim().toUpperCase(),
        device_fingerprint: fp,
        device_name: getReadableDeviceName(),
        platform: getDevicePlatform(),
        app_version: getAppVersion(),
      });

      serverSummary.value = data.license ?? null;
      latestVersion.value = data.latest_version ?? null;

      if (data.signed_token) {
        await applySignedToken(data.signed_token, data.license, data.payload);
      }

      await auth.fetchMe();
      await fetchServerStatus();
      return data;
    } finally {
      loading.value = false;
    }
  }

  async function validateOnline(silent = false) {
    if (!auth.isAuthenticated || isSuperAdmin.value || !navigator.onLine) return;
    if (!silent) loading.value = true;

    try {
      const fp = await getDeviceFingerprint();
      deviceFingerprint.value = fp;

      const { data } = await http.post('/licenses/validate', {
        device_fingerprint: fp,
        device_name: getReadableDeviceName(),
        platform: getDevicePlatform(),
        app_version: getAppVersion(),
      });

      serverSummary.value = data.license ?? null;
      latestVersion.value = data.latest_version ?? null;

      if (data.valid && data.signed_token) {
        const verified = verifySignedLicenseToken(data.signed_token, fp, true);
        payload.value = verified.payload ?? data.payload ?? null;
        signatureVerified.value = verified.valid;
        daysRemaining.value = verified.daysRemaining;
        graceDaysRemaining.value = verified.graceDaysRemaining;
        status.value = verified.valid ? 'valid' : verified.status;
        statusMessage.value = verified.message;

        const nowIso = new Date().toISOString();
        lastValidatedAt.value = nowIso;
        await db.meta.bulkPut([
          { key: TOKEN_META_KEY, value: data.signed_token, updated_at: nowIso },
          { key: VALIDATED_META_KEY, value: nowIso, updated_at: nowIso },
        ]);
      } else {
        signatureVerified.value = false;
        if (data.reason_code === 'DEVICE_NOT_BOUND' && data.license?.status === 'active') {
          status.value = 'device_not_bound';
          statusMessage.value = data.message || 'Perangkat belum terikat pada lisensi aktif.';
        } else if (data.reason_code === 'LICENSE_SUSPENDED') {
          status.value = 'suspended';
          statusMessage.value = data.message;
        } else if (data.reason_code === 'LICENSE_REVOKED') {
          status.value = 'revoked';
          statusMessage.value = data.message;
        } else if (data.reason_code === 'LICENSE_EXPIRED') {
          status.value = 'expired';
          statusMessage.value = data.message;
        } else {
          status.value = 'unlicensed';
          statusMessage.value = data.message || 'Toko belum memiliki lisensi aktif.';
        }
      }
    } catch {
      // Saat offline atau server tidak terjangkau, pertahankan hasil verifikasi lokal Ed25519
    } finally {
      if (!silent) loading.value = false;
    }
  }

  async function downloadBackup() {
    downloadingBackup.value = true;
    try {
      const response = await http.get('/exports/backup', { responseType: 'blob' });
      const tenantCode = auth.user?.tenant?.code || 'TOKO';
      const defaultName = `A2POS-Backup-${tenantCode}-${new Date().toISOString().slice(0, 10)}.zip`;

      const disposition = response.headers['content-disposition'] as string | undefined;
      let filename = defaultName;
      if (disposition) {
        const match = disposition.match(/filename="?([^"]+)"?/i);
        if (match?.[1]) filename = match[1];
      }

      const blob = new Blob([response.data], { type: 'application/zip' });
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.URL.revokeObjectURL(url);
    } finally {
      downloadingBackup.value = false;
    }
  }

  return {
    status,
    payload,
    serverSummary,
    activations,
    latestVersion,
    lastValidatedAt,
    daysRemaining,
    graceDaysRemaining,
    signatureVerified,
    statusMessage,
    deviceFingerprint,
    loading,
    unbindingId,
    downloadingBackup,
    isSuperAdmin,
    isEnforced,
    isReadOnlyMode,
    isExpiringSoon,
    applySignedToken,
    hydrateAndVerify,
    fetchServerStatus,
    unbindDevice,
    activate,
    validateOnline,
    downloadBackup,
  };
});
