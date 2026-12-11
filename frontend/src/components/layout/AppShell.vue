<script setup lang="ts">
import { computed, onMounted, ref, watch, type Component } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  LayoutDashboard,
  ShoppingCart,
  Receipt,
  Wallet,
  WalletCards,
  BarChart3,
  Package,
  FolderTree,
  Boxes,
  Users,
  Truck,
  Settings,
  LogOut,
  Menu,
  X,
  RefreshCw,
  KeyRound,
  Shield,
  Building2,
  Layers,
  UtensilsCrossed,
  ChefHat,
  Wrench,
  Printer,
  PanelLeftClose,
  PanelLeftOpen,
  ChevronRight,
  LockKeyhole,
  AlertTriangle,
} from 'lucide-vue-next';
import { useAuthStore } from '../../stores/auth';
import { useSyncStore } from '../../stores/sync';
import { useLicenseStore } from '../../stores/license';
import { usePosStore } from '../../stores/pos';
import AppButton from '../ui/AppButton.vue';
import BrandLogo from '../ui/BrandLogo.vue';
import StoreBrandHeader from '../ui/StoreBrandHeader.vue';
import PwaSyncStatusBar from './PwaSyncStatusBar.vue';
import LicenseBanner from './LicenseBanner.vue';

interface NavItem {
  name: string;
  shortName: string;
  to: string;
  icon: Component;
  perm?: string;
  badge: number;
  enabled: boolean;
}

interface NavGroup {
  label: string;
  items: NavItem[];
}

const auth = useAuthStore();
const sync = useSyncStore();
const license = useLicenseStore();
const pos = usePosStore();
const route = useRoute();
const router = useRouter();

const mobileDrawerOpen = ref(false);
const tabletExpandedOpen = ref(false);
const desktopCollapsed = ref(false);
const lockingTerminal = ref(false);
const showLockCartConfirm = ref(false);

const isSuperAdmin = computed(() => auth.user?.roles?.includes('super_admin') ?? false);
const isOwner = computed(() => auth.user?.roles?.includes('owner') ?? false);
const isCashierOnly = computed(
  () => !isSuperAdmin.value && !auth.can('dashboard.view') && auth.can('pos.access')
);
const isPosRoute = computed(() => route.path === '/pos');
const syncAlertCount = computed(() => sync.pendingCount + sync.failedCount);

// Di halaman POS, desktop otomatis menggunakan icon rail agar area kasir maksimal
const isCompactDesktop = computed(() => desktopCollapsed.value || isPosRoute.value);

const navGroups = computed<NavGroup[]>(() => {
  if (isSuperAdmin.value) {
    return [
      {
        label: 'PLATFORM CONSOLE',
        items: [
          { name: 'Dashboard Platform', shortName: 'Platform', to: '/super-admin', icon: Shield, badge: 0, enabled: true },
          { name: 'Customer', shortName: 'Customer', to: '/super-admin/tenants', icon: Building2, badge: 0, enabled: true },
          { name: 'Lisensi', shortName: 'Lisensi', to: '/super-admin/licenses', icon: KeyRound, badge: 0, enabled: true },
          { name: 'Paket & Versi', shortName: 'Paket', to: '/super-admin/plans-versions', icon: Layers, badge: 0, enabled: true },
        ],
      },
    ];
  }

  const modules = auth.user?.settings?.modules;
  const groups: NavGroup[] = [
    {
      label: 'OPERASIONAL',
      items: [
        { name: 'Dashboard', shortName: 'Dashboard', to: '/', icon: LayoutDashboard, perm: 'dashboard.view', badge: 0, enabled: true },
        { name: 'Kasir (POS)', shortName: 'Kasir', to: '/pos', icon: ShoppingCart, perm: 'pos.access', badge: 0, enabled: true },
        { name: 'Denah Meja', shortName: 'Meja', to: '/modules/cafe/tables', icon: UtensilsCrossed, perm: 'pos.access', badge: 0, enabled: Boolean(modules?.cafe_restaurant) },
        { name: 'Dapur (KDS)', shortName: 'Dapur', to: '/modules/cafe/kitchen', icon: ChefHat, perm: 'pos.access', badge: 0, enabled: Boolean(modules?.cafe_restaurant) },
        { name: 'Layanan Jasa', shortName: 'Jasa', to: '/modules/service/assignments', icon: Wrench, perm: 'pos.access', badge: 0, enabled: Boolean(modules?.service_business) },
        { name: 'Transaksi', shortName: 'Transaksi', to: '/transactions', icon: Receipt, perm: 'transactions.view', badge: 0, enabled: true },
        { name: 'Sinkronisasi', shortName: 'Sync', to: '/sync', icon: RefreshCw, perm: 'pos.access', badge: syncAlertCount.value, enabled: true },
      ],
    },
    {
      label: 'KATALOG & STOK',
      items: [
        { name: 'Produk', shortName: 'Produk', to: '/products', icon: Package, perm: 'products.manage', badge: 0, enabled: true },
        { name: 'Kategori', shortName: 'Kategori', to: '/categories', icon: FolderTree, perm: 'products.manage', badge: 0, enabled: true },
        { name: 'Inventori', shortName: 'Stok', to: '/inventory', icon: Boxes, perm: 'inventory.manage', badge: 0, enabled: true },
        { name: 'Pelanggan', shortName: 'Pelanggan', to: '/customers', icon: Users, perm: 'customers.manage', badge: 0, enabled: true },
        { name: 'Supplier & PO', shortName: 'Supplier', to: '/suppliers', icon: Truck, perm: 'suppliers.manage', badge: 0, enabled: true },
      ],
    },
    {
      label: 'KEUANGAN',
      items: [
        { name: 'Shift Kasir', shortName: 'Shift', to: '/cash-sessions', icon: Wallet, perm: 'cash_sessions.manage', badge: 0, enabled: true },
        { name: 'Pengeluaran', shortName: 'Biaya', to: '/expenses', icon: WalletCards, perm: 'expenses.manage', badge: 0, enabled: true },
        { name: 'Laporan', shortName: 'Laporan', to: '/reports', icon: BarChart3, perm: 'reports.view', badge: 0, enabled: true },
      ],
    },
    {
      label: 'PENGATURAN',
      items: [
        { name: 'Pengaturan Toko', shortName: 'Toko', to: '/settings/store', icon: Settings, perm: 'settings.view', badge: 0, enabled: true },
        { name: 'Perangkat', shortName: 'Hardware', to: '/settings/hardware', icon: Printer, perm: 'settings.view', badge: 0, enabled: true },
        { name: 'Lisensi & Backup', shortName: 'Lisensi', to: '/settings/license', icon: KeyRound, badge: 0, enabled: isOwner.value },
      ],
    },
  ];

  return groups
    .map((g) => ({
      ...g,
      items: g.items.filter((i) => i.enabled && (!i.perm || auth.can(i.perm))),
    }))
    .filter((g) => g.items.length > 0);
});

const allNavItems = computed(() => navGroups.value.flatMap((g) => g.items));

// 4 Menu utama Mobile Bottom Nav sesuai Role
const mobilePrimaryItems = computed<NavItem[]>(() => {
  if (isSuperAdmin.value) {
    return allNavItems.value.slice(0, 4);
  }
  const preferredPaths = isCashierOnly.value
    ? ['/pos', '/transactions', '/cash-sessions', '/sync']
    : ['/pos', '/', '/products', '/transactions'];

  const picked: NavItem[] = [];
  for (const path of preferredPaths) {
    const found = allNavItems.value.find((i) => i.to === path);
    if (found) picked.push(found);
  }
  for (const item of allNavItems.value) {
    if (picked.length >= 4) break;
    if (!picked.some((p) => p.to === item.to)) picked.push(item);
  }
  return picked;
});

const mobileHasOverflow = computed(() => allNavItems.value.length > mobilePrimaryItems.value.length);
const isOverflowRouteActive = computed(
  () => !mobilePrimaryItems.value.some((i) => i.to === route.path)
);

const userInitials = computed(() => {
  const name = auth.user?.name || 'US';
  const parts = name.trim().split(/\s+/);
  return ((parts[0]?.[0] || '') + (parts[1]?.[0] || parts[0]?.[1] || '')).toUpperCase();
});

const storeName = computed(() => auth.user?.store?.name || auth.user?.tenant?.name || 'Toko Saya');
const activeBranchName = computed(() => auth.user?.branch?.name || 'Sistem Kasir');
const storeLogoUrl = computed(() => auth.user?.store?.logo_url || null);

watch(
  () => route.path,
  () => {
    mobileDrawerOpen.value = false;
    tabletExpandedOpen.value = false;
  }
);

onMounted(() => {
  if (!isSuperAdmin.value) {
    void license.hydrateAndVerify();
  }
});

async function handleLogout() {
  mobileDrawerOpen.value = false;
  tabletExpandedOpen.value = false;
  await auth.logout();
  router.push('/login');
}

function requestLockTerminal() {
  mobileDrawerOpen.value = false;
  tabletExpandedOpen.value = false;
  if (pos.cart.length > 0) {
    showLockCartConfirm.value = true;
    return;
  }
  void executeLockTerminal();
}

async function executeLockTerminal() {
  lockingTerminal.value = true;
  try {
    showLockCartConfirm.value = false;
    await auth.lockTerminal(route.path);
    await router.push({ path: '/login', query: { mode: 'pin' } });
  } finally {
    lockingTerminal.value = false;
  }
}
</script>

<template>
  <div class="min-h-screen bg-slate-50 text-slate-800 flex">
    <!-- DESKTOP (>= xl) & TABLET ICON RAIL (md..xl) SIDEBAR -->
    <aside
      class="hidden md:flex flex-col bg-white border-r border-slate-200/80 shrink-0 transition-all duration-200 sticky top-0 h-screen z-30"
      :class="isCompactDesktop ? 'w-[72px]' : 'w-[72px] xl:w-64'"
    >
      <!-- Brand Header -->
      <div
        class="h-16 px-3.5 flex items-center gap-2 border-b border-slate-100 shrink-0"
        :class="isCompactDesktop ? 'justify-center' : 'justify-center xl:justify-between'"
      >
        <RouterLink :to="isSuperAdmin ? '/super-admin' : '/'" class="flex items-center min-w-0">
          <!-- SUPER ADMIN: A2POS Platform Brand -->
          <template v-if="isSuperAdmin">
            <BrandLogo v-if="isCompactDesktop" variant="icon" size="md" />
            <template v-else>
              <BrandLogo variant="icon" size="md" class="xl:hidden" />
              <BrandLogo
                variant="horizontal"
                size="md"
                subtitle="Platform Console"
                class="hidden xl:inline-flex"
              />
            </template>
          </template>

          <!-- TENANT (Owner / Admin / Cashier): White-Label Store Identity -->
          <template v-else>
            <StoreBrandHeader
              v-if="isCompactDesktop"
              :store-name="storeName"
              :branch-name="activeBranchName"
              :logo-url="storeLogoUrl"
              collapsed
            />
            <template v-else>
              <StoreBrandHeader
                :store-name="storeName"
                :branch-name="activeBranchName"
                :logo-url="storeLogoUrl"
                collapsed
                class="xl:hidden"
              />
              <StoreBrandHeader
                :store-name="storeName"
                :branch-name="activeBranchName"
                :logo-url="storeLogoUrl"
                class="hidden xl:inline-flex"
              />
            </template>
          </template>
        </RouterLink>

        <!-- Toggle Collapse (Desktop >= xl, non-POS) -->
        <button
          v-if="!isPosRoute"
          type="button"
          @click="desktopCollapsed = !desktopCollapsed"
          class="hidden xl:inline-flex p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors shrink-0"
          :title="desktopCollapsed ? 'Perluas sidebar' : 'Ringkas sidebar'"
        >
          <PanelLeftOpen v-if="desktopCollapsed" class="w-4 h-4" />
          <PanelLeftClose v-else class="w-4 h-4" />
        </button>

        <!-- Expand Temporary Drawer (Tablet md..xl) -->
        <button
          type="button"
          @click="tabletExpandedOpen = true"
          class="xl:hidden p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 shrink-0"
          title="Buka menu lengkap"
        >
          <PanelLeftOpen class="w-4 h-4" />
        </button>
      </div>

      <!-- Navigation Groups -->
      <nav class="flex-1 px-2.5 py-3 space-y-4 overflow-y-auto no-scrollbar">
        <div v-for="group in navGroups" :key="group.label" class="space-y-1">
          <p
            v-if="!isCompactDesktop"
            class="hidden xl:block px-3 pb-1 text-[10px] font-bold uppercase tracking-wider text-slate-400"
          >
            {{ group.label }}
          </p>
          <div v-else class="border-t border-slate-100 mx-2 my-1 first:hidden" />

          <RouterLink
            v-for="item in group.items"
            :key="item.to"
            :to="item.to"
            :title="item.name"
            class="relative flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium transition-all"
            :class="[
              isCompactDesktop ? 'justify-center' : 'justify-center xl:justify-start',
              route.path === item.to
                ? 'bg-indigo-50 text-indigo-700 font-semibold'
                : 'text-slate-600 hover:bg-slate-100/80 hover:text-slate-900',
            ]"
          >
            <component :is="item.icon" class="w-[19px] h-[19px] shrink-0" />
            <span v-if="!isCompactDesktop" class="hidden xl:inline flex-1 truncate">{{ item.name }}</span>
            <span
              v-if="item.badge > 0"
              class="px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-bold leading-none pos-num"
              :class="isCompactDesktop ? 'absolute top-1 right-1' : 'xl:static absolute top-1 right-1'"
            >
              {{ item.badge }}
            </span>
          </RouterLink>
        </div>
      </nav>

      <!-- Logout Footer -->
      <div class="p-2.5 border-t border-slate-100 shrink-0">
        <button
          type="button"
          @click="handleLogout"
          title="Keluar"
          class="w-full flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium text-red-600 hover:bg-red-50 transition-colors"
          :class="isCompactDesktop ? 'justify-center' : 'justify-center xl:justify-start'"
        >
          <LogOut class="w-[19px] h-[19px] shrink-0" />
          <span v-if="!isCompactDesktop" class="hidden xl:inline">Keluar</span>
        </button>
      </div>
    </aside>

    <!-- TABLET TEMPORARY EXPANDED SIDEBAR OVERLAY (md..xl) -->
    <div
      v-if="tabletExpandedOpen"
      @click.self="tabletExpandedOpen = false"
      class="hidden md:flex xl:hidden fixed inset-0 z-50 bg-slate-900/35 backdrop-blur-[2px]"
    >
      <div class="w-68 bg-white h-full shadow-2xl border-r border-slate-200 flex flex-col">
        <div class="h-16 px-4 flex items-center justify-between border-b border-slate-100">
          <BrandLogo
            v-if="isSuperAdmin"
            variant="horizontal"
            size="md"
            subtitle="Platform Console"
          />
          <StoreBrandHeader
            v-else
            :store-name="storeName"
            :branch-name="activeBranchName"
            :logo-url="storeLogoUrl"
          />
          <button type="button" @click="tabletExpandedOpen = false" class="p-1.5 rounded-lg text-slate-400 hover:bg-slate-100">
            <X class="w-5 h-5" />
          </button>
        </div>
        <nav class="flex-1 p-3 space-y-4 overflow-y-auto">
          <div v-for="group in navGroups" :key="group.label" class="space-y-1">
            <p class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-400">{{ group.label }}</p>
            <RouterLink
              v-for="item in group.items"
              :key="item.to"
              :to="item.to"
              class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium"
              :class="route.path === item.to ? 'bg-indigo-50 text-indigo-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'"
            >
              <component :is="item.icon" class="w-5 h-5 shrink-0" />
              <span class="flex-1">{{ item.name }}</span>
              <span v-if="item.badge > 0" class="px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-bold">
                {{ item.badge }}
              </span>
            </RouterLink>
          </div>
        </nav>
      </div>
    </div>

    <!-- MAIN CONTENT COLUMN -->
    <div class="flex-1 flex flex-col min-w-0 pb-16 md:pb-0">
      <!-- Top Header Bar (h-16) -->
      <header class="h-16 bg-white/95 backdrop-blur border-b border-slate-200/80 px-4 lg:px-6 flex items-center justify-between gap-3 sticky top-0 z-20 shrink-0">
        <div class="flex items-center gap-2.5 min-w-0">
          <!-- Mobile Brand Header (A2POS for Super Admin, White-Label Store for Tenant) -->
          <RouterLink :to="isSuperAdmin ? '/super-admin' : '/'" class="md:hidden shrink-0">
            <BrandLogo v-if="isSuperAdmin" variant="horizontal" size="sm" :show-subtitle="false" />
            <StoreBrandHeader
              v-else
              :store-name="storeName"
              :branch-name="activeBranchName"
              :logo-url="storeLogoUrl"
              compact
            />
          </RouterLink>
          <span class="md:hidden h-5 w-px bg-slate-200 shrink-0" />
          <div class="min-w-0">
            <div class="flex items-center gap-1.5 text-[11px] text-slate-400 font-medium">
              <span class="hidden sm:inline">{{ isSuperAdmin ? 'Platform Console' : storeName }}</span>
              <ChevronRight class="w-3 h-3 hidden sm:inline" />
              <span v-if="auth.user?.branch" class="text-indigo-600 font-semibold truncate">{{ auth.user.branch.name }}</span>
              <span v-else-if="isSuperAdmin" class="text-indigo-600 font-semibold">Super Admin</span>
            </div>
            <h1 class="text-base font-bold text-slate-900 tracking-tight truncate leading-tight">
              {{ route.meta.title || (isSuperAdmin ? 'A2POS' : storeName) }}
            </h1>
          </div>
        </div>

        <div class="flex items-center gap-2.5 shrink-0">
          <PwaSyncStatusBar v-if="!isSuperAdmin" />

          <!-- Quick Switch Cashier / Lock Screen Button -->
          <button
            v-if="!isSuperAdmin"
            type="button"
            :disabled="lockingTerminal"
            @click="requestLockTerminal"
            class="h-9 px-3 rounded-xl border border-indigo-200/90 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-semibold inline-flex items-center gap-1.5 transition-all active:scale-[0.98] disabled:opacity-50 cursor-pointer"
            title="Kunci layar & ganti kasir cepat via PIN"
          >
            <LockKeyhole class="w-3.5 h-3.5 shrink-0" />
            <span class="hidden sm:inline">Ganti Kasir</span>
          </button>

          <!-- Profile Chip -->
          <div class="hidden sm:flex items-center gap-2.5 pl-2.5 border-l border-slate-200">
            <div class="w-8 h-8 rounded-full bg-indigo-50 text-indigo-700 font-bold text-xs flex items-center justify-center border border-indigo-100">
              {{ userInitials }}
            </div>
            <div class="leading-tight hidden md:block">
              <p class="text-xs font-semibold text-slate-800 max-w-[130px] truncate">{{ auth.user?.name }}</p>
              <p class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">{{ auth.user?.roles.join(', ') }}</p>
            </div>
          </div>

          <button
            type="button"
            @click="handleLogout"
            class="md:hidden p-2 rounded-xl text-red-600 hover:bg-red-50"
            title="Keluar"
          >
            <LogOut class="w-4 h-4" />
          </button>
        </div>
      </header>

      <!-- Global License Warning / Read-Only Banner -->
      <LicenseBanner />

      <!-- Main Workspace -->
      <main
        class="flex-1 w-full mx-auto min-w-0"
        :class="isPosRoute ? 'p-3 md:p-3 lg:p-4 max-w-none' : 'p-4 lg:p-6 max-w-7xl'"
      >
        <RouterView />
      </main>
    </div>

    <!-- MOBILE STICKY BOTTOM NAVIGATION (< md) -->
    <nav class="md:hidden fixed bottom-0 inset-x-0 h-16 bg-white/95 backdrop-blur border-t border-slate-200 flex items-center justify-around px-1 z-30">
      <RouterLink
        v-for="item in mobilePrimaryItems"
        :key="item.to"
        :to="item.to"
        class="relative flex flex-col items-center justify-center gap-0.5 text-[11px] font-semibold py-1 px-2 rounded-xl min-w-[60px] transition-colors"
        :class="route.path === item.to ? 'text-indigo-600' : 'text-slate-500'"
      >
        <component :is="item.icon" class="w-5 h-5" />
        <span class="truncate">{{ item.shortName }}</span>
        <span
          v-if="item.badge > 0"
          class="absolute top-0.5 right-2 px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[9px] font-bold leading-none"
        >
          {{ item.badge }}
        </span>
      </RouterLink>

      <button
        v-if="mobileHasOverflow"
        type="button"
        @click="mobileDrawerOpen = true"
        class="flex flex-col items-center justify-center gap-0.5 text-[11px] font-semibold py-1 px-2 rounded-xl min-w-[60px]"
        :class="isOverflowRouteActive || mobileDrawerOpen ? 'text-indigo-600' : 'text-slate-500'"
      >
        <Menu class="w-5 h-5" />
        <span>Menu</span>
      </button>
    </nav>

    <!-- MOBILE SLIDE-UP BOTTOM SHEET MENU (< md) -->
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150 ease-in"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="mobileDrawerOpen"
        @click.self="mobileDrawerOpen = false"
        class="md:hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex flex-col justify-end"
      >
        <div class="bg-white rounded-t-3xl p-5 space-y-5 max-h-[85vh] overflow-y-auto shadow-2xl">
          <div class="w-10 h-1 bg-slate-200 rounded-full mx-auto -mt-1" />
          <div class="flex items-center justify-between pb-3 border-b border-slate-100">
            <div class="flex items-center gap-3">
              <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-700 font-bold text-sm flex items-center justify-center">
                {{ userInitials }}
              </div>
              <div>
                <p class="text-sm font-bold text-slate-900">{{ auth.user?.name }}</p>
                <p class="text-xs text-slate-500">{{ auth.user?.store?.name || 'Platform Console' }} • {{ auth.user?.roles.join(', ') }}</p>
              </div>
            </div>
            <button type="button" @click="mobileDrawerOpen = false" class="p-2 rounded-xl text-slate-400 hover:bg-slate-100">
              <X class="w-5 h-5" />
            </button>
          </div>

          <div class="space-y-4">
            <div v-for="group in navGroups" :key="group.label" class="space-y-2">
              <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">{{ group.label }}</p>
              <div class="grid grid-cols-2 gap-2">
                <RouterLink
                  v-for="item in group.items"
                  :key="item.to"
                  :to="item.to"
                  class="flex items-center gap-2.5 p-3 rounded-xl border text-xs font-semibold transition-colors"
                  :class="
                    route.path === item.to
                      ? 'border-indigo-300 bg-indigo-50 text-indigo-700'
                      : 'border-slate-200/80 bg-white text-slate-700 hover:bg-slate-50'
                  "
                >
                  <component :is="item.icon" class="w-4 h-4 shrink-0" />
                  <span class="truncate flex-1">{{ item.name }}</span>
                  <span
                    v-if="item.badge > 0"
                    class="px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-bold leading-none"
                  >
                    {{ item.badge }}
                  </span>
                </RouterLink>
              </div>
            </div>
          </div>

          <div class="space-y-2">
            <button
              v-if="!isSuperAdmin"
              type="button"
              :disabled="lockingTerminal"
              @click="requestLockTerminal"
              class="w-full h-12 px-4 rounded-xl border border-indigo-200 bg-indigo-50 text-indigo-700 text-sm font-semibold flex items-center justify-center gap-2 active:scale-[0.98]"
            >
              <LockKeyhole class="w-4 h-4" />
              <span>Ganti Kasir (Kunci Layar)</span>
            </button>

            <button
              type="button"
              @click="handleLogout"
              class="w-full h-12 px-4 rounded-xl border border-red-200 bg-red-50 text-red-600 text-sm font-semibold flex items-center justify-center gap-2 active:scale-[0.98]"
            >
              <LogOut class="w-4 h-4" />
              <span>Keluar Akun</span>
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Konfirmasi Ganti Kasir Saat Keranjang POS Masih Terisi -->
    <Teleport to="body">
      <div
        v-if="showLockCartConfirm"
        @click.self="showLockCartConfirm = false"
        class="fixed inset-0 z-[60] bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl border border-slate-200 space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Keranjang Belum Dibayar</h3>
              <p class="text-xs text-slate-600 mt-1 leading-relaxed">
                Masih ada <strong class="text-slate-900 pos-num">{{ pos.cart.length }} item</strong> di keranjang POS yang belum diselesaikan atau di-Hold. Tetap kunci layar untuk ganti kasir?
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <AppButton variant="secondary" size="sm" @click="showLockCartConfirm = false">Batal</AppButton>
            <AppButton variant="primary" size="sm" :loading="lockingTerminal" @click="executeLockTerminal">
              <LockKeyhole class="w-3.5 h-3.5" /> Tetap Ganti Kasir
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
