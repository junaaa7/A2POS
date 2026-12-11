<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class QuickPinLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
    }

    private function createTenantSetup(string $code, string $ownerEmail): array
    {
        $tenant = Tenant::create([
            'code' => $code,
            'name' => "Tenant {$code}",
            'owner_email' => $ownerEmail,
            'business_type' => 'retail',
            'status' => 'active',
        ]);

        $store = Store::create([
            'tenant_id' => $tenant->id,
            'name' => "Store {$code}",
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);

        $branch = Branch::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'code' => 'MAIN',
            'name' => "Cabang Utama {$code}",
            'is_main' => true,
        ]);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => "Owner {$code}",
            'email' => $ownerEmail,
            'password' => 'Password#123',
            'pin_hash' => Hash::make('123456'),
            'is_active' => true,
        ]);
        $owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $admin = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => "Admin {$code}",
            'email' => "admin.{$code}@test.id",
            'password' => 'Admin#123',
            'pin_hash' => Hash::make('246810'),
            'is_active' => true,
        ]);
        $admin->roles()->sync([Role::where('name', 'admin')->first()->id]);

        $cashier = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => "Kasir {$code}",
            'email' => "kasir.{$code}@test.id",
            'password' => 'Kasir#123',
            'pin_hash' => Hash::make('654321'),
            'is_active' => true,
        ]);
        $cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        return [$tenant, $store, $branch, $owner, $cashier, $admin];
    }

    public function test_branch_staff_roster_only_returns_admin_and_cashier_excluding_owner_and_sensitive_fields(): void
    {
        [$tenantA, $storeA, $branchA, $ownerA, $cashierA, $adminA] = $this->createTenantSetup('T-PIN-A', 'ownerA@test.id');
        [, , , $ownerB, $cashierB, $adminB] = $this->createTenantSetup('T-PIN-B', 'ownerB@test.id');

        // Staf nonaktif & staf tanpa PIN pada Tenant A
        $inactiveStaff = User::create([
            'tenant_id' => $tenantA->id,
            'store_id' => $storeA->id,
            'branch_id' => $branchA->id,
            'name' => 'Kasir Nonaktif',
            'email' => 'inactive@test.id',
            'password' => 'Kasir#123',
            'pin_hash' => Hash::make('111111'),
            'is_active' => false,
        ]);
        $inactiveStaff->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $noPinStaff = User::create([
            'tenant_id' => $tenantA->id,
            'store_id' => $storeA->id,
            'branch_id' => $branchA->id,
            'name' => 'Kasir Tanpa PIN',
            'email' => 'nopin@test.id',
            'password' => 'Kasir#123',
            'pin_hash' => null,
            'is_active' => true,
        ]);
        $noPinStaff->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $tokenA = $ownerA->createToken('test')->plainTextToken;

        $res = $this->withToken($tokenA)->getJson('/api/v1/auth/branch-staff');
        $res->assertOk()
            ->assertJsonPath('terminal.tenant_code', 'T-PIN-A')
            ->assertJsonPath('terminal.store_name', 'Store T-PIN-A')
            ->assertJsonPath('terminal.branch_id', $branchA->id);

        $roster = collect($res->json('data'));
        $ids = $roster->pluck('id')->all();

        // HANYA admin & cashier aktif tenant A yang tampil; owner tidak boleh muncul
        $this->assertContains($adminA->id, $ids);
        $this->assertContains($cashierA->id, $ids);
        $this->assertContains($noPinStaff->id, $ids);
        $this->assertNotContains($ownerA->id, $ids);
        $this->assertNotContains($inactiveStaff->id, $ids);
        $this->assertNotContains($ownerB->id, $ids);
        $this->assertNotContains($adminB->id, $ids);
        $this->assertNotContains($cashierB->id, $ids);

        // Pastikan has_pin akurat dan TIDAK ada field sensitif (email, password, pin_hash)
        $cashierItem = $roster->firstWhere('id', $cashierA->id);
        $adminItem = $roster->firstWhere('id', $adminA->id);
        $noPinItem = $roster->firstWhere('id', $noPinStaff->id);

        $this->assertTrue($cashierItem['has_pin']);
        $this->assertTrue($adminItem['has_pin']);
        $this->assertFalse($noPinItem['has_pin']);

        foreach ($roster as $item) {
            $this->assertArrayNotHasKey('email', $item);
            $this->assertArrayNotHasKey('password', $item);
            $this->assertArrayNotHasKey('pin_hash', $item);
            $this->assertArrayHasKey('has_pin', $item);
            $this->assertArrayHasKey('roles', $item);
            $this->assertNotContains('owner', $item['roles']);
            $this->assertNotContains('super_admin', $item['roles']);
        }
    }

    public function test_valid_pin_login_works_for_cashier_and_admin_and_logs_audit(): void
    {
        [$tenant, , $branch, , $cashier, $admin] = $this->createTenantSetup('T-PIN-OK', 'ownerok@test.id');

        // 1. Kasir berhasil PIN login & akses POS
        $res = $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $cashier->id,
            'pin' => '654321',
            'branch_id' => $branch->id,
            'device_name' => 'Kasir-Tablet-01',
        ]);

        $res->assertOk()
            ->assertJsonStructure([
                'token',
                'user' => ['id', 'name', 'email', 'has_pin', 'roles', 'permissions', 'tenant', 'store', 'branch', 'settings', 'license'],
            ])
            ->assertJsonPath('user.id', $cashier->id)
            ->assertJsonPath('user.has_pin', true);

        $token = $res->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $cashier->id);

        $this->withToken($token)->getJson('/api/v1/pos/catalog')
            ->assertOk();

        // 2. Admin juga berhasil PIN login
        $adminRes = $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $admin->id,
            'pin' => '246810',
            'branch_id' => $branch->id,
            'device_name' => 'Admin-Tablet-01',
        ]);
        $adminRes->assertOk()->assertJsonPath('user.id', $admin->id);

        // Tercatat di audit_logs untuk keduanya
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'actor_id' => $cashier->id,
            'action' => 'auth.pin_login_success',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'actor_id' => $admin->id,
            'action' => 'auth.pin_login_success',
        ]);
    }

    public function test_owner_is_rejected_from_pin_login_with_403_while_supervisor_verify_pin_still_works(): void
    {
        [$tenant, , $branch, $owner] = $this->createTenantSetup('T-PIN-OWN', 'ownerblock@test.id');

        // Owner mencoba Quick PIN Login meskipun PIN benar (123456) -> WAJIB ditolak 403
        $res = $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $owner->id,
            'pin' => '123456',
            'branch_id' => $branch->id,
        ]);

        $res->assertStatus(403)
            ->assertJsonPath('code', 'PIN_LOGIN_ROLE_FORBIDDEN');

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'actor_id' => $owner->id,
            'action' => 'auth.pin_login_rejected_role',
        ]);

        // PIN Supervisor milik Owner TETAP berfungsi penuh di /auth/verify-pin (untuk void & retur)
        $ownerToken = $owner->createToken('owner-session')->plainTextToken;
        $this->withToken($ownerToken)->postJson('/api/v1/auth/verify-pin', [
            'pin' => '123456',
        ])->assertOk()->assertJsonPath('verified', true);
    }

    public function test_brute_force_lockout_blocks_sixth_attempt_with_429_even_with_correct_pin(): void
    {
        [$tenant, , $branch, , $cashier] = $this->createTenantSetup('T-PIN-BF', 'ownerbf@test.id');

        // 5 kali salah PIN berturut-turut
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/pin-login', [
                'tenant_code' => $tenant->code,
                'user_id' => $cashier->id,
                'pin' => '000000',
                'branch_id' => $branch->id,
            ])->assertStatus(422);
        }

        $this->assertEquals(
            5,
            AuditLog::where('tenant_id', $tenant->id)
                ->where('actor_id', $cashier->id)
                ->where('action', 'auth.pin_login_failed')
                ->count()
        );

        // Percobaan ke-6 bahkan dengan PIN BENAR harus ditolak HTTP 429 PIN_LOCKED
        $lockedRes = $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $cashier->id,
            'pin' => '654321',
            'branch_id' => $branch->id,
        ]);

        $lockedRes->assertStatus(429)
            ->assertJsonPath('code', 'PIN_LOCKED');
    }

    public function test_cross_tenant_pin_login_attack_is_rejected(): void
    {
        [$tenantA] = $this->createTenantSetup('T-PIN-XA', 'ownerxa@test.id');
        [, , , , $cashierB] = $this->createTenantSetup('T-PIN-XB', 'ownerxb@test.id');

        $res = $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenantA->code,
            'user_id' => $cashierB->id,
            'pin' => '654321',
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['user_id']);
    }

    public function test_inactive_or_no_pin_user_cannot_login_with_pin(): void
    {
        [$tenant, $store, $branch] = $this->createTenantSetup('T-PIN-INV', 'ownerinv@test.id');

        $inactive = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => 'Nonaktif',
            'email' => 'nonaktif2@test.id',
            'password' => 'Kasir#123',
            'pin_hash' => Hash::make('222222'),
            'is_active' => false,
        ]);
        $inactive->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $noPin = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => 'Tanpa PIN',
            'email' => 'tanpapin2@test.id',
            'password' => 'Kasir#123',
            'pin_hash' => null,
            'is_active' => true,
        ]);
        $noPin->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $inactive->id,
            'pin' => '222222',
        ])->assertStatus(422)->assertJsonValidationErrors(['user_id']);

        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $noPin->id,
            'pin' => '222222',
        ])->assertStatus(422)->assertJsonValidationErrors(['pin']);
    }

    public function test_owner_can_set_and_reset_staff_pin_and_staff_can_immediately_login(): void
    {
        [$tenant, $store, $branch, $owner] = $this->createTenantSetup('T-PIN-SET', 'ownerset@test.id');

        $staff = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => 'Rina Kasir Baru',
            'email' => 'rina@test.id',
            'password' => 'Kasir#123',
            'pin_hash' => null,
            'is_active' => true,
        ]);
        $staff->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $ownerToken = $owner->createToken('owner')->plainTextToken;

        // Cek daftar user menampilkan has_pin = false & tidak membocorkan pin_hash
        $listRes = $this->withToken($ownerToken)->getJson('/api/v1/users');
        $listRes->assertOk();
        $staffRow = collect($listRes->json('data'))->firstWhere('id', $staff->id);
        $this->assertFalse($staffRow['has_pin']);
        $this->assertArrayNotHasKey('pin_hash', $staffRow);

        // Owner mengatur PIN staf lewat PUT /api/v1/users/{id}
        $updateRes = $this->withToken($ownerToken)->putJson("/api/v1/users/{$staff->id}", [
            'pin' => '789012',
        ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.has_pin', true);

        // Staf langsung bisa login menggunakan PIN barunya
        $pinRes = $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $staff->id,
            'pin' => '789012',
            'branch_id' => $branch->id,
        ]);
        $pinRes->assertOk()->assertJsonPath('user.id', $staff->id);

        // Staf juga bisa mengubah PIN pribadinya sendiri via /auth/change-pin
        $this->app['auth']->forgetGuards();
        $staffToken = $pinRes->json('token');
        $this->withToken($staffToken)->postJson('/api/v1/auth/change-pin', [
            'current_pin' => '789012',
            'new_pin' => '456789',
        ])->assertOk()->assertJsonPath('has_pin', true);

        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => $tenant->code,
            'user_id' => $staff->id,
            'pin' => '456789',
        ])->assertOk();

        // Owner dapat menghapus PIN staf via clear_pin = true
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->putJson("/api/v1/users/{$staff->id}", [
            'clear_pin' => true,
        ])->assertOk()->assertJsonPath('data.has_pin', false);
    }
}
