<?php

namespace App\Domain\Tenant;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class TenantPurgeService
{
    /**
     * Menghapus permanen (hard delete) seluruh data relasional & file fisik milik satu tenant.
     * Menjaga akun super_admin dan data tenant lain 100% utuh, serta mencatat 1 audit log platform.
     *
     * @return array<string, mixed>
     */
    public function purge(Tenant $tenant, User $actor): array
    {
        $tenantId = (int) $tenant->id;

        if ($tenantId <= 0) {
            throw new RuntimeException('ID tenant tidak valid untuk penghapusan permanen.');
        }

        // 1. Kumpulkan metadata & daftar file fisik sebelum transaksi DB (termasuk baris soft-deleted)
        $superAdminRoleId = DB::table('roles')->where('name', 'super_admin')->value('id');
        $superAdminUserIds = $superAdminRoleId
            ? DB::table('user_roles')->where('role_id', $superAdminRoleId)->pluck('user_id')->map(fn ($id) => (int) $id)->all()
            : [];

        $tenantUsers = DB::table('users')
            ->where('tenant_id', $tenantId)
            ->get(['id', 'email']);

        $userIds = $tenantUsers
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => in_array($id, $superAdminUserIds, true) || $id === (int) $actor->id)
            ->values()
            ->all();

        $userEmails = $tenantUsers
            ->whereIn('id', $userIds)
            ->pluck('email')
            ->filter()
            ->values()
            ->all();

        $licenseIds = DB::table('licenses')
            ->where('tenant_id', $tenantId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $snapshot = [
            'id' => $tenantId,
            'uuid' => $tenant->uuid,
            'code' => $tenant->code,
            'name' => $tenant->name,
            'owner_email' => $tenant->owner_email,
            'business_type' => $tenant->business_type,
            'status' => $tenant->status,
            'users_count' => count($userIds),
            'licenses_count' => count($licenseIds),
        ];

        $filePaths = $this->collectTenantFilePaths($tenantId);
        $deletedCounts = [];

        // 2. Hapus seluruh record database secara terurut (Child -> Parent) di dalam DB::transaction
        DB::transaction(function () use (
            $tenantId,
            $userIds,
            $userEmails,
            $licenseIds,
            $actor,
            $snapshot,
            $filePaths,
            &$deletedCounts
        ) {
            // Pastikan tidak ada user super_admin yang pernah terkait dengan tenant ini
            $hasProtectedAdmin = DB::table('users')
                ->where('tenant_id', $tenantId)
                ->when(!empty($userIds), fn ($q) => $q->whereNotIn('id', $userIds))
                ->exists();
            if ($hasProtectedAdmin) {
                throw new RuntimeException('Tenant ini masih memiliki akun platform terlindungi dan tidak dapat dihapus.');
            }

            // Cabut & hapus seluruh token Sanctum, sesi, dan token reset password milik user tenant
            if (!empty($userIds)) {
                $deletedCounts['personal_access_tokens'] = DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->whereIn('tokenable_id', $userIds)
                    ->delete();

                if (Schema::hasTable('sessions')) {
                    $deletedCounts['sessions'] = DB::table('sessions')
                        ->whereIn('user_id', $userIds)
                        ->delete();
                }
            } else {
                $deletedCounts['personal_access_tokens'] = 0;
            }

            if (!empty($userEmails) && Schema::hasTable('password_reset_tokens')) {
                $deletedCounts['password_reset_tokens'] = DB::table('password_reset_tokens')
                    ->whereIn('email', $userEmails)
                    ->delete();
            }

            // Putus referensi sirkular / self-referencing terlebih dahulu (aman di MySQL InnoDB & SQLite)
            DB::table('dining_tables')->where('tenant_id', $tenantId)->update(['active_transaction_id' => null]);
            DB::table('transactions')->where('tenant_id', $tenantId)->update(['dining_table_id' => null]);
            DB::table('categories')->where('tenant_id', $tenantId)->update(['parent_id' => null]);

            // Urutan penghapusan ketat: Child -> Parent
            $orderedTenantTables = [
                // 1. Modul bisnis (Phase 7)
                'service_assignments',
                'kitchen_tickets',
                'dining_tables',
                'product_modifiers',
                // 2. Sinkronisasi & idempotency (Phase 5)
                'sync_logs',
                'idempotency_keys',
                'sync_devices',
                // 3. Retur, pembayaran & transaksi (Phase 3 & 4)
                'return_items',
                'returns',
                'payments',
                'transaction_items',
                'transactions',
                // 4. Kas & pengeluaran (Phase 4)
                'cash_movements',
                'expenses',
                'expense_categories',
                'cash_sessions',
                // 5. Pembelian & inventori (Phase 2)
                'purchase_order_items',
                'purchase_orders',
                'stock_opname_items',
                'stock_opnames',
                'stock_movements',
                'stocks',
                // 6. Katalog & mitra (Phase 2)
                'product_price_tiers',
                'product_units',
                'product_variants',
                'products',
                'categories',
                'units',
                'customers',
                'suppliers',
            ];

            foreach ($orderedTenantTables as $table) {
                $deletedCounts[$table] = DB::table($table)->where('tenant_id', $tenantId)->delete();
            }

            // 7. Lisensi & langganan (Phase 6)
            $deletedCounts['license_logs'] = DB::table('license_logs')
                ->where(function ($q) use ($tenantId, $licenseIds) {
                    $q->where('tenant_id', $tenantId);
                    if (!empty($licenseIds)) {
                        $q->orWhereIn('license_id', $licenseIds);
                    }
                })
                ->delete();

            $deletedCounts['license_activations'] = DB::table('license_activations')
                ->where(function ($q) use ($tenantId, $licenseIds) {
                    $q->where('tenant_id', $tenantId);
                    if (!empty($licenseIds)) {
                        $q->orWhereIn('license_id', $licenseIds);
                    }
                })
                ->delete();

            // Hapus licenses sebelum subscriptions karena licenses.subscription_id mereferensikan subscriptions
            $deletedCounts['licenses'] = DB::table('licenses')->where('tenant_id', $tenantId)->delete();
            $deletedCounts['subscriptions'] = DB::table('subscriptions')->where('tenant_id', $tenantId)->delete();

            // 8. Pengaturan & jejak internal tenant (Phase 1)
            $deletedCounts['store_settings'] = DB::table('store_settings')->where('tenant_id', $tenantId)->delete();
            $deletedCounts['payment_methods'] = DB::table('payment_methods')->where('tenant_id', $tenantId)->delete();
            $deletedCounts['audit_logs'] = DB::table('audit_logs')->where('tenant_id', $tenantId)->delete();

            // 9. Relasi RBAC & karyawan (hard delete agar email langsung bebas dipakai mendaftar ulang)
            if (!empty($userIds)) {
                $deletedCounts['user_roles'] = DB::table('user_roles')->whereIn('user_id', $userIds)->delete();
                $deletedCounts['user_permissions'] = DB::table('user_permissions')->whereIn('user_id', $userIds)->delete();
                $deletedCounts['users'] = DB::table('users')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $userIds)
                    ->delete();
            } else {
                $deletedCounts['user_roles'] = 0;
                $deletedCounts['user_permissions'] = 0;
                $deletedCounts['users'] = 0;
            }

            // 10. Struktur organisasi (branches -> stores -> tenants)
            $deletedCounts['branches'] = DB::table('branches')->where('tenant_id', $tenantId)->delete();
            $deletedCounts['stores'] = DB::table('stores')->where('tenant_id', $tenantId)->delete();
            $deletedCounts['tenants'] = DB::table('tenants')->where('id', $tenantId)->delete();

            // Catat 1 audit log level platform (tenant_id = null)
            AuditLog::create([
                'tenant_id' => null,
                'actor_id' => $actor->id,
                'action' => 'super_admin.tenant_hard_deleted',
                'auditable_type' => Tenant::class,
                'auditable_id' => $tenantId,
                'old_values' => $snapshot,
                'new_values' => [
                    'deleted_counts' => $deletedCounts,
                    'files_queued' => count($filePaths),
                ],
                'ip_address' => request()?->ip(),
                'user_agent' => substr((string) request()?->userAgent(), 0, 500),
            ]);
        });

        // 3. Hapus file fisik tepat setelah DB::transaction berhasil tanpa error
        $this->deletePhysicalFiles($filePaths, $tenantId);

        return [
            'tenant' => $snapshot,
            'tables' => $deletedCounts,
            'files_removed' => count($filePaths),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function collectTenantFilePaths(int $tenantId): array
    {
        $sources = [
            ['stores', 'logo_path'],
            ['stores', 'qris_image_path'],
            ['categories', 'image_path'],
            ['products', 'image_path'],
            ['expenses', 'receipt_path'],
            ['transactions', 'payment_proof_path'],
        ];

        $paths = [];
        foreach ($sources as [$table, $column]) {
            $rows = DB::table($table)
                ->where('tenant_id', $tenantId)
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->pluck($column);

            foreach ($rows as $raw) {
                $normalized = $this->normalizePublicDiskPath((string) $raw);
                if ($normalized !== null) {
                    $paths[$normalized] = true;
                }
            }
        }

        return array_keys($paths);
    }

    private function normalizePublicDiskPath(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
            return null;
        }

        $trimmed = str_replace('\\', '/', $trimmed);
        $trimmed = ltrim($trimmed, '/');
        if (str_starts_with($trimmed, 'storage/')) {
            $trimmed = substr($trimmed, strlen('storage/'));
        }

        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param array<int, string> $filePaths
     */
    private function deletePhysicalFiles(array $filePaths, int $tenantId): void
    {
        $disk = Storage::disk('public');

        foreach ($filePaths as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }

        foreach ([
            "store-logos/tenant-{$tenantId}",
            "store-qris/tenant-{$tenantId}",
            "payment-proofs/tenant-{$tenantId}",
        ] as $dir) {
            if ($disk->exists($dir)) {
                $disk->deleteDirectory($dir);
            }
        }
    }
}
