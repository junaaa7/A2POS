<script setup lang="ts">
import { reactive, ref } from 'vue';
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
} from 'lucide-vue-next';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';

const auth = useAuthStore();
const router = useRouter();
const toast = useToast();

const step = ref<1 | 2>(1);
const errorMessage = ref('');
const showPassword = ref(false);
const showPasswordConfirm = ref(false);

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

function goToStep2() {
  errorMessage.value = '';
  if (!form.owner_name.trim() || !form.email.trim()) {
    errorMessage.value = 'Nama lengkap dan alamat email wajib diisi.';
    return;
  }
  if (form.password.length < 8) {
    errorMessage.value = 'Kata sandi minimal 8 karakter.';
    return;
  }
  if (form.password !== form.password_confirmation) {
    errorMessage.value = 'Konfirmasi kata sandi tidak cocok.';
    return;
  }
  step.value = 2;
}

async function submitRegister() {
  errorMessage.value = '';
  if (!form.store_name.trim()) {
    errorMessage.value = 'Nama toko/usaha wajib diisi.';
    return;
  }
  try {
    await auth.register({
      owner_name: form.owner_name.trim(),
      email: form.email.trim(),
      phone: form.phone.trim() || undefined,
      password: form.password,
      password_confirmation: form.password_confirmation,
      store_name: form.store_name.trim(),
      address: form.address.trim() || undefined,
      business_type: form.business_type,
    });
    toast.success(`Selamat datang di A2POS! Toko "${form.store_name}" siap digunakan.`);
    router.push('/');
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    errorMessage.value = String(firstErr || err.response?.data?.message || 'Pendaftaran gagal. Periksa kembali data Anda.');
    if (errors?.email || errors?.password || errors?.owner_name) {
      step.value = 1;
    }
  }
}
</script>

<template>
  <div class="min-h-screen bg-slate-50 grid grid-cols-1 lg:grid-cols-12">
    <!-- Left Brand Showcase (Desktop) -->
    <aside class="hidden lg:flex lg:col-span-5 bg-indigo-600 text-white p-12 flex-col justify-between relative overflow-hidden">
      <div class="absolute -right-24 -top-24 w-80 h-80 rounded-full bg-indigo-500/40 blur-3xl pointer-events-none" />

      <div class="relative z-10 flex items-center gap-3">
        <div class="w-11 h-11 rounded-2xl bg-white text-indigo-600 font-bold text-lg flex items-center justify-center">A2</div>
        <div>
          <p class="font-bold text-xl leading-none">A2POS</p>
          <p class="text-xs text-indigo-200 mt-0.5">Universal Point of Sale</p>
        </div>
      </div>

      <div class="relative z-10 space-y-6 my-auto">
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/15 text-xs font-semibold">
          <Sparkles class="w-3.5 h-3.5 text-amber-300" /> Uji Coba Gratis 14 Hari
        </span>
        <h2 class="text-3xl font-bold tracking-tight leading-tight">
          Siapkan kasir digital usaha Anda dalam 2 menit.
        </h2>
        <p class="text-sm text-indigo-100 leading-relaxed">
          Pilih jenis usaha Anda saat pendaftaran dan A2POS otomatis menyesuaikan modul fitur, satuan, dan tampilan kasir tanpa pengaturan rumit.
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
            <span>Backup data penuh (.zip) kapan saja milik Anda</span>
          </div>
        </div>
      </div>

      <p class="relative z-10 text-xs text-indigo-200">© {{ new Date().getFullYear() }} A2POS</p>
    </aside>

    <!-- Right 2-Step Registration Form -->
    <main class="lg:col-span-7 flex items-center justify-center p-5 sm:p-8">
      <div class="w-full max-w-xl space-y-5">
        <div class="lg:hidden flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-indigo-600 text-white font-bold flex items-center justify-center">A2</div>
          <div>
            <p class="font-bold text-lg text-slate-900 leading-none">A2POS</p>
            <p class="text-xs text-slate-500">Daftar Akun Toko Baru</p>
          </div>
        </div>

        <div class="card-surface p-6 sm:p-8 space-y-6">
          <!-- Step Indicator -->
          <div class="flex items-center justify-between gap-4">
            <div>
              <h1 class="text-xl sm:text-2xl font-bold text-slate-900 tracking-tight">
                {{ step === 1 ? 'Buat Akun Pemilik Toko' : 'Profil Toko & Jenis Usaha' }}
              </h1>
              <p class="text-xs sm:text-sm text-slate-500 mt-1">
                Langkah {{ step }} dari 2 — {{ step === 1 ? 'Informasi login pemilik usaha' : 'Sesuaikan modul kasir usaha Anda' }}
              </p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
              <span class="h-2 w-8 rounded-full bg-indigo-600" />
              <span class="h-2 w-8 rounded-full transition-colors" :class="step === 2 ? 'bg-indigo-600' : 'bg-slate-200'" />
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
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Email *</label>
                <div class="relative">
                  <Mail class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input v-model="form.email" type="email" required placeholder="owner@usahaanda.id" class="field-input h-11 pl-11 pr-4" />
                </div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nomor HP / WhatsApp</label>
                <div class="relative">
                  <Phone class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input v-model="form.phone" placeholder="0812-xxxx-xxxx" class="field-input h-11 pl-11 pr-4" />
                </div>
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
          <form v-else @submit.prevent="submitRegister" class="space-y-4">
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Nama Toko / Usaha *</label>
              <div class="relative">
                <Store class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                <input v-model="form.store_name" required placeholder="Contoh: Kopi Nusantara / Minimarket Berkah" class="field-input h-11 pl-11 pr-4" />
              </div>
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
              <AppButton type="button" variant="secondary" size="lg" @click="step = 1">
                <ArrowLeft class="w-4 h-4" />
                <span>Kembali</span>
              </AppButton>
              <AppButton type="submit" variant="primary" size="lg" class="flex-1" :loading="auth.loading">
                <span>{{ auth.loading ? 'Menyiapkan Toko...' : 'Selesaikan & Masuk' }}</span>
              </AppButton>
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
