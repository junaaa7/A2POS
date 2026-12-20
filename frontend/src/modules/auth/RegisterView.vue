<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  User,
  Mail,
  Phone,
  Lock,
  Eye,
  EyeOff,
  Store,
  MapPin,
  ArrowRight,
  ArrowLeft,
  Shirt,
  UtensilsCrossed,
  ShoppingBag,
  Wrench,
  CheckCircle2,
  Sparkles,
  ShieldCheck,
  Clock,
  RefreshCw,
} from 'lucide-vue-next';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import BrandLogo from '../../components/ui/BrandLogo.vue';
import OtpCodeInput from '../../components/auth/OtpCodeInput.vue';
import { isValidPhoneNumber, sanitizePhoneEvent, sanitizePhoneInput, sanitizePhonePasteEvent } from '../../utils/phone';

const auth = useAuthStore();
const router = useRouter();
const toast = useToast();

const step = ref<1 | 2 | 3>(1);
const errorMessage = ref('');
const fieldErrors = ref<Record<string, string>>({});
const showPassword = ref(false);
const showPasswordConfirm = ref(false);

// OTP state
const otpInputRef = ref<InstanceType<typeof OtpCodeInput> | null>(null);
const otpCode = ref('');
const otpEmail = ref('');
const expiresRemainingSeconds = ref(0);
const resendCooldownSeconds = ref(0);
const resendingOtp = ref(false);
let countdownTimer: number | null = null;

const form = reactive({
  owner_name: '',
  email: '',
  phone: '',
  password: '',
  password_confirmation: '',
  store_name: '',
  address: '',
  business_type: 'retail' as 'retail' | 'fashion' | 'cafe_restaurant' | 'grocery' | 'service' | 'general',
});

const businessOptions = [
  {
    key: 'fashion' as const,
    title: 'Retail & Fashion',
    desc: 'Varian ukuran & warna, SKU per varian',
    icon: Shirt,
  },
  {
    key: 'cafe_restaurant' as const,
    title: 'Cafe & Restoran',
    desc: 'Denah meja, topping & layar dapur (KDS)',
    icon: UtensilsCrossed,
  },
  {
    key: 'grocery' as const,
    title: 'Grocery & Minimarket',
    desc: 'Multi-satuan (pcs/dus) & harga grosir',
    icon: ShoppingBag,
  },
  {
    key: 'service' as const,
    title: 'Usaha Jasa',
    desc: 'Layanan non-stok, penugasan teknisi/staf',
    icon: Wrench,
  },
  {
    key: 'general' as const,
    title: 'Toko Umum',
    desc: 'Kasir ringkas, inventori & laporan lengkap',
    icon: Store,
  },
];

const formattedExpiry = computed(() => {
  const sec = Math.max(0, expiresRemainingSeconds.value);
  const mins = Math.floor(sec / 60);
  const rem = sec % 60;
  return `${String(mins).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
});

const isOtpExpired = computed(() => step.value === 3 && expiresRemainingSeconds.value <= 0);
const canSubmitOtp = computed(() => otpCode.value.length === 6 && !isOtpExpired.value && !auth.loading);

const stepHeading = computed(() => {
  if (step.value === 1) return 'Buat Akun Pemilik Toko';
  if (step.value === 2) return 'Profil Toko & Jenis Usaha';
  return 'Verifikasi Email Anda';
});

const stepSubtitle = computed(() => {
  if (step.value === 1) return 'Langkah 1 dari 3 — Informasi login pemilik usaha';
  if (step.value === 2) return 'Langkah 2 dari 3 — Sesuaikan modul kasir usaha Anda';
  return 'Langkah 3 dari 3 — Masukkan kode OTP 6 digit dari email Anda';
});

function stopCountdownTimer() {
  if (countdownTimer !== null) {
    window.clearInterval(countdownTimer);
    countdownTimer = null;
  }
}

function startCountdownTimer(expiresSeconds: number, cooldownSeconds: number) {
  expiresRemainingSeconds.value = Math.max(0, Math.floor(expiresSeconds));
  resendCooldownSeconds.value = Math.max(0, Math.floor(cooldownSeconds));
  stopCountdownTimer();

  countdownTimer = window.setInterval(() => {
    if (expiresRemainingSeconds.value > 0) {
      expiresRemainingSeconds.value -= 1;
    }
    if (resendCooldownSeconds.value > 0) {
      resendCooldownSeconds.value -= 1;
    }
    if (expiresRemainingSeconds.value <= 0 && resendCooldownSeconds.value <= 0) {
      stopCountdownTimer();
    }
  }, 1000);
}

function clearErrors() {
  errorMessage.value = '';
  fieldErrors.value = {};
}

function extractFieldErrors(errorsObj: Record<string, string[] | string> | undefined): Record<string, string> {
  const mapped: Record<string, string> = {};
  if (!errorsObj) return mapped;
  for (const [key, val] of Object.entries(errorsObj)) {
    mapped[key] = Array.isArray(val) ? String(val[0] ?? '') : String(val ?? '');
  }
  return mapped;
}

function goToStep2() {
  clearErrors();
  if (!form.owner_name.trim() || !form.email.trim()) {
    errorMessage.value = 'Nama lengkap dan alamat email wajib diisi.';
    return;
  }
  form.phone = sanitizePhoneInput(form.phone, 13);
  if (form.phone && !isValidPhoneNumber(form.phone, 13)) {
    errorMessage.value = 'Nomor HP / WhatsApp hanya boleh berisi angka dan maksimal 13 digit.';
    fieldErrors.value.phone = errorMessage.value;
    return;
  }
  if (form.password.length < 8) {
    errorMessage.value = 'Kata sandi minimal 8 karakter.';
    fieldErrors.value.password = errorMessage.value;
    return;
  }
  if (form.password !== form.password_confirmation) {
    errorMessage.value = 'Konfirmasi kata sandi tidak cocok.';
    fieldErrors.value.password_confirmation = errorMessage.value;
    return;
  }
  step.value = 2;
}

async function requestOtpAndProceed() {
  clearErrors();
  if (!form.store_name.trim()) {
    errorMessage.value = 'Nama toko/usaha wajib diisi.';
    fieldErrors.value.store_name = errorMessage.value;
    return;
  }
  const cleanPhone = sanitizePhoneInput(form.phone, 13);
  form.phone = cleanPhone;
  if (cleanPhone && !isValidPhoneNumber(cleanPhone, 13)) {
    errorMessage.value = 'Nomor HP / WhatsApp hanya boleh berisi angka dan maksimal 13 digit.';
    fieldErrors.value.phone = errorMessage.value;
    step.value = 1;
    return;
  }

  try {
    const res = await auth.requestRegisterOtp({
      owner_name: form.owner_name.trim(),
      email: form.email.trim(),
      phone: cleanPhone || undefined,
      password: form.password,
      password_confirmation: form.password_confirmation,
      store_name: form.store_name.trim(),
      address: form.address.trim() || undefined,
      business_type: form.business_type,
    });

    otpEmail.value = res.email || form.email.trim().toLowerCase();
    otpCode.value = '';
    step.value = 3;
    startCountdownTimer(res.expires_in_seconds ?? 300, res.resend_cooldown_seconds ?? 60);
    toast.success(`Kode OTP telah dikirim ke ${otpEmail.value}.`);
    await nextTick();
    otpInputRef.value?.focusFirst();
  } catch (err: any) {
    const status = err.response?.status;
    const data = err.response?.data;

    // Jika cooldown aktif untuk email yang sama, arahkan ke layar OTP sambil tampilkan sisa waktu
    if (status === 429 && data?.code === 'OTP_COOLDOWN' && Number(data?.retry_after_seconds) > 0) {
      otpEmail.value = form.email.trim().toLowerCase();
      step.value = 3;
      const retrySec = Number(data.retry_after_seconds);
      startCountdownTimer(Math.max(expiresRemainingSeconds.value, 240), retrySec);
      errorMessage.value = data.message || `Tunggu ${retrySec} detik sebelum meminta kode OTP baru.`;
      return;
    }

    const mapped = extractFieldErrors(data?.errors);
    fieldErrors.value = mapped;
    const firstErr = Object.values(mapped)[0] || null;
    errorMessage.value = String(firstErr || data?.message || 'Gagal mengirim kode OTP. Periksa kembali data Anda.');

    if (mapped.email || mapped.password || mapped.owner_name || mapped.phone) {
      step.value = 1;
    }
  }
}

async function submitVerifyOtp(codeOverride?: string) {
  const code = typeof codeOverride === 'string' ? codeOverride : otpCode.value;
  if (code.length !== 6 || isOtpExpired.value || auth.loading) return;
  clearErrors();

  try {
    await auth.verifyRegisterOtp(otpEmail.value || form.email.trim(), code);
    stopCountdownTimer();
    toast.success(`Selamat datang di A2POS! Toko "${form.store_name}" siap digunakan.`);
    await router.push('/');
  } catch (err: any) {
    const data = err.response?.data;
    const mapped = extractFieldErrors(data?.errors);
    fieldErrors.value = mapped;
    const firstErr = Object.values(mapped)[0] || null;
    errorMessage.value = String(firstErr || data?.message || 'Verifikasi kode OTP gagal.');
    otpCode.value = '';
    await nextTick();
    otpInputRef.value?.focusFirst();
  }
}

async function handleResendOtp() {
  if (resendCooldownSeconds.value > 0 || resendingOtp.value || !otpEmail.value) return;
  clearErrors();
  resendingOtp.value = true;

  try {
    const res = await auth.resendRegisterOtp(otpEmail.value);
    otpCode.value = '';
    startCountdownTimer(res.expires_in_seconds ?? 300, res.resend_cooldown_seconds ?? 60);
    toast.success(`Kode OTP baru telah dikirim ke ${otpEmail.value}.`);
    await nextTick();
    otpInputRef.value?.focusFirst();
  } catch (err: any) {
    const status = err.response?.status;
    const data = err.response?.data;
    if (status === 429 && Number(data?.retry_after_seconds) > 0) {
      resendCooldownSeconds.value = Number(data.retry_after_seconds);
      if (countdownTimer === null) {
        startCountdownTimer(expiresRemainingSeconds.value, resendCooldownSeconds.value);
      }
    }
    const mapped = extractFieldErrors(data?.errors);
    const firstErr = Object.values(mapped)[0] || null;
    errorMessage.value = String(firstErr || data?.message || 'Gagal mengirim ulang kode OTP.');
  } finally {
    resendingOtp.value = false;
  }
}

function handleChangeEmail() {
  clearErrors();
  otpCode.value = '';
  step.value = 1;
}

onBeforeUnmount(() => {
  stopCountdownTimer();
});
</script>

<template>
  <div class="min-h-screen bg-slate-50 grid grid-cols-1 lg:grid-cols-12">
    <!-- Left Brand Showcase (Desktop) -->
    <aside class="hidden lg:flex lg:col-span-5 bg-indigo-600 text-white p-12 flex-col justify-between relative overflow-hidden">
      <div class="absolute -right-24 -top-24 w-80 h-80 rounded-full bg-indigo-500/40 blur-3xl pointer-events-none" />

      <div class="relative z-10">
        <BrandLogo variant="full" surface="pill" size="lg" />
      </div>

      <div class="relative z-10 space-y-6 my-auto">
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 text-xs font-semibold">
          <Sparkles class="w-3.5 h-3.5 text-amber-300" /> Uji Coba Gratis 14 Hari
        </span>
        <h2 class="text-3xl font-bold tracking-tight leading-tight">
          Siapkan kasir digital usaha Anda dalam 2 menit.
        </h2>
        <p class="text-sm text-indigo-100 leading-relaxed">
          Pilih jenis usaha Anda saat pendaftaran, verifikasi alamat email lewat kode OTP, dan A2POS otomatis menyesuaikan modul fitur, satuan, dan tampilan kasir tanpa pengaturan rumit.
        </p>

        <div class="space-y-3 pt-2 text-sm text-indigo-50">
          <div class="flex items-center gap-2.5">
            <CheckCircle2 class="w-4 h-4 text-green-300 shrink-0" />
            <span>Otomatis siap cabang utama & 4 metode pembayaran</span>
          </div>
          <div class="flex items-center gap-2.5">
            <CheckCircle2 class="w-4 h-4 text-green-300 shrink-0" />
            <span>Dukungan penuh cetak struk thermal 58mm & 80mm</span>
          </div>
          <div class="flex items-center gap-2.5">
            <CheckCircle2 class="w-4 h-4 text-green-300 shrink-0" />
            <span>Verifikasi email OTP & backup data penuh (.zip) milik Anda</span>
          </div>
        </div>
      </div>

      <p class="relative z-10 text-xs text-indigo-200">© {{ new Date().getFullYear() }} A2POS</p>
    </aside>

    <!-- Right 3-Step Registration Form (Owner -> Store -> OTP) -->
    <main class="lg:col-span-7 flex items-center justify-center p-5 sm:p-8">
      <div class="w-full max-w-xl space-y-5">
        <div class="lg:hidden flex justify-center">
          <BrandLogo variant="horizontal" surface="pill" size="md" subtitle="Daftar Akun Toko Baru" />
        </div>

        <div class="card-surface p-6 sm:p-8 space-y-6">
          <!-- Step Indicator -->
          <div class="flex items-center justify-between gap-4">
            <div>
              <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">
                {{ stepHeading }}
              </h1>
              <p class="text-xs sm:text-sm text-slate-500 mt-1">
                {{ stepSubtitle }}
              </p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
              <span class="h-2 w-6 sm:w-7 rounded-full bg-indigo-600" />
              <span class="h-2 w-6 sm:w-7 rounded-full transition-colors" :class="step >= 2 ? 'bg-indigo-600' : 'bg-slate-200'" />
              <span class="h-2 w-6 sm:w-7 rounded-full transition-colors" :class="step === 3 ? 'bg-indigo-600' : 'bg-slate-200'" />
            </div>
          </div>

          <div
            v-if="errorMessage"
            class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-xs font-medium text-red-700"
          >
            {{ errorMessage }}
          </div>

          <!-- STEP 1: DATA OWNER -->
          <form v-if="step === 1" @submit.prevent="goToStep2" class="space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div class="sm:col-span-2">
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Lengkap Pemilik *</label>
                <div class="relative">
                  <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input v-model="form.owner_name" required placeholder="Contoh: Budi Santoso" class="field-input h-11 pl-11 pr-4" />
                </div>
                <p v-if="fieldErrors.owner_name" class="text-[11px] text-red-600 mt-1">{{ fieldErrors.owner_name }}</p>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Email / Gmail *</label>
                <div class="relative">
                  <Mail class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="form.email"
                    type="email"
                    required
                    placeholder="namaanda@gmail.com"
                    class="field-input h-11 pl-11 pr-4"
                    :class="fieldErrors.email ? 'border-red-400 focus:border-red-500' : ''"
                  />
                </div>
                <p v-if="fieldErrors.email" class="text-[11px] text-red-600 mt-1">{{ fieldErrors.email }}</p>
                <p v-else class="text-[11px] text-slate-400 mt-1">Kode OTP 6 digit akan dikirim ke email ini.</p>
              </div>

              <div>
                <div class="flex items-center justify-between mb-1.5">
                  <label class="block text-xs font-semibold text-slate-700">Nomor HP / WhatsApp</label>
                  <span
                    class="text-[11px] pos-num"
                    :class="form.phone.length > 0 ? 'text-indigo-600 font-semibold' : 'text-slate-400'"
                  >
                    {{ form.phone.length > 0 ? `${form.phone.length}/13 digit` : 'Maks. 13 digit' }}
                  </span>
                </div>
                <div class="relative">
                  <Phone class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="form.phone"
                    type="tel"
                    inputmode="numeric"
                    maxlength="13"
                    pattern="[0-9]*"
                    autocomplete="tel"
                    placeholder="081234567890"
                    class="field-input h-11 pl-11 pr-4 pos-num"
                    @input="form.phone = sanitizePhoneEvent($event, 13)"
                    @paste="form.phone = sanitizePhonePasteEvent($event, 13)"
                  />
                </div>
                <p v-if="fieldErrors.phone" class="text-[11px] text-red-600 mt-1">{{ fieldErrors.phone }}</p>
                <p v-else class="text-[11px] text-slate-400 mt-1">Angka saja, tanpa spasi atau tanda hubung.</p>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Kata Sandi *</label>
                <div class="relative">
                  <Lock class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="form.password"
                    :type="showPassword ? 'text' : 'password'"
                    minlength="8"
                    required
                    placeholder="Minimal 8 karakter"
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
                <p v-if="fieldErrors.password" class="text-[11px] text-red-600 mt-1">{{ fieldErrors.password }}</p>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Ulangi Kata Sandi *</label>
                <div class="relative">
                  <Lock class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="form.password_confirmation"
                    :type="showPasswordConfirm ? 'text' : 'password'"
                    minlength="8"
                    required
                    placeholder="Ketik ulang kata sandi"
                    class="field-input h-11 pl-11 pr-11"
                  />
                  <button
                    type="button"
                    @click="showPasswordConfirm = !showPasswordConfirm"
                    class="absolute right-3 top-1/2 -translate-y-1/2 z-10 p-1 rounded-lg text-slate-400 hover:text-slate-600 transition-colors cursor-pointer"
                    :aria-label="showPasswordConfirm ? 'Sembunyikan konfirmasi kata sandi' : 'Tampilkan konfirmasi kata sandi'"
                  >
                    <EyeOff v-if="showPasswordConfirm" class="w-4 h-4" />
                    <Eye v-else class="w-4 h-4" />
                  </button>
                </div>
              </div>
            </div>

            <AppButton type="submit" variant="primary" size="lg" block>
              <span>Lanjut ke Profil Toko</span>
              <ArrowRight class="w-4 h-4" />
            </AppButton>
          </form>

          <!-- STEP 2: STORE PROFILE & BUSINESS TYPE -->
          <form v-else-if="step === 2" @submit.prevent="requestOtpAndProceed" class="space-y-4">
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Toko / Usaha *</label>
              <div class="relative">
                <Store class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                <input v-model="form.store_name" required placeholder="Contoh: Kopi Nusantara / Minimarket Berkah" class="field-input h-11 pl-11 pr-4" />
              </div>
              <p v-if="fieldErrors.store_name" class="text-[11px] text-red-600 mt-1">{{ fieldErrors.store_name }}</p>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alamat Toko (Opsional)</label>
              <div class="relative">
                <MapPin class="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none z-10" />
                <textarea v-model="form.address" rows="2" placeholder="Jl. Sudirman No. 12, Jakarta" class="field-input pl-11 pr-4" />
              </div>
            </div>

            <div class="space-y-2">
              <label class="block text-xs font-semibold text-slate-700">Pilih Jenis Usaha Anda *</label>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <button
                  v-for="opt in businessOptions"
                  :key="opt.key"
                  type="button"
                  @click="form.business_type = opt.key"
                  class="text-left p-3.5 rounded-xl border-2 transition-all cursor-pointer"
                  :class="
                    form.business_type === opt.key
                      ? 'border-indigo-600 bg-indigo-50/60'
                      : 'border-slate-200 bg-white hover:border-slate-300'
                  "
                >
                  <div class="flex items-center gap-2 text-sm font-semibold text-slate-900">
                    <component
                      :is="opt.icon"
                      class="w-4 h-4 shrink-0"
                      :class="form.business_type === opt.key ? 'text-indigo-600' : 'text-slate-400'"
                    />
                    <span>{{ opt.title }}</span>
                  </div>
                  <p class="text-[11px] text-slate-500 mt-1 leading-snug">{{ opt.desc }}</p>
                </button>
              </div>
            </div>

            <div class="flex gap-2.5 pt-2">
              <AppButton type="button" variant="secondary" size="lg" :disabled="auth.loading" @click="step = 1">
                <ArrowLeft class="w-4 h-4" />
                <span>Kembali</span>
              </AppButton>
              <AppButton type="submit" variant="primary" size="lg" class="flex-1" :loading="auth.loading">
                <span>{{ auth.loading ? 'Mengirim kode OTP...' : 'Kirim Kode OTP & Lanjutkan' }}</span>
                <ArrowRight v-if="!auth.loading" class="w-4 h-4" />
              </AppButton>
            </div>
          </form>

          <!-- STEP 3: VERIFIKASI KODE OTP EMAIL -->
          <form v-else @submit.prevent="submitVerifyOtp()" class="space-y-5">
            <div class="p-4 rounded-2xl bg-indigo-50/70 border border-indigo-200/80 flex items-start gap-3">
              <div class="w-10 h-10 rounded-xl bg-indigo-600 text-white flex items-center justify-center shrink-0">
                <ShieldCheck class="w-5 h-5" />
              </div>
              <div class="min-w-0 flex-1 space-y-1">
                <p class="text-xs sm:text-sm text-slate-700 leading-relaxed">
                  Kami telah mengirimkan kode verifikasi 6 digit ke
                  <strong class="text-indigo-900 break-all">{{ otpEmail || form.email }}</strong>.
                  Cek folder <strong>Inbox</strong> atau <strong>Spam</strong>.
                </p>
                <button
                  type="button"
                  :disabled="auth.loading || resendingOtp"
                  @click="handleChangeEmail"
                  class="inline-flex items-center gap-1 text-xs font-bold text-indigo-600 hover:text-indigo-700 cursor-pointer disabled:opacity-50"
                >
                  <ArrowLeft class="w-3.5 h-3.5" />
                  <span>Ubah Email</span>
                </button>
              </div>
            </div>

            <div class="space-y-2.5">
              <div class="flex items-center justify-between gap-2">
                <label class="text-xs font-bold text-slate-700">Masukkan Kode OTP (6 Digit)</label>
                <span
                  class="inline-flex items-center gap-1 text-xs font-bold pos-num px-2.5 py-0.5 rounded-full border"
                  :class="
                    isOtpExpired
                      ? 'bg-red-50 text-red-700 border-red-200'
                      : 'bg-slate-100 text-slate-700 border-slate-200'
                  "
                >
                  <Clock class="w-3.5 h-3.5" />
                  <span>{{ isOtpExpired ? 'Kedaluwarsa' : formattedExpiry }}</span>
                </span>
              </div>

              <OtpCodeInput
                ref="otpInputRef"
                v-model="otpCode"
                :disabled="auth.loading"
                :has-error="Boolean(errorMessage || isOtpExpired)"
                @complete="submitVerifyOtp"
              />

              <p v-if="isOtpExpired" class="text-xs font-medium text-red-600 text-center">
                Kode OTP telah kedaluwarsa. Klik <strong>Kirim Ulang Kode OTP</strong> di bawah untuk mendapatkan kode baru.
              </p>
              <p v-else class="text-[11px] text-slate-400 text-center">
                Tips: Anda dapat langsung menempel (paste) 6 digit kode dari email Gmail.
              </p>
            </div>

            <AppButton
              type="submit"
              variant="primary"
              size="lg"
              block
              :loading="auth.loading"
              :disabled="!canSubmitOtp"
            >
              <CheckCircle2 v-if="!auth.loading" class="w-4 h-4" />
              <span>{{ auth.loading ? 'Memverifikasi...' : 'Verifikasi & Masuk' }}</span>
            </AppButton>

            <div class="flex flex-col sm:flex-row items-center justify-between gap-2 pt-1 text-xs">
              <span class="text-slate-500">Belum menerima email kode OTP?</span>
              <button
                type="button"
                :disabled="resendCooldownSeconds > 0 || resendingOtp || auth.loading"
                @click="handleResendOtp"
                class="inline-flex items-center gap-1.5 font-bold transition-colors cursor-pointer disabled:cursor-not-allowed"
                :class="
                  resendCooldownSeconds > 0 || resendingOtp
                    ? 'text-slate-400'
                    : 'text-indigo-600 hover:text-indigo-700'
                "
              >
                <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': resendingOtp }" />
                <span v-if="resendingOtp">Mengirim ulang...</span>
                <span v-else-if="resendCooldownSeconds > 0" class="pos-num">
                  Kirim ulang dalam {{ resendCooldownSeconds }} dtk
                </span>
                <span v-else>Kirim Ulang Kode OTP</span>
              </button>
            </div>
          </form>

          <div class="pt-4 border-t border-slate-100 text-center text-xs text-slate-500">
            Sudah punya akun A2POS?
            <RouterLink to="/login" class="font-semibold text-indigo-600 hover:text-indigo-700 ml-1">
              Masuk di sini
            </RouterLink>
          </div>
        </div>
      </div>
    </main>
  </div>
</template>
