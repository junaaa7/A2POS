<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Platform
            ['name' => 'platform.manage', 'group' => 'platform', 'label' => 'Kelola Platform & Lisensi'],
            // Settings & Users
            ['name' => 'settings.view', 'group' => 'settings', 'label' => 'Lihat Pengaturan Toko'],
            ['name' => 'settings.update', 'group' => 'settings', 'label' => 'Ubah Pengaturan Toko'],
            ['name' => 'branches.manage', 'group' => 'settings', 'label' => 'Kelola Cabang'],
            ['name' => 'users.manage', 'group' => 'users', 'label' => 'Kelola Karyawan & Akses'],
            // Core POS & Operations (siap dipakai Phase 2–4)
            ['name' => 'dashboard.view', 'group' => 'dashboard', 'label' => 'Lihat Dashboard'],
            ['name' => 'products.manage', 'group' => 'products', 'label' => 'Kelola Produk & Kategori'],
            ['name' => 'inventory.manage', 'group' => 'inventory', 'label' => 'Kelola Stok & Opname'],
            ['name' => 'pos.access', 'group' => 'pos', 'label' => 'Akses Halaman Kasir'],
            ['name' => 'transactions.view', 'group' => 'transactions', 'label' => 'Lihat Riwayat Transaksi'],
            ['name' => 'transactions.void', 'group' => 'transactions', 'label' => 'Batalkan / Retur Transaksi'],
            ['name' => 'customers.manage', 'group' => 'customers', 'label' => 'Kelola Pelanggan'],
            ['name' => 'suppliers.manage', 'group' => 'suppliers', 'label' => 'Kelola Supplier & Pembelian'],
            ['name' => 'expenses.manage', 'group' => 'finance', 'label' => 'Kelola Pengeluaran'],
            ['name' => 'cash_sessions.manage', 'group' => 'finance', 'label' => 'Kelola Shift Kasir'],
            ['name' => 'reports.view', 'group' => 'reports', 'label' => 'Lihat & Ekspor Laporan'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm['name']], $perm);
        }

        $roles = [
            'super_admin' => ['label' => 'Super Admin', 'scope' => 'platform', 'perms' => ['*']],
            'owner' => [
                'label' => 'Owner', 'scope' => 'tenant',
                'perms' => [
                    'settings.view', 'settings.update', 'branches.manage', 'users.manage',
                    'dashboard.view', 'products.manage', 'inventory.manage', 'pos.access',
                    'transactions.view', 'transactions.void', 'customers.manage',
                    'suppliers.manage', 'expenses.manage', 'cash_sessions.manage', 'reports.view',
                ],
            ],
            'admin' => [
                'label' => 'Admin Toko', 'scope' => 'tenant',
                'perms' => [
                    'settings.view', 'dashboard.view', 'products.manage', 'inventory.manage',
                    'pos.access', 'transactions.view', 'customers.manage', 'suppliers.manage',
                    'cash_sessions.manage', 'reports.view',
                ],
            ],
            'cashier' => [
                'label' => 'Kasir', 'scope' => 'tenant',
                'perms' => ['pos.access', 'transactions.view', 'customers.manage', 'cash_sessions.manage'],
            ],
        ];

        $allPermIds = Permission::pluck('id', 'name');

        foreach ($roles as $name => $config) {
            $role = Role::firstOrCreate(['name' => $name], [
                'label' => $config['label'],
                'scope' => $config['scope'],
            ]);

            $ids = $config['perms'] === ['*']
                ? $allPermIds->values()->all()
                : collect($config['perms'])->map(fn ($p) => $allPermIds[$p])->all();

            $role->permissions()->sync($ids);
        }
    }
}