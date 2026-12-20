import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import { http } from '../services/api/http';
import {
  clearTerminalBinding,
  getTerminalBinding,
  saveTerminalBinding,
  type TerminalBinding,
} from '../services/auth/terminalBinding';
import { getDeviceFingerprint } from '../services/license/DeviceFingerprint';
import { getReadableDeviceName } from '../services/sync/DeviceIdentity';
import { clearLocalCatalogCache } from '../services/sync/SyncEngine';
import { useLicenseStore } from './license';

export interface UserSession {
  id: number;
  name: string;
  email: string;
  has_pin?: boolean;
  roles: string[];
  permissions: string[];
  tenant: { id: number; code: string; name: string; business_type: string; status: string } | null;
  store: {
    id: number;
    name: string;
    currency: string;
    timezone: string;
    address?: string;
    phone?: string;
    logo_path?: string | null;
    logo_url?: string | null;
    self_order_qris_enabled?: boolean;
    qris_image_path?: string | null;
    qris_image_url?: string | null;
    qris_merchant_name?: string | null;
    qris_instructions?: string | null;
  } | null;
  branch: { id: number; code: string; name: string; is_main: boolean } | null;
  settings: {
    tax: { enabled: boolean; rate_percent: number; inclusive: boolean; label: string };
    receipt: { paper_size: '58mm' | '80mm'; header_text: string; footer_text: string; show_logo: boolean; show_cashier: boolean };
    modules: { retail_fashion: boolean; cafe_restaurant: boolean; grocery_minimarket: boolean; service_business: boolean };
  } | null;
  license?: {
    id: number;
    license_key: string;
    type: string;
    status: string;
    plan_code: string | null;
    plan_name: string | null;
    features: string[];
    max_devices: number;
    active_devices: number;
    offline_grace_days: number;
    expires_at: string | null;
    last_validated_at: string | null;
    is_lifetime: boolean;
    is_expired: boolean;
  } | null;
  license_enforced?: boolean;
  latest_app_version?: {
    version: string;
    channel: string;
    is_force_update: boolean;
    release_notes: string | null;
  } | null;
}

const USER_CACHE_KEY = 'a2pos_user_cache';
const LOCK_RETURN_PATH_KEY = 'a2pos_lock_return_path';

function loadCachedUser(): UserSession | null {
  try {
    const raw = localStorage.getItem(USER_CACHE_KEY);
    return raw ? (JSON.parse(raw) as UserSession) : null;
  } catch {
    return null;
  }
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref<UserSession | null>(loadCachedUser());
  const token = ref<string | null>(localStorage.getItem('a2pos_token'));
  const loading = ref(false);
  const terminalBinding = ref<TerminalBinding | null>(getTerminalBinding());

  const isAuthenticated = computed(() => Boolean(token.value && user.value));
  const can = (permission: string) => user.value?.permissions.includes(permission) ?? false;

  function persistUserCache(u: UserSession | null) {
    if (u) {
      localStorage.setItem(USER_CACHE_KEY, JSON.stringify(u));
    } else {
      localStorage.removeItem(USER_CACHE_KEY);
    }
  }

  function clearSession() {
    token.value = null;
    user.value = null;
    localStorage.removeItem('a2pos_token');
    localStorage.removeItem('a2pos_branch_id');
    localStorage.removeItem(USER_CACHE_KEY);
    localStorage.removeItem('a2pos_active_cash_session');
  }

  function applySession(newToken: string, newUser: UserSession, preferredBranchId?: number | null) {
    token.value = newToken;
    user.value = newUser;
    localStorage.setItem('a2pos_token', newToken);
    persistUserCache(newUser);
    const branchId = preferredBranchId || newUser.branch?.id;
    if (branchId) {
      localStorage.setItem('a2pos_branch_id', String(branchId));
    }
  }

  async function refreshTerminalRoster() {
    if (!token.value || !user.value) return;
    if (user.value.roles.includes('super_admin')) return;
    if (typeof navigator !== 'undefined' && !navigator.onLine) return;

    try {
      const { data } = await http.get('/auth/branch-staff');
      const term = data.terminal;
      if (term?.tenant_code) {
        terminalBinding.value = saveTerminalBinding({
          tenantCode: term.tenant_code,
          storeName: term.store_name || user.value.store?.name || 'Toko Anda',
          storeLogoUrl: term.store_logo_url ?? user.value.store?.logo_url ?? null,
          branchId: term.branch_id ?? user.value.branch?.id ?? null,
          branchName: term.branch_name || user.value.branch?.name || 'Cabang Utama',
          updatedAt: new Date().toISOString(),
          staff: data.data ?? [],
        });
      }
    } catch {
      // Abaikan jika offline atau gagal memuat daftar staf
    }
  }

  function unbindTerminal() {
    clearTerminalBinding();
    terminalBinding.value = null;
    sessionStorage.removeItem(LOCK_RETURN_PATH_KEY);
  }

  function consumeLockReturnPath(): string | null {
    const path = sessionStorage.getItem(LOCK_RETURN_PATH_KEY);
    sessionStorage.removeItem(LOCK_RETURN_PATH_KEY);
    return path;
  }

  async function login(email: string, password: string) {
    loading.value = true;
    try {
      const fingerprint = await getDeviceFingerprint();
      const previousTenantId = user.value?.tenant?.id ?? null;
      const { data } = await http.post('/auth/login', {
        email,
        password,
        device_fingerprint: fingerprint,
        device_name: getReadableDeviceName(),
      });
      applySession(data.token, data.user);
      if (previousTenantId !== null && previousTenantId !== (data.user?.tenant?.id ?? null)) {
        await clearLocalCatalogCache();
      }
      const signedToken = data.license_token || data.signed_token;
      if (signedToken) {
        const licenseStore = useLicenseStore();
        await licenseStore.applySignedToken(signedToken, data.user?.license, data.license_payload);
      }
      await refreshTerminalRoster();
    } finally {
      loading.value = false;
    }
  }

  async function loginWithPin(userId: number, pin: string): Promise<UserSession> {
    const binding = getTerminalBinding();
    if (!binding?.tenantCode) {
      throw new Error('Perangkat belum terhubung ke toko. Silakan masuk dengan Email & Sandi terlebih dahulu.');
    }

    loading.value = true;
    try {
      const fingerprint = await getDeviceFingerprint();
      const { data } = await http.post('/auth/pin-login', {
        tenant_code: binding.tenantCode,
        user_id: userId,
        pin,
        branch_id: binding.branchId,
        device_fingerprint: fingerprint,
        device_name: getReadableDeviceName(),
      });
      applySession(data.token, data.user, binding.branchId);

      // Simpan token Ed25519 offline segera jika dikirim server & muat ulang roster staf
      const licenseStore = useLicenseStore();
      const signedToken = data.license_token || data.signed_token;
      if (signedToken) {
        await licenseStore.applySignedToken(signedToken, data.user?.license, data.license_payload);
      } else {
        void licenseStore.hydrateAndVerify();
      }
      void refreshTerminalRoster();

      return data.user as UserSession;
    } finally {
      loading.value = false;
    }
  }

  async function register(payload: {
    owner_name: string;
    email: string;
    password: string;
    password_confirmation: string;
    phone?: string;
    store_name: string;
    business_type: string;
    address?: string;
  }) {
    loading.value = true;
    try {
      const fingerprint = await getDeviceFingerprint();
      const { data } = await http.post('/auth/register', {
        ...payload,
        device_fingerprint: fingerprint,
        device_name: getReadableDeviceName(),
      });
      applySession(data.token, data.user);
      await clearLocalCatalogCache();
      const signedToken = data.license_token || data.signed_token;
      if (signedToken) {
        const licenseStore = useLicenseStore();
        await licenseStore.applySignedToken(signedToken, data.user?.license, data.license_payload);
      }
      await refreshTerminalRoster();
    } finally {
      loading.value = false;
    }
  }

  async function requestRegisterOtp(payload: {
    owner_name: string;
    email: string;
    password: string;
    password_confirmation: string;
    phone?: string;
    store_name: string;
    business_type: string;
    address?: string;
  }): Promise<{
    message: string;
    email: string;
    masked_email: string;
    expires_in_seconds: number;
    resend_cooldown_seconds: number;
  }> {
    loading.value = true;
    try {
      const fingerprint = await getDeviceFingerprint();
      const { data } = await http.post('/auth/register/request-otp', {
        ...payload,
        device_fingerprint: fingerprint,
        device_name: getReadableDeviceName(),
      });
      return data;
    } finally {
      loading.value = false;
    }
  }

  async function resendRegisterOtp(email: string): Promise<{
    message: string;
    email: string;
    masked_email: string;
    expires_in_seconds: number;
    resend_cooldown_seconds: number;
  }> {
    const { data } = await http.post('/auth/register/resend-otp', { email });
    return data;
  }

  async function verifyRegisterOtp(email: string, otp: string) {
    loading.value = true;
    try {
      const fingerprint = await getDeviceFingerprint();
      const { data } = await http.post('/auth/register/verify-otp', {
        email,
        otp,
        device_fingerprint: fingerprint,
        device_name: getReadableDeviceName(),
      });
      applySession(data.token, data.user);
      await clearLocalCatalogCache();
      const signedToken = data.license_token || data.signed_token;
      if (signedToken) {
        const licenseStore = useLicenseStore();
        await licenseStore.applySignedToken(signedToken, data.user?.license, data.license_payload);
      }
      await refreshTerminalRoster();
    } finally {
      loading.value = false;
    }
  }

  async function fetchMe() {
    if (!token.value) return;
    try {
      const { data } = await http.get('/auth/me');
      user.value = data.user;
      persistUserCache(data.user);
      void refreshTerminalRoster();
    } catch (err: any) {
      // Saat offline / jaringan putus, pertahankan sesi lokal dari cache agar POS offline tetap bisa dipakai
      if (!err.response && user.value) {
        return;
      }
      throw err;
    }
  }

  async function logout() {
    try {
      if (token.value && navigator.onLine) {
        await http.post('/auth/logout');
      }
    } catch {
      // Abaikan error network saat logout
    } finally {
      clearSession();
      await clearLocalCatalogCache();
    }
  }

  async function lockTerminal(currentPath?: string) {
    if (currentPath) {
      sessionStorage.setItem(LOCK_RETURN_PATH_KEY, currentPath);
    }
    // Segarkan daftar staf sebelum revoke token (tetap pertahankan a2pos_terminal_binding & IndexedDB outbox)
    await refreshTerminalRoster();
    await logout();
  }

  return {
    user,
    token,
    loading,
    terminalBinding,
    isAuthenticated,
    can,
    clearSession,
    refreshTerminalRoster,
    unbindTerminal,
    consumeLockReturnPath,
    login,
    loginWithPin,
    register,
    requestRegisterOtp,
    resendRegisterOtp,
    verifyRegisterOtp,
    fetchMe,
    logout,
    lockTerminal,
  };
});
