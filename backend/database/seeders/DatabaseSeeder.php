<?php

namespace Database\Seeders;

use App\Domain\License\LicenseKeyGenerator;
use App\Models\ApplicationVersion;
use App\Models\Branch;
use App\Models\License;
use App\Models\LicenseLog;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolePermissionSeeder::class,
            PlanSeeder::class,
        ]);

        // 1. Platform Super Admin
        $superAdmin = User::firstOrCreate(
            ['email' => 'superadmin@a2pos.id'],
            ['name' => 'A2POS Super Admin', 'password' => 'SuperAdmin#2026', 'is_active' => true]
        );
        $superAdmin->roles()->sync([Role::where('name', 'super_admin')->first()->id]);

        // 2. Demo Tenant untuk verifikasi & pengembangan lokal
        $tenant = Tenant::firstOrCreate(
            ['code' => 'TOKO-NUSANTARA'],
            [
                'name' => 'Toko Nusantara Mart',
                'owner_email' => 'owner@nusantaramart.id',
                'phone' => '081234567890',
                'business_type' => 'grocery',
                'status' => 'active',
            ]
        );

        $store = Store::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Nusantara Mart'],
            ['currency' => 'IDR', 'timezone' => 'Asia/Jakarta', 'address' => 'Jl. Merdeka No. 10, Tangerang']
        );

        $branch = Branch::firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'CAB-PUSAT'],
            ['store_id' => $store->id, 'name' => 'Cabang Pusat', 'is_main' => true]
        );

        // Default Payment Methods
        $methods = [
            ['code' => 'cash', 'name' => 'Tunai', 'type' => 'cash', 'requires_online' => false, 'sort_order' => 1],
            ['code' => 'qris_dynamic', 'name' => 'QRIS Online', 'type' => 'qris', 'requires_online' => true, 'sort_order' => 2],
            ['code' => 'bank_transfer', 'name' => 'Transfer Bank', 'type' => 'transfer', 'requires_online' => false, 'sort_order' => 3],
            ['code' => 'debit_card', 'name' => 'Kartu Debit/Kredit', 'type' => 'card', 'requires_online' => false, 'sort_order' => 4],
        ];
        foreach ($methods as $m) {
            PaymentMethod::firstOrCreate(
                ['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => $m['code']],
                $m
            );
        }

        // Demo Owner & Cashier
        $owner = User::firstOrCreate(
            ['email' => 'owner@nusantaramart.id'],
            [
                'tenant_id' => $tenant->id, 'store_id' => $store->id, 'branch_id' => $branch->id,
                'name' => 'Budi Santoso', 'password' => 'Owner#2026', 'pin_hash' => Hash::make('123456'),
            ]
        );
        if (!$owner->pin_hash) {
            $owner->update(['pin_hash' => Hash::make('123456')]);
        }
        $owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $cashier = User::firstOrCreate(
            ['email' => 'kasir@nusantaramart.id'],
            [
                'tenant_id' => $tenant->id, 'store_id' => $store->id, 'branch_id' => $branch->id,
                'name' => 'Siti Kasir', 'password' => 'Kasir#2026', 'pin_hash' => Hash::make('654321'),
            ]
        );
        if (!$cashier->pin_hash) {
            $cashier->update(['pin_hash' => Hash::make('654321')]);
        }
        $cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        // 3. Lisensi Aktif Paket Business untuk Demo Tenant (agar lokal jalan mulus dengan A2POS_LICENSE_ENFORCE=true)
        $businessPlan = Plan::where('code', 'business')->first();
        if ($businessPlan && !License::withoutGlobalScopes()->where('tenant_id', $tenant->id)->exists()) {
            $now = now();
            $expiresAt = $now->copy()->addDays(365);

            $subscription = Subscription::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $businessPlan->id,
                'status' => 'active',
                'starts_at' => $now,
                'ends_at' => $expiresAt,
                'amount_paid' => $businessPlan->price,
                'notes' => 'Lisensi Demo Seeder',
            ]);

            $license = License::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $businessPlan->id,
                'subscription_id' => $subscription->id,
                'license_key' => app(LicenseKeyGenerator::class)->generate(),
                'type' => 'business',
                'status' => 'active',
                'max_devices' => $businessPlan->max_devices,
                'offline_grace_days' => $businessPlan->offline_grace_days,
                'issued_at' => $now,
                'activated_at' => $now,
                'expires_at' => $expiresAt,
                'last_validated_at' => $now,
                'notes' => 'Lisensi aktif demo TOKO-NUSANTARA',
            ]);

            LicenseLog::withoutGlobalScopes()->create([
                'license_id' => $license->id,
                'tenant_id' => $tenant->id,
                'actor_id' => $superAdmin->id,
                'event' => 'generated',
                'metadata' => ['plan_code' => 'business', 'source' => 'DatabaseSeeder'],
                'created_at' => $now,
            ]);
        }

        // 4. Rilis Versi Aplikasi Awal
        ApplicationVersion::firstOrCreate(
            ['version' => '1.0.0'],
            [
                'channel' => 'stable',
                'min_supported_version' => '1.0.0',
                'is_force_update' => false,
                'is_active' => true,
                'release_notes' => 'Rilis perdana A2POS Universal Point of Sale (PWA Offline-First & Lisensi Ed25519).',
                'released_at' => now(),
            ]
        );

        // 5. Demo Katalog, Produk, Customer, Supplier & Kategori Pengeluaran
        $this->call(DemoCatalogSeeder::class);
    }
}
