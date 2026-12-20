import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppShell from '../../components/layout/AppShell.vue';
import LoginView from '../../modules/auth/LoginView.vue';
import RegisterView from '../../modules/auth/RegisterView.vue';
import HomeView from '../../modules/dashboard/HomeView.vue';
import DashboardView from '../../modules/dashboard/DashboardView.vue';
import PosView from '../../modules/pos/PosView.vue';
import TransactionsView from '../../modules/transactions/TransactionsView.vue';
import CashSessionsView from '../../modules/finance/CashSessionsView.vue';
import ExpensesView from '../../modules/finance/ExpensesView.vue';
import ReportsView from '../../modules/reports/ReportsView.vue';
import ProductsView from '../../modules/products/ProductsView.vue';
import CategoriesView from '../../modules/categories/CategoriesView.vue';
import InventoryView from '../../modules/inventory/InventoryView.vue';
import CustomersView from '../../modules/customers/CustomersView.vue';
import SuppliersView from '../../modules/suppliers/SuppliersView.vue';
import SyncQueueView from '../../modules/sync/SyncQueueView.vue';
import StoreSettingsView from '../../modules/settings/StoreSettingsView.vue';
import HardwareSettingsView from '../../modules/settings/HardwareSettingsView.vue';
import LicenseView from '../../modules/settings/LicenseView.vue';
import CafeTablesView from '../../modules/cafe/CafeTablesView.vue';
import KitchenDisplayView from '../../modules/cafe/KitchenDisplayView.vue';
import PublicMenuView from '../../modules/public-menu/PublicMenuView.vue';
import ServiceAssignmentsView from '../../modules/service/ServiceAssignmentsView.vue';
import SuperAdminDashboardView from '../../modules/super-admin/SuperAdminDashboardView.vue';
import SuperAdminTenantsView from '../../modules/super-admin/SuperAdminTenantsView.vue';
import SuperAdminLicensesView from '../../modules/super-admin/SuperAdminLicensesView.vue';
import SuperAdminPlansVersionsView from '../../modules/super-admin/SuperAdminPlansVersionsView.vue';

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', name: 'login', component: LoginView, meta: { guestOnly: true } },
    { path: '/register', name: 'register', component: RegisterView, meta: { guestOnly: true } },
    {
      path: '/menu/:qrToken',
      name: 'public.menu',
      component: PublicMenuView,
      meta: { public: true, title: 'Menu Digital' },
    },
    {
      path: '/',
      component: AppShell,
      meta: { requiresAuth: true },
      children: [
        {
          path: '',
          name: 'dashboard',
          component: DashboardView,
          meta: { title: 'Dashboard', permission: 'dashboard.view' },
        },
        {
          path: 'home',
          name: 'home',
          component: HomeView,
          meta: { title: 'Beranda' },
        },
        {
          path: 'pos',
          name: 'pos',
          component: PosView,
          meta: { title: 'Kasir (POS)', permission: 'pos.access' },
        },
        {
          path: 'transactions',
          name: 'transactions',
          component: TransactionsView,
          meta: { title: 'Riwayat Transaksi & Retur', permission: 'transactions.view' },
        },
        {
          path: 'cash-sessions',
          name: 'cash-sessions',
          component: CashSessionsView,
          meta: { title: 'Shift Kasir', permission: 'cash_sessions.manage' },
        },
        {
          path: 'expenses',
          name: 'expenses',
          component: ExpensesView,
          meta: { title: 'Manajemen Pengeluaran', permission: 'expenses.manage' },
        },
        {
          path: 'reports',
          name: 'reports',
          component: ReportsView,
          meta: { title: 'Laporan & Ekspor', permission: 'reports.view' },
        },
        {
          path: 'products',
          name: 'products',
          component: ProductsView,
          meta: { title: 'Manajemen Produk', permission: 'products.manage' },
        },
        {
          path: 'categories',
          name: 'categories',
          component: CategoriesView,
          meta: { title: 'Manajemen Kategori', permission: 'products.manage' },
        },
        {
          path: 'inventory',
          name: 'inventory',
          component: InventoryView,
          meta: { title: 'Inventori & Stok', permission: 'inventory.manage' },
        },
        {
          path: 'customers',
          name: 'customers',
          component: CustomersView,
          meta: { title: 'Pelanggan', permission: 'customers.manage' },
        },
        {
          path: 'suppliers',
          name: 'suppliers',
          component: SuppliersView,
          meta: { title: 'Supplier & Pembelian (PO)', permission: 'suppliers.manage' },
        },
        {
          path: 'partners',
          redirect: '/customers',
        },
        {
          path: 'sync',
          name: 'sync',
          component: SyncQueueView,
          meta: { title: 'Sinkronisasi & Offline', permission: 'pos.access' },
        },
        {
          path: 'settings/store',
          name: 'settings.store',
          component: StoreSettingsView,
          meta: { title: 'Pengaturan Toko', permission: 'settings.view' },
        },
        {
          path: 'settings/hardware',
          name: 'settings.hardware',
          component: HardwareSettingsView,
          meta: { title: 'Perangkat Keras (Hardware)', permission: 'settings.view' },
        },
        {
          path: 'settings/license',
          name: 'settings.license',
          component: LicenseView,
          meta: { title: 'Lisensi & Backup Data', roles: ['owner'] },
        },
        {
          path: 'modules/cafe/tables',
          name: 'modules.cafe.tables',
          component: CafeTablesView,
          meta: { title: 'Denah Meja Cafe & Restoran', permission: 'pos.access', module: 'cafe_restaurant' },
        },
        {
          path: 'modules/cafe/kitchen',
          name: 'modules.cafe.kitchen',
          component: KitchenDisplayView,
          meta: { title: 'Dapur (KDS) & Topping', permission: 'pos.access', module: 'cafe_restaurant' },
        },
        {
          path: 'modules/service/assignments',
          name: 'modules.service.assignments',
          component: ServiceAssignmentsView,
          meta: { title: 'Antrean Layanan Jasa', permission: 'pos.access', module: 'service_business' },
        },

        // Platform Super Admin Routes
        {
          path: 'super-admin',
          name: 'super-admin.dashboard',
          component: SuperAdminDashboardView,
          meta: { title: 'Dashboard Platform', role: 'super_admin' },
        },
        {
          path: 'super-admin/tenants',
          name: 'super-admin.tenants',
          component: SuperAdminTenantsView,
          meta: { title: 'Manajemen Customer', role: 'super_admin' },
        },
        {
          path: 'super-admin/licenses',
          name: 'super-admin.licenses',
          component: SuperAdminLicensesView,
          meta: { title: 'Manajemen Lisensi', role: 'super_admin' },
        },
        {
          path: 'super-admin/plans-versions',
          name: 'super-admin.plans-versions',
          component: SuperAdminPlansVersionsView,
          meta: { title: 'Paket Lisensi & Versi Aplikasi', role: 'super_admin' },
        },
      ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
});

function resolveDefaultRoute(auth: ReturnType<typeof useAuthStore>) {
  if (auth.user?.roles.includes('super_admin')) return { name: 'super-admin.dashboard' };
  if (auth.can('dashboard.view')) return { name: 'dashboard' };
  if (auth.can('pos.access')) return { name: 'pos' };
  return { name: 'home' };
}

router.beforeEach(async (to) => {
  // Route publik pelanggan (/menu/:qrToken) sepenuhnya melewati auth, role, module, dan license guard
  if (to.meta.public) {
    return true;
  }

  const auth = useAuthStore();

  if (auth.token && !auth.user) {
    try {
      await auth.fetchMe();
    } catch {
      auth.clearSession();
      if (to.name !== 'login' && to.name !== 'register') {
        return { name: 'login' };
      }
      return true;
    }
  }

  if (to.meta.requiresAuth && !auth.isAuthenticated) {
    return { name: 'login' };
  }

  if (to.meta.guestOnly && auth.isAuthenticated) {
    return resolveDefaultRoute(auth);
  }

  // Super Admin diarahkan langsung ke /super-admin jika mengakses root '/'
  if (to.name === 'dashboard' && auth.user?.roles.includes('super_admin')) {
    return { name: 'super-admin.dashboard' };
  }

  if (to.meta.role && !auth.user?.roles.includes(to.meta.role as string)) {
    const fallback = resolveDefaultRoute(auth);
    if (to.name !== fallback.name) {
      return fallback;
    }
  }

  const requiredRoles = Array.isArray(to.meta.roles) ? (to.meta.roles as string[]) : null;
  if (requiredRoles && !requiredRoles.some((r) => auth.user?.roles.includes(r))) {
    useToast().warning('Halaman ini hanya dapat diakses oleh Pemilik Toko (Owner).');
    const fallback = resolveDefaultRoute(auth);
    if (to.name !== fallback.name) {
      return fallback;
    }
  }

  if (to.meta.permission && !auth.can(to.meta.permission as string)) {
    const fallback = resolveDefaultRoute(auth);
    if (to.name !== fallback.name) {
      return fallback;
    }
  }

  if (to.meta.module) {
    const modules = auth.user?.settings?.modules as Record<string, boolean> | undefined;
    if (!modules?.[to.meta.module as string]) {
      const fallback = resolveDefaultRoute(auth);
      if (to.name !== fallback.name) {
        return fallback;
      }
    }
  }

  return true;
});

export default router;
