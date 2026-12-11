<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
  ArrowLeft,
  Delete,
  Loader2,
  Lock,
  Mail,
  ShieldAlert,
  Store,
  UserCheck,
  LogIn,
} from 'lucide-vue-next';
import { useAuthStore, type UserSession } from '../../stores/auth';
import {
  isPinLoginEligible,
  type TerminalBinding,
  type TerminalStaffMember,
} from '../../services/auth/terminalBinding';

const props = defineProps<{
  binding: TerminalBinding;
}>();

const emit = defineEmits<{
  (e: 'authenticated', user: UserSession): void;
  (e: 'unbind'): void;
  (e: 'switch-password'): void;
}>();

const auth = useAuthStore();

const eligibleStaff = computed(() =>
  (props.binding.staff ?? []).filter((s) => isPinLoginEligible(s))
);

const storeLogoFailed = ref(false);
watch(
  () => props.binding.storeLogoUrl,
  () => {
    storeLogoFailed.value = false;
  }
);

const selectedStaff = ref<TerminalStaffMember | null>(null);
const pin = ref('');
const errorMsg = ref('');
const deviceNotAuthorized = ref(false);
const shaking = ref(false);
const lockoutSeconds = ref(0);
let lockoutTimer: number | null = null;
let shakeTimer: number | null = null;

const isLockedOut = computed(() => lockoutSeconds.value > 0);
const lockoutDisplay = computed(() => {
  const m = Math.floor(lockoutSeconds.value / 60);
  const s = lockoutSeconds.value % 60;
  return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
});

function getInitials(name: string): string {
  const parts = name.trim().split(/\s+/);
  return ((parts[0]?.[0] || '') + (parts[1]?.[0] || parts[0]?.[1] || '')).toUpperCase() || 'ST';
}

function roleLabel(roles: string[]): string {
  if (roles.includes('owner')) return 'Owner';
  if (roles.includes('admin')) return 'Admin';
  if (roles.includes('cashier')) return 'Kasir';
  return roles[0] || 'Staf';
}

function roleBadgeClass(roles: string[]): string {
  if (roles.includes('owner')) return 'bg-indigo-50 text-indigo-700 border-indigo-200/80';
  if (roles.includes('admin')) return 'bg-amber-50 text-amber-800 border-amber-200/80';
  return 'bg-green-50 text-green-700 border-green-200/80';
}

function avatarTone(index: number): string {
  const tones = [
    'bg-indigo-100 text-indigo-700',
    'bg-emerald-100 text-emerald-700',
    'bg-amber-100 text-amber-800',
    'bg-sky-100 text-sky-700',
    'bg-violet-100 text-violet-700',
  ];
  return tones[index % tones.length];
}

function clearLockoutTimer() {
  if (lockoutTimer !== null) {
    window.clearInterval(lockoutTimer);
    lockoutTimer = null;
  }
}

function startLockoutCountdown(seconds: number) {
  clearLockoutTimer();
  lockoutSeconds.value = Math.max(1, Math.ceil(seconds));
  lockoutTimer = window.setInterval(() => {
    if (lockoutSeconds.value <= 1) {
      lockoutSeconds.value = 0;
      clearLockoutTimer();
      errorMsg.value = '';
    } else {
      lockoutSeconds.value -= 1;
    }
  }, 1000);
}

function triggerShake() {
  shaking.value = false;
  if (shakeTimer !== null) window.clearTimeout(shakeTimer);
  requestAnimationFrame(() => {
    shaking.value = true;
    shakeTimer = window.setTimeout(() => {
      shaking.value = false;
    }, 380);
  });
}

function selectStaff(staff: TerminalStaffMember) {
  if (!staff.has_pin) return;
  selectedStaff.value = staff;
  pin.value = '';
  errorMsg.value = '';
  deviceNotAuthorized.value = false;
  clearLockoutTimer();
  lockoutSeconds.value = 0;
}

function backToStaffList() {
  selectedStaff.value = null;
  pin.value = '';
  errorMsg.value = '';
  deviceNotAuthorized.value = false;
  clearLockoutTimer();
  lockoutSeconds.value = 0;
}

function appendDigit(digit: string) {
  if (!selectedStaff.value || auth.loading || isLockedOut.value) return;
  if (pin.value.length >= 6) return;
  errorMsg.value = '';
  pin.value += digit;
  if (pin.value.length === 6) {
    void submitPin();
  }
}

function backspace() {
  if (auth.loading || isLockedOut.value) return;
  pin.value = pin.value.slice(0, -1);
}

function clearPin() {
  if (auth.loading || isLockedOut.value) return;
  pin.value = '';
  errorMsg.value = '';
}

async function submitPin() {
  if (!selectedStaff.value || auth.loading || isLockedOut.value) return;
  if (pin.value.length < 4) {
    errorMsg.value = 'Masukkan minimal 4 digit PIN.';
    triggerShake();
    return;
  }

  errorMsg.value = '';
  deviceNotAuthorized.value = false;
  try {
    const loggedUser = await auth.loginWithPin(selectedStaff.value.id, pin.value);
    emit('authenticated', loggedUser);
  } catch (err: any) {
    pin.value = '';
    triggerShake();

    const status = err?.response?.status;
    const data = err?.response?.data;
    if (status === 403 && data?.code === 'DEVICE_NOT_AUTHORIZED') {
      deviceNotAuthorized.value = true;
      errorMsg.value =
        'Perangkat ini belum diaktifkan sebagai terminal resmi toko. Silakan minta Pemilik Toko (Owner) login terlebih dahulu di perangkat ini.';
      return;
    }
    if (status === 429) {
      const retrySec = Number(data?.retry_after_seconds) || 60;
      startLockoutCountdown(retrySec);
      errorMsg.value = data?.message || 'Terlalu banyak percobaan PIN salah. Silakan tunggu beberapa menit.';
      return;
    }

    const validationErrors = data?.errors;
    const firstErr = validationErrors ? Object.values(validationErrors).flat()[0] : null;
    errorMsg.value = String(firstErr || data?.message || err?.message || 'PIN tidak valid.');
  }
}

function handleKeydown(e: KeyboardEvent) {
  if (!selectedStaff.value) return;
  const tag = (e.target as HTMLElement | null)?.tagName;
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;

  if (e.key === 'Escape') {
    e.preventDefault();
    backToStaffList();
    return;
  }
  if (e.key === 'Backspace') {
    e.preventDefault();
    backspace();
    return;
  }
  if (e.key === 'Enter') {
    e.preventDefault();
    void submitPin();
    return;
  }
  if (/^\d$/.test(e.key)) {
    e.preventDefault();
    appendDigit(e.key);
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleKeydown);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown);
  clearLockoutTimer();
  if (shakeTimer !== null) window.clearTimeout(shakeTimer);
});
</script>

<template>
  <div class="space-y-5">
    <!-- Terminal Info Header -->
    <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200/80 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3 min-w-0">
        <div
          v-if="binding.storeLogoUrl && !storeLogoFailed"
          class="w-10 h-10 rounded-xl bg-white border border-slate-200/80 p-1 shadow-xs flex items-center justify-center shrink-0 overflow-hidden"
        >
          <img
            :src="binding.storeLogoUrl"
            :alt="binding.storeName"
            class="w-full h-full object-contain"
            draggable="false"
            @error="storeLogoFailed = true"
          />
        </div>
        <div v-else class="w-10 h-10 rounded-xl bg-indigo-100 text-indigo-600 flex items-center justify-center shrink-0">
          <Store class="w-5 h-5" />
        </div>
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-900 truncate">{{ binding.storeName }}</p>
          <p class="text-xs text-slate-500 truncate">{{ binding.branchName }} • <span class="font-mono">{{ binding.tenantCode }}</span></p>
        </div>
      </div>

      <button
        v-if="selectedStaff"
        type="button"
        @click="backToStaffList"
        class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 text-xs font-semibold inline-flex items-center gap-1.5 shrink-0 cursor-pointer transition-colors"
      >
        <ArrowLeft class="w-3.5 h-3.5" />
        <span>Pilih Staf Lain</span>
      </button>
    </div>

    <!-- STEP 1: STAFF PICKER -->
    <div v-if="!selectedStaff" class="space-y-3.5">
      <div>
        <h2 class="text-base font-bold text-slate-900">Pilih Admin / Kasir</h2>
        <p class="text-xs text-slate-500 mt-0.5 leading-relaxed">
          Ketuk nama Anda lalu masukkan PIN. Pemilik toko (Owner) masuk melalui tab Email &amp; Sandi.
        </p>
      </div>

      <div v-if="eligibleStaff.length === 0" class="p-6 rounded-2xl border border-dashed border-slate-200 bg-slate-50/60 text-center space-y-3">
        <div class="space-y-1">
          <p class="text-sm font-semibold text-slate-700">Belum ada akun Admin atau Kasir</p>
          <p class="text-xs text-slate-500 leading-relaxed">
            Tambahkan staf Admin/Kasir beserta PIN di Pengaturan Toko, atau masuk sebagai Pemilik Toko melalui Email &amp; Sandi.
          </p>
        </div>
        <button
          type="button"
          @click="emit('switch-password')"
          class="inline-flex items-center justify-center gap-1.5 h-10 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold transition-all active:scale-[0.98] cursor-pointer shadow-xs"
        >
          <Mail class="w-3.5 h-3.5" />
          <span>Masuk dengan Email &amp; Sandi</span>
        </button>
      </div>

      <div v-else class="grid grid-cols-2 sm:grid-cols-3 gap-3 max-h-[300px] overflow-y-auto pr-0.5">
        <button
          v-for="(member, idx) in eligibleStaff"
          :key="member.id"
          type="button"
          :disabled="!member.has_pin"
          @click="selectStaff(member)"
          class="p-3.5 rounded-2xl border text-center flex flex-col items-center gap-2 transition-all"
          :class="
            member.has_pin
              ? 'border-slate-200/90 bg-white hover:border-indigo-400 hover:bg-indigo-50/30 hover:shadow-xs active:scale-[0.98] cursor-pointer'
              : 'border-slate-200/70 bg-slate-50/70 opacity-60 cursor-not-allowed'
          "
        >
          <div
            class="w-12 h-12 rounded-2xl font-bold text-sm flex items-center justify-center shrink-0"
            :class="member.has_pin ? avatarTone(idx) : 'bg-slate-200 text-slate-500'"
          >
            {{ getInitials(member.name) }}
          </div>
          <div class="w-full min-w-0">
            <p class="text-xs font-bold text-slate-900 truncate">{{ member.name }}</p>
            <span
              class="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border"
              :class="roleBadgeClass(member.roles)"
            >
              {{ roleLabel(member.roles) }}
            </span>
          </div>
          <p v-if="!member.has_pin" class="text-[10px] font-medium text-slate-400 leading-tight">
            PIN belum diatur
          </p>
        </button>
      </div>
    </div>

    <!-- STEP 2: 6-DIGIT TOUCH PIN NUMPAD -->
    <div v-else class="space-y-4">
      <!-- Selected Staff Chip -->
      <div class="flex items-center justify-center gap-2.5">
        <div class="w-9 h-9 rounded-xl bg-indigo-100 text-indigo-700 font-bold text-xs flex items-center justify-center">
          {{ getInitials(selectedStaff.name) }}
        </div>
        <div class="text-left">
          <p class="text-sm font-bold text-slate-900 leading-tight flex items-center gap-1.5">
            <span>{{ selectedStaff.name }}</span>
            <UserCheck class="w-3.5 h-3.5 text-indigo-600" />
          </p>
          <p class="text-[11px] text-slate-500">Masukkan 4–6 digit PIN Anda</p>
        </div>
      </div>

      <!-- Error / Lockout / Unauthorized Device Alert -->
      <div
        v-if="deviceNotAuthorized"
        class="p-3.5 rounded-2xl border bg-amber-50 border-amber-200 text-amber-900 text-xs space-y-2.5"
      >
        <div class="flex items-start gap-2.5">
          <ShieldAlert class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
          <div class="space-y-0.5">
            <p class="font-bold">Perangkat Belum Terdaftar</p>
            <p class="leading-relaxed">{{ errorMsg }}</p>
          </div>
        </div>
        <button
          type="button"
          @click="emit('switch-password')"
          class="w-full h-9 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold inline-flex items-center justify-center gap-1.5 cursor-pointer transition-colors"
        >
          <Mail class="w-3.5 h-3.5" />
          <span>Login Pemilik Toko (Email &amp; Sandi)</span>
        </button>
      </div>

      <div
        v-else-if="errorMsg || isLockedOut"
        class="p-3 rounded-xl border text-xs font-medium flex items-center gap-2"
        :class="
          isLockedOut
            ? 'bg-amber-50 border-amber-200 text-amber-900'
            : 'bg-red-50 border-red-200 text-red-700'
        "
      >
        <ShieldAlert class="w-4 h-4 shrink-0" />
        <span class="flex-1">{{ errorMsg }}</span>
        <span v-if="isLockedOut" class="font-mono font-bold px-2 py-0.5 rounded-lg bg-amber-100 text-amber-900 pos-num">
          {{ lockoutDisplay }}
        </span>
      </div>

      <!-- 6 PIN Dots Indicator -->
      <div
        class="flex items-center justify-center gap-3 py-1"
        :class="{ 'animate-pin-shake': shaking }"
      >
        <div
          v-for="idx in 6"
          :key="idx"
          class="w-10 h-11 rounded-xl border-2 flex items-center justify-center transition-all duration-150"
          :class="
            errorMsg && !pin.length
              ? 'border-red-300 bg-red-50/60'
              : idx <= pin.length
                ? 'border-indigo-600 bg-indigo-50 scale-105'
                : 'border-slate-200 bg-slate-50'
          "
        >
          <span
            v-if="idx <= pin.length"
            class="w-3 h-3 rounded-full bg-indigo-600"
          />
        </div>
      </div>

      <!-- Touch Numeric Keypad 3x4 -->
      <div class="grid grid-cols-3 gap-2.5 max-w-xs mx-auto">
        <button
          v-for="digit in ['1', '2', '3', '4', '5', '6', '7', '8', '9']"
          :key="digit"
          type="button"
          :disabled="auth.loading || isLockedOut"
          @click="appendDigit(digit)"
          class="h-14 rounded-xl border border-slate-200/90 bg-white hover:bg-slate-50 hover:border-slate-300 text-lg font-semibold text-slate-900 pos-num transition-all active:scale-95 disabled:opacity-40 cursor-pointer shadow-2xs"
        >
          {{ digit }}
        </button>

        <button
          type="button"
          :disabled="auth.loading || isLockedOut || pin.length === 0"
          @click="clearPin"
          class="h-14 rounded-xl border border-slate-200/90 bg-slate-50 hover:bg-slate-100 text-xs font-semibold text-slate-600 transition-all active:scale-95 disabled:opacity-40 cursor-pointer"
        >
          Hapus Semua
        </button>

        <button
          type="button"
          :disabled="auth.loading || isLockedOut"
          @click="appendDigit('0')"
          class="h-14 rounded-xl border border-slate-200/90 bg-white hover:bg-slate-50 hover:border-slate-300 text-lg font-semibold text-slate-900 pos-num transition-all active:scale-95 disabled:opacity-40 cursor-pointer shadow-2xs"
        >
          0
        </button>

        <button
          type="button"
          :disabled="auth.loading || isLockedOut || pin.length === 0"
          @click="backspace"
          class="h-14 rounded-xl border border-slate-200/90 bg-slate-50 hover:bg-slate-100 text-slate-600 flex items-center justify-center transition-all active:scale-95 disabled:opacity-40 cursor-pointer"
          aria-label="Hapus satu digit"
        >
          <Delete class="w-5 h-5" />
        </button>
      </div>

      <!-- Submit Button (mendukung PIN 4-5 digit & status loading saat auto-submit 6 digit) -->
      <div class="max-w-xs mx-auto">
        <button
          type="button"
          :disabled="auth.loading || isLockedOut || pin.length < 4"
          @click="submitPin"
          class="w-full h-12 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-sm font-semibold inline-flex items-center justify-center gap-2 transition-all active:scale-[0.98] cursor-pointer shadow-xs"
        >
          <Loader2 v-if="auth.loading" class="w-4 h-4 animate-spin" />
          <LogIn v-else class="w-4 h-4" />
          <span>{{ auth.loading ? 'Memverifikasi PIN...' : 'Masuk' }}</span>
        </button>
      </div>
    </div>

    <!-- Subtle Unbind Terminal Footer -->
    <div class="pt-3 border-t border-slate-100 flex items-center justify-between text-[11px] text-slate-400">
      <span class="inline-flex items-center gap-1">
        <Lock class="w-3 h-3" /> Kunci Terminal Aman
      </span>
      <button
        type="button"
        @click="emit('unbind')"
        class="text-slate-500 hover:text-red-600 font-medium transition-colors cursor-pointer"
      >
        Ganti Toko / Lepas Perangkat
      </button>
    </div>
  </div>
</template>
