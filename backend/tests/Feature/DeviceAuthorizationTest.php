<?php

namespace Tests\Feature;

use App\Domain\License\Ed25519Signer;
use App\Models\Branch;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeviceAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private string $privateKeyB64;
    private string $publicKeyB64;
    private User $superAdmin;
    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private User $admin;
    private User $cashier;
    private License $license;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);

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
            'name' => 'Super Admin Platform',
            'email' => 'sa@a2pos.id',
            'password' => 'SuperAdmin#2026',
            'is_active' => true,
        ]);
        $this->superAdmin->roles()->sync([Role::where('name', 'super_admin')->first()->id]);

        $this->tenant = Tenant::create([
            'code' => 'TOKO-DEV',
            'name' => 'Toko Opsi B',
            'owner_email' => 'owner@opsib.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $this->store = Store::create(['tenant_id' => $this->tenant->id, 'name' => 'Toko Opsi B']);
        $this->branch = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'MAIN',
            'name' => 'Cabang Pusat',
            'is_main' => true,
        ]);

        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Pemilik Toko',
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('123456'),
            'is_active' => true,
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->admin = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Admin Toko',
            'email' => 'admin@opsib.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('222333'),
            'is_active' => true,
        ]);
        $this->admin->roles()->sync([Role::where('name', 'admin')->first()->id]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Kasir Toko',
            'email' => 'kasir@opsib.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('654321'),
            'is_active' => true,
        ]);
        $this->cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        // Terbitkan lisensi aktif Personal (max_devices = 2) dengan awal 0/2 terikat
        $personalPlan = Plan::where('code', 'personal')->firstOrFail();
        $this->license = License::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'plan_id' => $personalPlan->id,
            'license_key' => 'A2POS-DEVB-1111-2222-3333',
            'type' => 'personal',
            'status' => 'active',
            'max_devices' => 2,
            'offline_grace_days' => 7,
            'issued_at' => now(),
            'activated_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);
    }

    public function test_owner_auto_binds_on_first_login_and_relogin_does_not_consume_extra_quota(): void
    {
        $this->assertEquals(0, $this->license->activeActivationsCount());

        // 1. Owner login pertama dari device-A -> otomatis terikat (1/2) & dapat signed_token Ed25519 valid
        $res1 = $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-A-fingerprint-001',
            'device_name' => 'Chrome di Windows (Kasir 1)',
        ])
            ->assertOk()
            ->assertJsonPath('user.license.active_devices', 1)
            ->assertJsonPath('user.license.max_devices', 2);

        $signedToken = $res1->json('license_token');
        $this->assertNotEmpty($signedToken);
        $this->assertSame($signedToken, $res1->json('signed_token'));

        $verified = app(Ed25519Signer::class)->verifyToken($signedToken, $this->publicKeyB64);
        $this->assertNotNull($verified);
        $this->assertSame('device-A-fingerprint-001', $verified['device_fingerprint']);

        $this->assertDatabaseHas('license_logs', [
            'license_id' => $this->license->id,
            'event' => 'auto_bound_owner',
            'device_fingerprint' => 'device-A-fingerprint-001',
        ]);

        // 2. Owner login ulang dari perangkat yang sama -> tetap 1/2 (tidak memakan kuota ganda)
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-A-fingerprint-001',
            'device_name' => 'Chrome di Windows (Kasir 1)',
        ])
            ->assertOk()
            ->assertJsonPath('user.license.active_devices', 1);

        $this->assertEquals(1, $this->license->fresh()->activeActivationsCount());
    }

    public function test_admin_and_cashier_succeed_on_authorized_device_and_are_blocked_on_foreign_device(): void
    {
        // Owner login di device-A untuk mengotorisasi terminal A
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-A-fingerprint-001',
            'device_name' => 'Tablet Kasir Depan',
        ])->assertOk();

        // 3. Admin & Kasir BERHASIL login di device-A (Email/Sandi & Quick PIN Login)
        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-A-fingerprint-001',
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'license_token', 'user']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'kasir@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-A-fingerprint-001',
        ])->assertOk();

        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => 'TOKO-DEV',
            'user_id' => $this->cashier->id,
            'pin' => '654321',
            'branch_id' => $this->branch->id,
            'device_fingerprint' => 'device-A-fingerprint-001',
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'license_token', 'user']);

        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => 'TOKO-DEV',
            'user_id' => $this->admin->id,
            'pin' => '222333',
            'branch_id' => $this->branch->id,
            'device_fingerprint' => 'device-A-fingerprint-001',
        ])->assertOk();

        // 4. Admin & Kasir DITOLAK di perangkat asing (device-B) dengan 403 DEVICE_NOT_AUTHORIZED
        $this->postJson('/api/v1/auth/login', [
            'email' => 'kasir@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-B-foreign-999',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_NOT_AUTHORIZED');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-B-foreign-999',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_NOT_AUTHORIZED');

        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => 'TOKO-DEV',
            'user_id' => $this->cashier->id,
            'pin' => '654321',
            'branch_id' => $this->branch->id,
            'device_fingerprint' => 'device-B-foreign-999',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_NOT_AUTHORIZED');

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'auth.device_not_authorized',
        ]);
    }

    public function test_full_device_quota_blocks_new_owner_device_and_unbinding_frees_slot_and_revokes_staff(): void
    {
        // Owner login di device-A (1/2) dan device-B (2/2)
        $loginA = $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-A-fp-01',
            'device_name' => 'PC Kasir Utama',
        ])->assertOk();
        $ownerTokenA = $loginA->json('token');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-B-fp-02',
            'device_name' => 'Tablet Cadangan',
        ])
            ->assertOk()
            ->assertJsonPath('user.license.active_devices', 2);

        // 5. Kuota penuh (2/2) -> Owner mencoba login di device-C ditolak 403 DEVICE_QUOTA_EXCEEDED
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-C-fp-03',
            'device_name' => 'HP Baru',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_QUOTA_EXCEEDED')
            ->assertJsonPath('used_devices', 2)
            ->assertJsonPath('max_devices', 2);

        // Cek GET /api/v1/licenses/status mengembalikan daftar activations + is_current_device
        $statusRes = $this->getJson('/api/v1/licenses/status', [
            'Authorization' => "Bearer {$ownerTokenA}",
            'X-Device-Fingerprint' => 'device-A-fp-01',
        ])
            ->assertOk()
            ->assertJsonCount(2, 'activations');

        $activations = collect($statusRes->json('activations'));
        $devA = $activations->firstWhere('device_fingerprint', 'device-A-fp-01');
        $devB = $activations->firstWhere('device_fingerprint', 'device-B-fp-02');
        $this->assertTrue($devA['is_current_device']);
        $this->assertFalse($devB['is_current_device']);

        // 7. Admin & Kasir DITOLAK melepas perangkat -> 403
        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/licenses/devices/{$devB['id']}")
            ->assertForbidden();

        $this->actingAs($this->cashier, 'sanctum')
            ->deleteJson("/api/v1/licenses/devices/{$devB['id']}")
            ->assertForbidden();

        // 6. Owner melepas device-B dari device-A menggunakan Bearer token asli -> 200 OK (kuota turun ke 1/2)
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/v1/licenses/devices/{$devB['id']}", [], [
            'Authorization' => "Bearer {$ownerTokenA}",
            'X-Device-Fingerprint' => 'device-A-fp-01',
        ])
            ->assertOk()
            ->assertJsonPath('license.active_devices', 1)
            ->assertJsonCount(1, 'activations');

        $this->assertDatabaseHas('license_logs', [
            'license_id' => $this->license->id,
            'event' => 'device_unbound_by_owner',
            'device_fingerprint' => 'device-B-fp-02',
        ]);

        // Setelah device-B dilepas:
        // a) Heartbeat Kasir pada device-B ditolak 403 DEVICE_REVOKED
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/licenses/validate', [
                'device_fingerprint' => 'device-B-fp-02',
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_REVOKED')
            ->assertJsonPath('valid', false);

        // b) Kasir mencoba login ulang di device-B ditolak 403 DEVICE_NOT_AUTHORIZED
        $this->postJson('/api/v1/auth/login', [
            'email' => 'kasir@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-B-fp-02',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_NOT_AUTHORIZED');

        // c) Slot kosong -> Owner kini berhasil login & mengikat device-C (2/2)
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-C-fp-03',
            'device_name' => 'HP Baru',
        ])
            ->assertOk()
            ->assertJsonPath('user.license.active_devices', 2);
    }

    public function test_super_admin_is_exempt_and_owner_can_still_login_when_license_expired_and_register_auto_binds(): void
    {
        // 8. Super Admin bebas login tanpa device binding -> 200 OK
        $this->postJson('/api/v1/auth/login', [
            'email' => 'sa@a2pos.id',
            'password' => 'SuperAdmin#2026',
        ])->assertOk();

        // Owner tetap bisa login read-only saat lisensi expired (Graceful Degradation)
        $this->license->update(['status' => 'expired', 'expires_at' => now()->subDay()]);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@opsib.id',
            'password' => 'Password#123',
            'device_fingerprint' => 'device-expired-login',
        ])->assertOk();

        // Register publik dengan device_fingerprint otomatis mengikat perangkat 1/1 & menerbitkan signed_token
        $regRes = $this->postJson('/api/v1/auth/register', [
            'owner_name' => 'Owner Baru',
            'email' => 'baru@tokobaru.id',
            'password' => 'Password#2026',
            'password_confirmation' => 'Password#2026',
            'store_name' => 'Toko Baru AutoBind',
            'business_type' => 'retail',
            'device_fingerprint' => 'fp-register-auto-01',
            'device_name' => 'Chrome di Windows',
        ])
            ->assertCreated()
            ->assertJsonPath('user.license.active_devices', 1)
            ->assertJsonPath('user.license.max_devices', 1);

        $this->assertNotEmpty($regRes->json('license_token'));
        $this->assertDatabaseHas('license_activations', [
            'device_fingerprint' => 'fp-register-auto-01',
            'is_active' => true,
        ]);
    }
}
