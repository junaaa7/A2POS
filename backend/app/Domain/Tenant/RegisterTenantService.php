<?php

namespace App\Domain\Tenant;

use App\Domain\Audit\AuditService;
use App\Domain\License\LicenseService;
use App\Models\Branch;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegisterTenantService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StoreSettingService $storeSettings,
        private readonly BusinessCategoryPresetService $categoryPresets,
        private readonly LicenseService $licenseService,
        private readonly AuditService $audit
    ) {}

    /**
     * @return array{user: User, token: string, tenant: Tenant}
     */
    public function register(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $code = $this->generateUniqueTenantCode();

            $tenant = Tenant::create([
                'code' => $code,
                'name' => trim((string) $data['store_name']),
                'owner_email' => strtolower(trim((string) $data['email'])),
                'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
                'business_type' => (string) $data['business_type'],
                'status' => 'active',
            ]);

            $store = Store::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'name' => trim((string) $data['store_name']),
                'phone' => $tenant->phone,
                'email' => $tenant->owner_email,
                'address' => isset($data['address']) && trim((string) $data['address']) !== '' ? trim((string) $data['address']) : null,
                'currency' => 'IDR',
                'timezone' => 'Asia/Jakarta',
            ]);

            $branch = Branch::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'code' => 'CAB-PUSAT',
                'name' => 'Cabang Pusat',
                'phone' => $tenant->phone,
                'address' => $store->address,
                'is_main' => true,
            ]);

            // Set tenant context agar operasi domain service selama registrasi konsisten
            $this->context->set($tenant->id, $store->id, $branch->id);

            $methods = [
                ['code' => 'cash', 'name' => 'Tunai', 'type' => 'cash', 'requires_online' => false, 'sort_order' => 1],
                ['code' => 'qris_dynamic', 'name' => 'QRIS Online', 'type' => 'qris', 'requires_online' => true, 'sort_order' => 2],
                ['code' => 'bank_transfer', 'name' => 'Transfer Bank', 'type' => 'transfer', 'requires_online' => false, 'sort_order' => 3],
                ['code' => 'debit_card', 'name' => 'Kartu Debit/Kredit', 'type' => 'card', 'requires_online' => false, 'sort_order' => 4],
            ];
            foreach ($methods as $m) {
                PaymentMethod::withoutGlobalScopes()->create(array_merge($m, [
                    'tenant_id' => $tenant->id,
                    'store_id' => $store->id,
                ]));
            }

            // Satuan dasar & kategori pengeluaran awal agar toko siap operasional
            Unit::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Piece',
                'short_name' => 'pcs',
            ]);
            ExpenseCategory::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Operasional Toko',
                'description' => 'Biaya operasional harian',
                'is_active' => true,
            ]);

            // Kategori produk bawaan sesuai jenis usaha toko
            $this->categoryPresets->seedDefaultCategories($tenant->id, $tenant->business_type);

            $owner = User::create([
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'branch_id' => $branch->id,
                'name' => trim((string) $data['owner_name']),
                'email' => $tenant->owner_email,
                'email_verified_at' => $data['email_verified_at'] ?? null,
                'phone' => $tenant->phone,
                'password' => (string) $data['password'],
                'is_active' => true,
                'last_login_at' => now(),
            ]);

            $ownerRole = Role::where('name', 'owner')->firstOrFail();
            $owner->roles()->sync([$ownerRole->id]);

            // Terapkan preset modul usaha pilihan saat pendaftaran
            $this->storeSettings->applyBusinessPreset($store, (string) $data['business_type']);

            // Buat Trial License 14 hari otomatis jika paket trial tersedia
            $trialPlan = Plan::where('code', 'trial')->where('is_active', true)->first();
            if ($trialPlan) {
                $this->licenseService->generate(
                    $tenant,
                    $trialPlan,
                    ['auto_activate' => true, 'notes' => 'Lisensi Uji Coba Otomatis saat Registrasi'],
                    $owner
                );
            }

            $this->audit->log('auth.tenant_registered', $tenant, null, [
                'tenant_code' => $tenant->code,
                'store_name' => $store->name,
                'business_type' => $tenant->business_type,
                'owner_email' => $owner->email,
            ]);

            $deviceName = isset($data['device_name']) && trim((string) $data['device_name']) !== ''
                ? substr(trim((string) $data['device_name']), 0, 120)
                : 'web-browser';

            $token = $owner->createToken($deviceName)->plainTextToken;

            return [
                'user' => $owner->load(['roles', 'tenant', 'store', 'branch']),
                'token' => $token,
                'tenant' => $tenant,
            ];
        });
    }

    private function generateUniqueTenantCode(): string
    {
        do {
            $code = 'A2-' . strtoupper(Str::random(6));
        } while (Tenant::where('code', $code)->exists());

        return $code;
    }
}
