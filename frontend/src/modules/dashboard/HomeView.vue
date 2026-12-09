<script setup lang="ts">
import { Store, ShieldCheck, UserCheck, Settings, ShoppingCart } from 'lucide-vue-next';
import { useAuthStore } from '../../stores/auth';
import KpiCard from '../../components/ui/KpiCard.vue';

const auth = useAuthStore();
</script>

<template>
  <div class="space-y-6">
    <div class="card-surface p-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
      <div>
        <h2 class="text-xl font-bold text-slate-900 tracking-tight">
          Selamat datang, {{ auth.user?.name }}
        </h2>
        <p class="text-sm text-slate-500 mt-1">
          Anda masuk ke <strong>A2POS</strong> sebagai
          <span class="uppercase font-bold text-indigo-600">{{ auth.user?.roles.join(', ') }}</span>
        </p>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <RouterLink
          v-if="auth.can('pos.access')"
          to="/pos"
          class="h-10 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold inline-flex items-center gap-2 shadow-xs"
        >
          <ShoppingCart class="w-4 h-4" /> Buka Kasir (POS)
        </RouterLink>
        <RouterLink
          v-if="auth.can('settings.view')"
          to="/settings/store"
          class="h-10 px-4 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-sm font-semibold inline-flex items-center gap-2"
        >
          <Settings class="w-4 h-4" /> Pengaturan
        </RouterLink>
      </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <KpiCard
        label="Toko & Cabang Aktif"
        :value="auth.user?.store?.name ?? 'Platform Admin'"
        :subtext="auth.user?.branch?.name ?? '-'"
        :icon="Store"
        tone="indigo"
      />
      <KpiCard
        label="Status Sesi"
        value="Terautentikasi"
        :subtext="auth.user?.email"
        :icon="UserCheck"
        tone="green"
      />
      <KpiCard
        label="Kontrol Akses (RBAC)"
        :value="`${auth.user?.permissions.length ?? 0} Izin`"
        subtext="Isolasi multi-tenant aktif"
        :icon="ShieldCheck"
        tone="slate"
      />
    </div>
  </div>
</template>
