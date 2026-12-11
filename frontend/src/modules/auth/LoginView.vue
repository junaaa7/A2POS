<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  Lock,
  Mail,
  Eye,
  EyeOff,
  ArrowRight,
  WifiOff,
  ShieldCheck,
  ShieldAlert,
  Zap,
  TrendingUp,
  CheckCircle2,
  KeyRound,
} from 'lucide-vue-next';
import { DEVICE_REVOKED_NOTICE_KEY } from '../../services/api/http';
import { useAuthStore, type UserSession } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import BrandLogo from '../../components/ui/BrandLogo.vue';
import PinNumpadPanel from '../../components/auth/PinNumpadPanel.vue';

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();

const email = ref('');
const password = ref('');
const showPassword = ref(false);
const errorMessage = ref('');
const deviceAlert = ref<{
  code: 'DEVICE_NOT_AUTHORIZED' | 'DEVICE_QUOTA_EXCEEDED' | 'DEVICE_REVOKED';
  title: string;
  description: string;
} | null>(null);

onMounted(() => {
  const revokedMsg = sessionStorage.getItem(DEVICE_REVOKED_NOTICE_KEY);
  if (revokedMsg) {
    sessionStorage.removeItem(DEVICE_REVOKED_NOTICE_KEY);
    deviceAlert.value = {
      code: 'DEVICE_REVOKED',
      title: 'Akses Perangkat Dicabut',
      description: revokedMsg,
    };
  }
});

const hasBinding = computed(() => Boolean(auth.terminalBinding?.tenantCode));

const loginMode = ref<'pin' | 'password'>(
  route.query.mode === 'pin' && hasBinding.value ? 'pin' : hasBinding.value ? 'pin' : 'password'
);

watch(
  () => [route.query.mode, hasBinding.value] as const,
  ([mode, bound]) => {
    if (!bound) {
      loginMode.value = 'password';
    } else if (mode === 'pin') {
      loginMode.value = 'pin';
    }
  }
);

function redirectAfterAuth(loggedUser: UserSession | null, fromPin = false) {
  const returnPath = auth.consumeLockReturnPath();
  if (loggedUser?.roles.includes('super_admin')) {
    router.push('/super-admin');
    return;
  }
  if (fromPin) {
    const isCashierOnly = !auth.can('dashboard.view') && auth.can('pos.access');
    if (isCashierOnly || (returnPath === '/pos' && auth.can('pos.access'))) {
      router.push('/pos');
      return;
    }
  }
  if (auth.can('dashboard.view')) {
    router.push('/');
  } else {
    router.push('/pos');
  }
}

async function submit() {
  errorMessage.value = '';
  deviceAlert.value = null;
  try {
    await auth.login(email.value, password.value);
    redirectAfterAuth(auth.user, false);
  } catch (err: any) {
    const code = err.response?.data?.code;
    if (code === 'DEVICE_NOT_AUTHORIZED') {
      deviceAlert.value = {
        code: 'DEVICE_NOT_AUTHORIZED',
        title: 'Perangkat Belum Terdaftar',
        description:
          'Perangkat ini belum diaktifkan sebagai terminal resmi toko. Silakan minta Pemilik Toko (Owner) login terlebih dahulu di perangkat ini.',
      };
      return;
    }
    if (code === 'DEVICE_QUOTA_EXCEEDED') {
      const used = err.response?.data?.used_devices;
      const max = err.response?.data?.max_devices;
      const quotaSuffix = used !== undefined && max !== undefined ? ` (${used}/${max})` : '';
      deviceAlert.value = {
        code: 'DEVICE_QUOTA_EXCEEDED',
        title: `Kuota Perangkat Penuh${quotaSuffix}`,
        description:
          'Seluruh slot perangkat pada paket lisensi Anda sudah terpakai. Lepas perangkat lama melalui menu Lisensi & Backup di perangkat terdaftar, atau hubungi layanan A2POS untuk upgrade paket.',
      };
      return;
    }
    errorMessage.value = err.response?.data?.message || 'Gagal masuk. Periksa kembali email dan kata sandi Anda.';
  }
}

function handlePinAuthenticated(loggedUser: UserSession) {
  toast.success(`Selamat bekerja, ${loggedUser.name}!`);
  redirectAfterAuth(loggedUser, true);
}

function handleUnbindTerminal() {
  auth.unbindTerminal();
  loginMode.value = 'password';
  if (route.query.mode) {
    router.replace({ path: '/login' });
  }
  toast.info('Ikatan terminal perangkat dilepas. Masuk dengan Email & Sandi untuk mengganti toko.');
}
</script>

<template>
  <div class="min-h-screen bg-slate-50 grid grid-cols-1 lg:grid-cols-12">
    <!-- Left Brand Showcase (Desktop >= lg) -->
    <aside class="hidden lg:flex lg:col-span-6 xl:col-span-5 bg-indigo-600 text-white p-10 xl:p-14 flex-col justify-between relative overflow-hidden">
      <div class="absolute -right-24 -top-24 w-80 h-80 rounded-full bg-indigo-500/40 blur-3xl pointer-events-none" />
      <div class="absolute -left-20 -bottom-24 w-80 h-80 rounded-full bg-indigo-800/50 blur-3xl pointer-events-none" />

      <div class="relative z-10">
        <BrandLogo variant="full" surface="pill" size="lg" />
      </div>

      <div class="relative z-10 space-y-8 my-auto py-8">
        <div class="space-y-3">
          <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 text-xs font-semibold text-indigo-50">
            <CheckCircle2 class="w-3.5 h-3.5" /> Siap Online & Offline (PWA)
          </span>
          <h2 class="text-3xl xl:text-4xl font-bold tracking-tight leading-tight">
            Kasir cepat, stok akurat, laporan langsung rapi.
          </h2>
          <p class="text-sm text-indigo-100 leading-relaxed max-w-md">
            Dirancang khusus untuk UMKM modern — retail, fashion, cafe, minimarket, hingga usaha jasa dalam satu platform multi-cabang.
          </p>
        </div>

        <!-- Clean Visual Metric Cards -->
        <div class="grid grid-cols-2 gap-3 max-w-md">
          <div class="rounded-2xl bg-white/12 backdrop-blur-sm border border-white/15 p-4">
            <div class="flex items-center justify-between text-indigo-200 text-xs">
              <span>Ganti Kasir Cepat</span>
              <Zap class="w-4 h-4 text-amber-300" />
            </div>
            <p class="text-xl font-bold mt-2 pos-num">2 Detik</p>
            <p class="text-[11px] text-indigo-200 mt-0.5">Numpad PIN 6 digit & kunci layar</p>
          </div>
          <div class="rounded-2xl bg-white/12 backdrop-blur-sm border border-white/15 p-4">
            <div class="flex items-center justify-between text-indigo-200 text-xs">
              <span>Laba Historis</span>
              <TrendingUp class="w-4 h-4 text-green-300" />
            </div>
            <p class="text-xl font-bold mt-2 pos-num">Real-Time</p>
            <p class="text-[11px] text-indigo-200 mt-0.5">Ekspor PDF & Excel sekali klik</p>
          </div>
        </div>

        <ul class="space-y-3 text-sm text-indigo-50">
          <li class="flex items-center gap-3">
            <div class="w-8 h-8 rounded-xl bg-white/15 flex items-center justify-center shrink-0">
              <WifiOff class="w-4 h-4" />
            </div>
            <span>Tetap bisa melayani transaksi dan cetak struk saat internet putus.</span>
          </li>
          <li class="flex items-center gap-3">
            <div class="w-8 h-8 rounded-xl bg-white/15 flex items-center justify-center shrink-0">
              <ShieldCheck class="w-4 h-4" />
            </div>
            <span>Isolasi multi-tenant, RBAC staf, dan keamanan lisensi Ed25519.</span>
          </li>
        </ul>
      </div>

      <p class="relative z-10 text-xs text-indigo-200">
        © {{ new Date().getFullYear() }} A2POS • Point of Sale System
      </p>
    </aside>

    <!-- Right Auth Form -->
    <main class="lg:col-span-6 xl:col-span-7 flex items-center justify-center p-5 sm:p-8">
      <div class="w-full max-w-md space-y-6">
        <!-- Mobile/Tablet Logo -->
        <div class="lg:hidden flex justify-center">
          <BrandLogo variant="horizontal" surface="pill" size="md" />
        </div>

        <div class="card-surface p-6 sm:p-8 space-y-5">
          <!-- Segmented Mode Switcher (hanya tampil jika terminal sudah terikat ke toko) -->
          <div
            v-if="hasBinding"
            class="grid grid-cols-2 p-1 rounded-xl bg-slate-100 border border-slate-200/70"
          >
            <button
              type="button"
              @click="loginMode = 'pin'"
              class="h-10 rounded-lg text-xs font-bold inline-flex items-center justify-center gap-1.5 transition-all cursor-pointer"
              :class="
                loginMode === 'pin'
                  ? 'bg-white text-indigo-600 shadow-2xs'
                  : 'text-slate-600 hover:text-slate-900'
              "
            >
              <KeyRound class="w-3.5 h-3.5" />
              <span>PIN Kasir</span>
            </button>
            <button
              type="button"
              @click="loginMode = 'password'"
              class="h-10 rounded-lg text-xs font-bold inline-flex items-center justify-center gap-1.5 transition-all cursor-pointer"
              :class="
                loginMode === 'password'
                  ? 'bg-white text-indigo-600 shadow-2xs'
                  : 'text-slate-600 hover:text-slate-900'
              "
            >
              <Mail class="w-3.5 h-3.5" />
              <span>Email & Sandi</span>
            </button>
          </div>

          <!-- MODE 1: QUICK PIN NUMPAD -->
          <PinNumpadPanel
            v-if="hasBinding && loginMode === 'pin' && auth.terminalBinding"
            :binding="auth.terminalBinding"
            @authenticated="handlePinAuthenticated"
            @unbind="handleUnbindTerminal"
            @switch-password="loginMode = 'password'"
          />

          <!-- MODE 2: EMAIL & PASSWORD -->
          <template v-else>
            <div>
              <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Masuk ke A2POS</h1>
              <p class="text-sm text-slate-500 mt-1">Masukkan email dan kata sandi akun toko Anda.</p>
            </div>

            <div
              v-if="deviceAlert"
              class="p-3.5 rounded-2xl border flex items-start gap-3 text-xs"
              :class="
                deviceAlert.code === 'DEVICE_QUOTA_EXCEEDED'
                  ? 'bg-red-50 border-red-200 text-red-900'
                  : 'bg-amber-50 border-amber-200 text-amber-900'
              "
            >
              <ShieldAlert
                class="w-4 h-4 shrink-0 mt-0.5"
                :class="deviceAlert.code === 'DEVICE_QUOTA_EXCEEDED' ? 'text-red-600' : 'text-amber-600'"
              />
              <div class="space-y-0.5">
                <p class="font-bold">{{ deviceAlert.title }}</p>
                <p class="leading-relaxed opacity-90">{{ deviceAlert.description }}</p>
              </div>
            </div>

            <div
              v-else-if="errorMessage"
              class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-xs font-medium text-red-700"
            >
              {{ errorMessage }}
            </div>

            <form @submit.prevent="submit" class="space-y-4">
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alamat Email</label>
                <div class="relative">
                  <Mail class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="email"
                    type="email"
                    required
                    autocomplete="email"
                    placeholder="owner@tokoanda.id"
                    class="field-input h-11 pl-11 pr-4"
                  />
                </div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kata Sandi</label>
                <div class="relative">
                  <Lock class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="password"
                    :type="showPassword ? 'text' : 'password'"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                    class="field-input h-11 pl-11 pr-11"
                  />
                  <button
                    type="button"
                    @click="showPassword = !showPassword"
                    class="absolute right-3 top-1/2 -translate-y-1/2 z-10 p-1 rounded-lg text-slate-400 hover:text-slate-600 transition-colors cursor-pointer"
                    :aria-label="showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'"
                  >
                    <EyeOff v-if="showPassword" class="w-4 h-4" />
                    <Eye v-else class="w-4 h-4" />
                  </button>
                </div>
              </div>

              <AppButton type="submit" variant="primary" size="lg" block :loading="auth.loading">
                <span>{{ auth.loading ? 'Memproses...' : 'Masuk ke Kasir & Dashboard' }}</span>
                <ArrowRight v-if="!auth.loading" class="w-4 h-4" />
              </AppButton>
            </form>

            <div class="pt-4 border-t border-slate-100 text-center text-xs text-slate-500">
              Belum memiliki akun toko A2POS?
              <RouterLink to="/register" class="font-semibold text-indigo-600 hover:text-indigo-700 ml-1">
                Daftar Gratis Sekarang
              </RouterLink>
            </div>
          </template>
        </div>
      </div>
    </main>
  </div>
</template>
