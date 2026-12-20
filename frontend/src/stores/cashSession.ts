import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { http } from '../services/api/http';
import { isNetworkError } from '../services/sync/SyncEngine';
import { useAuthStore } from './auth';

export interface ActiveCashSession {
  id: number;
  session_number: string;
  shift_number?: string;
  status: 'open' | 'closed';
  user_id: number;
  branch_id: number;
  opening_cash: string | number;
  expected_cash: string | number;
  opened_at: string;
  notes?: string | null;
  user?: { id: number; name: string } | null;
  branch?: { id: number; code: string; name: string } | null;
  summary?: Record<string, any> | null;
}

export const ACTIVE_SHIFT_CACHE_KEY = 'a2pos_active_cash_session';

function readCachedShift(): ActiveCashSession | null {
  if (typeof localStorage === 'undefined') return null;
  try {
    const raw = localStorage.getItem(ACTIVE_SHIFT_CACHE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as ActiveCashSession;
    if (!parsed?.id || parsed.status !== 'open') return null;
    return parsed;
  } catch {
    return null;
  }
}

function writeCachedShift(session: ActiveCashSession | null): void {
  if (typeof localStorage === 'undefined') return;
  try {
    if (session && session.status === 'open') {
      localStorage.setItem(
        ACTIVE_SHIFT_CACHE_KEY,
        JSON.stringify({
          id: session.id,
          session_number: session.session_number,
          shift_number: session.shift_number ?? session.session_number,
          status: session.status,
          user_id: session.user_id,
          branch_id: session.branch_id,
          opening_cash: session.opening_cash,
          expected_cash: session.expected_cash,
          opened_at: session.opened_at,
          notes: session.notes ?? null,
          user: session.user ?? null,
          branch: session.branch ?? null,
        })
      );
    } else {
      localStorage.removeItem(ACTIVE_SHIFT_CACHE_KEY);
    }
  } catch {
    // Abaikan jika storage penuh / private browsing
  }
}

export function isCashSessionRequiredError(err: any): boolean {
  const status = err?.response?.status;
  const data = err?.response?.data;
  return status === 422 && (data?.error_code === 'CASH_SESSION_REQUIRED' || data?.code === 'CASH_SESSION_REQUIRED');
}

export const useCashSessionStore = defineStore('cashSession', () => {
  const auth = useAuthStore();

  const rawSession = ref<ActiveCashSession | null>(readCachedShift());
  const loading = ref(false);
  const opening = ref(false);
  const checkedOnce = ref(false);

  function resolveCurrentBranchId(): number | null {
    if (typeof localStorage !== 'undefined') {
      const stored = Number(localStorage.getItem('a2pos_branch_id'));
      if (Number.isFinite(stored) && stored > 0) return stored;
    }
    return auth.user?.branch?.id ?? null;
  }

  function matchesCurrentContext(session: ActiveCashSession | null): boolean {
    if (!session || session.status !== 'open') return false;
    const userId = auth.user?.id;
    const branchId = resolveCurrentBranchId();
    if (!userId || !branchId) return false;
    return Number(session.user_id) === Number(userId) && Number(session.branch_id) === Number(branchId);
  }

  const activeSession = computed<ActiveCashSession | null>(() => {
    return matchesCurrentContext(rawSession.value) ? rawSession.value : null;
  });

  const hasActiveShift = computed<boolean>(() => activeSession.value !== null);
  const activeSessionId = computed<number | null>(() => activeSession.value?.id ?? null);

  function setActiveSession(session: ActiveCashSession | null) {
    if (session && session.status === 'open') {
      rawSession.value = session;
      writeCachedShift(session);
    } else {
      rawSession.value = null;
      writeCachedShift(null);
    }
    checkedOnce.value = true;
  }

  function clearActiveSession() {
    rawSession.value = null;
    writeCachedShift(null);
  }

  async function fetchActiveSession(): Promise<ActiveCashSession | null> {
    if (!auth.token || !auth.user) {
      clearActiveSession();
      checkedOnce.value = true;
      return null;
    }

    // Jika sedang offline, gunakan cache shift lokal jika masih cocok dengan kasir & cabang aktif
    if (typeof navigator !== 'undefined' && !navigator.onLine) {
      const cached = readCachedShift();
      rawSession.value = matchesCurrentContext(cached) ? cached : null;
      checkedOnce.value = true;
      return activeSession.value;
    }

    loading.value = true;
    try {
      const { data } = await http.get('/cash-sessions/active');
      const serverSession = (data.data ?? null) as ActiveCashSession | null;
      setActiveSession(serverSession);
      return activeSession.value;
    } catch (err: any) {
      if (isNetworkError(err)) {
        const cached = readCachedShift();
        rawSession.value = matchesCurrentContext(cached) ? cached : null;
        checkedOnce.value = true;
        return activeSession.value;
      }
      throw err;
    } finally {
      loading.value = false;
    }
  }

  async function openShift(openingCash: number, notes?: string | null): Promise<ActiveCashSession> {
    opening.value = true;
    try {
      const { data } = await http.post('/cash-sessions/open', {
        opening_cash: openingCash,
        notes: notes?.trim() || null,
      });
      const opened = data.data as ActiveCashSession;
      setActiveSession(opened);
      return opened;
    } finally {
      opening.value = false;
    }
  }

  return {
    activeSession,
    activeSessionId,
    hasActiveShift,
    loading,
    opening,
    checkedOnce,
    setActiveSession,
    clearActiveSession,
    fetchActiveSession,
    openShift,
  };
});
