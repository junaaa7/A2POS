<?php

namespace Tests\Feature;

use App\Domain\License\Ed25519Signer;
use App\Models\Branch;
use App\Models\License;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Role;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class Phase6LicenseAndSuperAdminTest extends TestCase
{
    use RefreshDatabase;

    private string $privateKeyB64;
    private string $publicKeyB64;
    private User $superAdmin;
    private Tenant $tenantA;
    private Store $storeA;
    private Branch $branchA;
    private User $ownerA;
    private User $cashierA;
    private PaymentMethod $cashA;
    private Product $productA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);

        // Generate keypair Ed25519 sementara khusus test dan aktifkan enforcement ketat
        $keypair = sodium_crypto_sign_keypair();
        $this->privateKeyB64 = base64_encode(sodium_crypto_sign_secretkey($keypair));
        $this->publicKeyB64 = base64_encode(sodium_crypto_sign_publickey($keypair));

        config([
            'a2pos.license.enforce' => true,
            'a2pos.license.private_key' => $this->privateKeyB64,
            'a2pos.license.public_key' => $this->publicKeyB64,
            'a2pos.license.offline_grace_days' => 7,
        ]);

        $this->superAdmin = User::create([
            'name' => 'Super Admin Test',
            'email' => 'sa@a2pos.id',
            'password' => 'SuperAdmin#2026',
            'is_active' => true,
        ]);
        $this->superAdmin->roles()->sync([Role::where('name', 'super_admin')->first()->id]);

        $this->tenantA = Tenant::create([
            'code' => 'T-P6-A',
            'name' => 'Toko Alpha P6',
            'owner_email' => 'ownera@p6.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $this->storeA = Store::create(['tenant_id' => $this->tenantA->id, 'name' => 'Store Alpha']);
        $this->branchA = Branch::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'MAIN',
            'name' => 'Cabang Alpha',
            'is_main' => true,
        ]);

        $this->ownerA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Owner Alpha',
            'email' => 'ownera@p6.id',
            'password' => 'Password#123',
        ]);
        $this->ownerA->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->cashierA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Kasir Alpha',
            'email' => 'kasira@p6.id',
            'password' => 'Password#123',
        ]);
        $this->cashierA->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->cashA = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
        ]);

        $this->productA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'type' => 'standard',
            'sku' => 'ALP-001',
            'name' => 'Produk Alpha Rahasia',
            'cost_price' => 5000,
            'sell_price' => 10000,
            'track_stock' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA->id,
            'product_id' => $this->productA->id,
            'quantity' => 50,
        ]);
    }

    public function test_ed25519_signature_verification_and_anti_tampering(): void
    {
        $signer = app(Ed25519Signer::class);
        $payload = [
            'license_key' => 'A2POS-TEST-1234-ABCD-5678',
            'tenant_id' => $this->tenantA->id,
            'plan_code' => 'business',
            'expires_at' => now()->addDays(30)->toIso8601String(),
        ];

        $token = $signer->signPayload($payload);
        $verified = $signer->verifyToken($token, $this->publicKeyB64);

        $this->assertNotNull($verified);
        $this->assertEquals('A2POS-TEST-1234-ABCD-5678', $verified['license_key']);

        // Ubah 1 karakter payload -> verifikasi WAJIB gagal (null)
        [$pPart, $sPart] = explode('.', $token);
        $tamperedChar = $pPart[0] === 'A' ? 'B' : 'A';
        $tamperedPayloadToken = $tamperedChar . substr($pPart, 1) . '.' . $sPart;
        $this->assertNull($signer->verifyToken($tamperedPayloadToken, $this->publicKeyB64));

        // Ubah 1 karakter signature -> verifikasi WAJIB gagal (null)
        $tamperedSigChar = $sPart[0] === 'A' ? 'B' : 'A';
        $tamperedSigToken = $pPart . '.' . $tamperedSigChar . substr($sPart, 1);
        $this->assertNull($signer->verifyToken($tamperedSigToken, $this->publicKeyB64));
    }

    public function test_super_admin_console_operations_and_rbac_guard(): void
    {
        // Owner & Cashier ditolak 403 di seluruh route /super-admin/*
        $this->actingAs($this->ownerA, 'sanctum')->getJson('/api/v1/super-admin/dashboard')->assertForbidden();
        $this->actingAs($this->cashierA, 'sanctum')->getJson('/api/v1/super-admin/tenants')->assertForbidden();

        $businessPlan = Plan::where('code', 'business')->firstOrFail();

        // Super Admin membuat customer baru lengkap dengan Store, Branch, Owner & Lisensi awal
        $createRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/tenants', [
                'name' => 'Kedai Kopi Maju',
                'business_type' => 'cafe_restaurant',
                'owner_name' => 'Rina Pemilik',
                'owner_email' => 'rina@kopimaju.id',
                'owner_password' => 'Password#123',
                'plan_id' => $businessPlan->id,
                'auto_activate_license' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.tenant.name', 'Kedai Kopi Maju')
            ->assertJsonPath('data.license.status', 'active');

        $licenseId = $createRes->json('data.license.id');

        // Super Admin kelola paket, renew, suspend, catat versi aplikasi, dan lihat dashboard
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/plans', [
                'code' => 'promo_q1',
                'name' => 'Promo Q1',
                'price' => 149000,
                'duration_days' => 60,
                'max_devices' => 3,
                'max_branches' => 2,
                'max_users' => 10,
                'offline_grace_days' => 7,
            ])
            ->assertCreated();

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/v1/super-admin/licenses/{$licenseId}/renew", ['extend_days' => 30])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->actingAs($this->superAdmin, 'sanctum')
            ->patchJson("/api/v1/super-admin/licenses/{$licenseId}/status", ['status' => 'suspended', 'reason' => 'Tunggakan'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended');

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/versions', [
                'version' => '1.1.0',
                'channel' => 'stable',
                'min_supported_version' => '1.0.0',
                'release_notes' => 'Perbaikan performa sinkronisasi.',
            ])
            ->assertCreated();

        $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson('/api/v1/super-admin/dashboard')
            ->assertOk()
            ->assertJsonStructure(['kpi' => ['total_tenants', 'active_licenses', 'suspended_licenses', 'active_devices'], 'licenses_by_plan', 'recent_logs']);
    }

    public function test_activation_device_binding_limit_and_reset_devices(): void
    {
        $trialPlan = Plan::where('code', 'trial')->firstOrFail(); // max_devices = 1

        $genRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/licenses', [
                'tenant_id' => $this->tenantA->id,
                'plan_id' => $trialPlan->id,
                'max_devices' => 1,
            ])
            ->assertCreated();

        $licenseId = $genRes->json('data.id');
        $licenseKey = $genRes->json('data.license_key');

        // Aktivasi oleh Device-1 -> sukses & menghasilkan signed_token Ed25519 valid
        $act1 = $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $licenseKey,
                'device_fingerprint' => 'fp-device-0001-alpha',
                'device_name' => 'Kasir Utama 1',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('license.status', 'active');

        $verified = app(Ed25519Signer::class)->verifyToken($act1->json('signed_token'), $this->publicKeyB64);
        $this->assertNotNull($verified);
        $this->assertEquals('fp-device-0001-alpha', $verified['device_fingerprint']);

        // Aktivasi oleh Device-2 pada lisensi max_devices=1 -> ditolak 403 DEVICE_LIMIT_REACHED
        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $licenseKey,
                'device_fingerprint' => 'fp-device-0002-beta',
                'device_name' => 'Tablet Kasir 2',
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_LIMIT_REACHED');

        // Super Admin reset perangkat -> Device-2 berhasil aktivasi
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/v1/super-admin/licenses/{$licenseId}/reset-devices")
            ->assertOk()
            ->assertJsonPath('deactivated_count', 1);

        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $licenseKey,
                'device_fingerprint' => 'fp-device-0002-beta',
                'device_name' => 'Tablet Kasir 2',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_periodic_validation_and_revocation(): void
    {
        $plan = Plan::where('code', 'personal')->firstOrFail();

        $gen = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/licenses', [
                'tenant_id' => $this->tenantA->id,
                'plan_id' => $plan->id,
            ])
            ->assertCreated();

        $licenseId = $gen->json('data.id');
        $key = $gen->json('data.license_key');

        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $key,
                'device_fingerprint' => 'fp-periodic-device-01',
            ])
            ->assertOk();

        // Validasi periodik memperpanjang token & offline_grace_until
        $valRes = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/licenses/validate', [
                'device_fingerprint' => 'fp-periodic-device-01',
            ])
            ->assertOk()
            ->assertJsonPath('valid', true);

        $this->assertNotEmpty($valRes->json('signed_token'));
        $this->assertNotEmpty($valRes->json('payload.offline_grace_until'));

        // Super Admin suspend lisensi -> validasi berikutnya mengembalikan valid=false LICENSE_SUSPENDED
        $this->actingAs($this->superAdmin, 'sanctum')
            ->patchJson("/api/v1/super-admin/licenses/{$licenseId}/status", [
                'status' => 'suspended',
                'reason' => 'Pelanggaran kebijakan',
            ])
            ->assertOk();

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/licenses/validate', [
                'device_fingerprint' => 'fp-periodic-device-01',
            ])
            ->assertOk()
            ->assertJsonPath('valid', false)
            ->assertJsonPath('reason_code', 'LICENSE_SUSPENDED');
    }

    public function test_cross_tenant_license_key_activation_is_rejected(): void
    {
        $plan = Plan::where('code', 'business')->firstOrFail();
        $keyA = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/licenses', [
                'tenant_id' => $this->tenantA->id,
                'plan_id' => $plan->id,
            ])
            ->assertCreated()
            ->json('data.license_key');

        // Buat Tenant B + Owner B
        $tenantB = Tenant::create([
            'code' => 'T-P6-B',
            'name' => 'Toko Beta P6',
            'owner_email' => 'ownerb@p6.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Store Beta']);
        $branchB = Branch::create(['tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'code' => 'MAIN', 'name' => 'Main B', 'is_main' => true]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'branch_id' => $branchB->id,
            'name' => 'Owner Beta',
            'email' => 'ownerb@p6.id',
            'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->first()->id]);

        // Tenant B mencoba mengaktivasi key milik Tenant A -> ditolak 422
        $this->actingAs($ownerB, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $keyA,
                'device_fingerprint' => 'fp-tenant-b-device',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);
    }

    public function test_expired_license_graceful_degradation_and_backup_access(): void
    {
        $plan = Plan::where('code', 'personal')->firstOrFail();

        // Buat lisensi yang aktif dulu, lakukan 1 transaksi, lalu jadikan kedaluwarsa (kemarin)
        $licRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/licenses', [
                'tenant_id' => $this->tenantA->id,
                'plan_id' => $plan->id,
                'auto_activate' => true,
            ])
            ->assertCreated();
        $licenseId = $licRes->json('data.id');

        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100000])
            ->assertCreated();

        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashA->id, 'amount' => 10000]],
            ])
            ->assertCreated();

        // Buat lisensi kedaluwarsa & jalankan command check-expired-licenses
        License::withoutGlobalScopes()->whereKey($licenseId)->update(['expires_at' => now()->subDay()]);
        $this->artisan('a2pos:check-expired-licenses')->assertSuccessful();
        $this->assertDatabaseHas('licenses', ['id' => $licenseId, 'status' => 'expired']);

        // Operasi tulis (POS transaksi & tambah produk) ditolak 402 LICENSE_EXPIRED
        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashA->id, 'amount' => 10000]],
            ])
            ->assertStatus(402)
            ->assertJsonPath('code', 'LICENSE_EXPIRED')
            ->assertJsonPath('allow_backup', true);

        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'standard',
                'sku' => 'NEW-EXP',
                'name' => 'Produk Gagal',
                'cost_price' => 1000,
                'sell_price' => 2000,
            ])
            ->assertStatus(402)
            ->assertJsonPath('code', 'LICENSE_EXPIRED');

        // Operasi BACA & BACKUP tetap 200 OK dan data tidak terhapus
        $this->actingAs($this->ownerA, 'sanctum')->getJson('/api/v1/transactions')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->ownerA, 'sanctum')->getJson('/api/v1/reports/sales')->assertOk();

        $backupRes = $this->actingAs($this->ownerA, 'sanctum')->get('/api/v1/exports/backup');
        $backupRes->assertOk();
        $zipContent = file_get_contents($backupRes->getFile()->getPathname());
        $this->assertStringStartsWith('PK', $zipContent);
    }

    public function test_backup_archive_enforces_strict_multi_tenant_isolation(): void
    {
        // Buat Tenant B dengan produk rahasia B
        $tenantB = Tenant::create([
            'code' => 'T-P6-ISO',
            'name' => 'Toko Beta Rahasia',
            'owner_email' => 'owneriso@p6.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        Store::create(['tenant_id' => $tenantB->id, 'name' => 'Store Beta']);
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id,
            'type' => 'standard',
            'sku' => 'BETA-SECRET-999',
            'name' => 'Produk Rahasia Tenant B',
            'cost_price' => 9000,
            'sell_price' => 18000,
            'track_stock' => true,
        ]);

        // Tenant A mengunduh backup (bahkan tanpa lisensi aktif!)
        $backupRes = $this->actingAs($this->ownerA, 'sanctum')->get('/api/v1/exports/backup');
        $backupRes->assertOk();

        $zipFile = $backupRes->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipFile) === true);

        $productsCsv = (string) $zip->getFromName('products.csv');
        $profileJson = (string) $zip->getFromName('store_profile.json');
        $zip->close();

        $this->assertStringContainsString('Produk Alpha Rahasia', $productsCsv);
        $this->assertStringContainsString('ALP-001', $productsCsv);
        $this->assertStringNotContainsString('Produk Rahasia Tenant B', $productsCsv);
        $this->assertStringNotContainsString('BETA-SECRET-999', $productsCsv);
        $this->assertStringContainsString('T-P6-A', $profileJson);
    }

    public function test_renew_upgrade_from_trial_to_enterprise_and_lifetime_syncs_quota_and_expiry(): void
    {
        $trialPlan = Plan::where('code', 'trial')->firstOrFail();
        $enterprisePlan = Plan::where('code', 'enterprise')->firstOrFail();
        $lifetimePlan = Plan::where('code', 'lifetime')->firstOrFail();

        // 1. Terbitkan lisensi Trial 14 hari aktif untuk Tenant A
        $genRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/licenses', [
                'tenant_id' => $this->tenantA->id,
                'plan_id' => $trialPlan->id,
                'auto_activate' => true,
            ])
            ->assertCreated();

        $licenseId = $genRes->json('data.id');
        $initialExpiry = \Illuminate\Support\Carbon::parse($genRes->json('data.expires_at'));

        // 2. Perpanjang & upgrade dari Trial -> Enterprise (365 hari, max_devices = 20)
        $entRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/v1/super-admin/licenses/{$licenseId}/renew", [
                'plan_id' => $enterprisePlan->id,
                'notes' => 'Upgrade tahunan Enterprise',
            ])
            ->assertOk()
            ->assertJsonPath('data.plan_id', $enterprisePlan->id)
            ->assertJsonPath('data.type', 'enterprise')
            ->assertJsonPath('data.max_devices', 20)
            ->assertJsonPath('data.offline_grace_days', $enterprisePlan->offline_grace_days)
            ->assertJsonPath('data.status', 'active');

        $enterpriseExpiry = \Illuminate\Support\Carbon::parse($entRes->json('data.expires_at'));
        $expectedEnterpriseExpiry = $initialExpiry->copy()->addDays(365);
        $this->assertLessThanOrEqual(
            60,
            abs($enterpriseExpiry->diffInSeconds($expectedEnterpriseExpiry)),
            'Masa aktif upgrade Enterprise harus bertambah tepat 365 hari dari tanggal kedaluwarsa aktif sebelumnya.'
        );

        $this->assertDatabaseHas('subscriptions', [
            'tenant_id' => $this->tenantA->id,
            'plan_id' => $enterprisePlan->id,
            'amount_paid' => $enterprisePlan->price,
        ]);

        $this->assertDatabaseHas('license_logs', [
            'license_id' => $licenseId,
            'event' => 'renewed',
        ]);

        // 3. Upgrade ke paket Lifetime -> type = lifetime, max_devices = 10, expires_at = null
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/v1/super-admin/licenses/{$licenseId}/renew", [
                'plan_id' => $lifetimePlan->id,
                'is_lifetime' => true,
                'extend_days' => null,
                'expires_at' => null,
                'notes' => 'Upgrade ke Lifetime',
            ])
            ->assertOk()
            ->assertJsonPath('data.plan_id', $lifetimePlan->id)
            ->assertJsonPath('data.type', 'lifetime')
            ->assertJsonPath('data.max_devices', 10)
            ->assertJsonPath('data.offline_grace_days', $lifetimePlan->offline_grace_days)
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.status', 'active');

        $this->assertDatabaseHas('licenses', [
            'id' => $licenseId,
            'plan_id' => $lifetimePlan->id,
            'type' => 'lifetime',
            'max_devices' => 10,
            'expires_at' => null,
            'status' => 'active',
        ]);
    }

    public function test_license_activation_and_full_backup_are_strictly_owner_only_while_heartbeat_works_for_staff(): void
    {
        $adminA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Admin Alpha',
            'email' => 'admina@p6.id',
            'password' => 'Password#123',
        ]);
        $adminA->roles()->sync([Role::where('name', 'admin')->first()->id]);

        $plan = Plan::where('code', 'business')->firstOrFail();

        // Terbitkan lisensi untuk Tenant A
        $genRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/licenses', [
                'tenant_id' => $this->tenantA->id,
                'plan_id' => $plan->id,
            ])
            ->assertCreated();
        $licenseKey = $genRes->json('data.license_key');
        $licenseId = $genRes->json('data.id');

        // 1 & 2. Admin dan Kasir DITOLAK mengunduh Full Backup Data -> 403
        $this->actingAs($adminA, 'sanctum')
            ->getJson('/api/v1/exports/backup')
            ->assertForbidden()
            ->assertJsonPath('message', 'Hanya Pemilik Toko (Owner) yang diizinkan mengunduh backup data toko.');

        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/exports/backup')
            ->assertForbidden()
            ->assertJsonPath('message', 'Hanya Pemilik Toko (Owner) yang diizinkan mengunduh backup data toko.');

        // 3. Admin dan Kasir DITOLAK mengaktivasi lisensi -> 403
        $this->actingAs($adminA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $licenseKey,
                'device_fingerprint' => 'fp-admin-attempt-01',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Hanya Pemilik Toko (Owner) yang dapat mengelola aktivasi lisensi.');

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $licenseKey,
                'device_fingerprint' => 'fp-cashier-attempt-01',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Hanya Pemilik Toko (Owner) yang dapat mengelola aktivasi lisensi.');

        // 4. Owner SUKSES penuh aktivasi lisensi & unduh backup (termasuk saat lisensi expired)
        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/licenses/activate', [
                'license_key' => $licenseKey,
                'device_fingerprint' => 'fp-owner-terminal-01',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $backupOk = $this->actingAs($this->ownerA, 'sanctum')->get('/api/v1/exports/backup');
        $backupOk->assertOk();
        $this->assertStringStartsWith('PK', (string) file_get_contents($backupOk->getFile()->getPathname()));

        // 5. Heartbeat & status lisensi TETAP 200 OK untuk Admin dan Kasir
        $this->actingAs($adminA, 'sanctum')
            ->getJson('/api/v1/licenses/status')
            ->assertOk()
            ->assertJsonPath('license.license_key', $licenseKey);

        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/licenses/status')
            ->assertOk()
            ->assertJsonPath('license.license_key', $licenseKey);

        $this->actingAs($adminA, 'sanctum')
            ->postJson('/api/v1/licenses/validate', [
                'device_fingerprint' => 'fp-owner-terminal-01',
            ])
            ->assertOk()
            ->assertJsonPath('valid', true);

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/licenses/validate', [
                'device_fingerprint' => 'fp-owner-terminal-01',
            ])
            ->assertOk()
            ->assertJsonPath('valid', true);

        // Saat lisensi expired, Owner tetap bisa backup sedangkan Admin tetap ditolak 403
        License::withoutGlobalScopes()->whereKey($licenseId)->update([
            'status' => 'expired',
            'expires_at' => now()->subDay(),
        ]);

        $expiredBackupOwner = $this->actingAs($this->ownerA, 'sanctum')->get('/api/v1/exports/backup');
        $expiredBackupOwner->assertOk();
        $this->assertStringStartsWith('PK', (string) file_get_contents($expiredBackupOwner->getFile()->getPathname()));

        $this->actingAs($adminA, 'sanctum')
            ->getJson('/api/v1/exports/backup')
            ->assertForbidden();
    }
}
