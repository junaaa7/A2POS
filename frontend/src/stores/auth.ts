import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import { http } from '../services/api/http';

export interface UserSession {
  id: number;
  name: string;
  email: string;
  roles: string[];
  permissions: string[];
  tenant: { id: number; code: string; name: string; business_type: string; status: string } | null;
  store: { id: number; name: string; currency: string; timezone: string; address?: string; phone?: string } | null;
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
  }

  async function login(email: string, password: string) {
    loading.value = true;
    try {
      const { data } = await http.post('/auth/login', {
        email,
        password,
        device_name: navigator.userAgent.slice(0, 100),
      });
      token.value = data.token;
      user.value = data.user;
      localStorage.setItem('a2pos_token', data.token);
      persistUserCache(data.user);
      if (data.user.branch?.id) {
        localStorage.setItem('a2pos_branch_id', String(data.user.branch.id));
      }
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
      const { data } = await http.post('/auth/register', {
        ...payload,
        device_name: navigator.userAgent.slice(0, 100),
      });
      token.value = data.token;
      user.value = data.user;
      localStorage.setItem('a2pos_token', data.token);
      persistUserCache(data.user);
      if (data.user.branch?.id) {
        localStorage.setItem('a2pos_branch_id', String(data.user.branch.id));
      }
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
    }
  }

  return { user, token, loading, isAuthenticated, can, clearSession, login, register, fetchMe, logout };
});
