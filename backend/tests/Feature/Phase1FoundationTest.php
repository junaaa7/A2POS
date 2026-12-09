<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase1FoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function createTenantWithOwner(string $code, string $email): array
    {
        $tenant = Tenant::create([
            'code' => $code,
            'name' => "Tenant {$code}",
            'owner_email' => $email,
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $store = Store::create(['tenant_id' => $tenant->id, 'name' => "Store {$code}"]);
        $branch = Branch::create([
            'tenant_id' => $tenant->id, 'store_id' => $store->id,
            'code' => 'MAIN', 'name' => 'Pusat', 'is_main' => true,
        ]);
        $owner = User::create([
            'tenant_id' => $tenant->id, 'store_id' => $store->id, 'branch_id' => $branch->id,
            'name' => "Owner {$code}", 'email' => $email, 'password' => 'Password#123',
        ]);
        $owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        return [$tenant, $store, $branch, $owner];
    }

    public function test_user_can_login_and_fetch_profile(): void
    {
        [, , , $owner] = $this->createTenantWithOwner('T01', 'owner1@test.id');

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'owner1@test.id',
            'password' => 'Password#123',
            'device_name' => 'TestDevice',
        ]);

        $login->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'roles', 'permissions', 'tenant', 'settings']]);

        $token = $login->json('token');
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'owner1@test.id');
    }

    public function test_tenant_cannot_access_or_modify_another_tenant_branch_or_user(): void
    {
        [, , $branchA, $ownerA] = $this->createTenantWithOwner('T-A', 'a@test.id');
        [, , $branchB, $ownerB] = $this->createTenantWithOwner('T-B', 'b@test.id');

        // Owner A mencoba mengubah cabang milik Tenant B -> harus ditolak 404 (Global Scope isolation)
        $this->actingAs($ownerA, 'sanctum')
            ->putJson("/api/v1/branches/{$branchB->id}", ['name' => 'Hacked Branch'])
            ->assertNotFound();

        // Owner A mencoba mengubah user milik Tenant B -> harus ditolak 404
        $this->actingAs($ownerA, 'sanctum')
            ->putJson("/api/v1/users/{$ownerB->id}", ['name' => 'Hacked Owner'])
            ->assertNotFound();

        // Daftar cabang Owner A hanya menampilkan miliknya sendiri
        $this->actingAs($ownerA, 'sanctum')
            ->getJson('/api/v1/branches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $branchA->id);
    }

    public function test_cashier_cannot_update_store_settings_or_manage_users(): void
    {
        [$tenant, $store, $branch] = $this->createTenantWithOwner('T-RBAC', 'owner@rbac.id');

        $cashier = User::create([
            'tenant_id' => $tenant->id, 'store_id' => $store->id, 'branch_id' => $branch->id,
            'name' => 'Kasir 1', 'email' => 'kasir@rbac.id', 'password' => 'Password#123',
        ]);
        $cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->actingAs($cashier, 'sanctum')
            ->putJson('/api/v1/settings/store', ['store' => ['name' => 'Changed']])
            ->assertForbidden();

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/users')
            ->assertForbidden();
    }

    public function test_owner_can_update_store_settings_and_universal_modules(): void
    {
        [, , , $owner] = $this->createTenantWithOwner('T-SET', 'owner@set.id');

        $this->actingAs($owner, 'sanctum')
            ->putJson('/api/v1/settings/store', [
                'store' => ['name' => 'Kopi Senja Cafe', 'currency' => 'IDR'],
                'settings' => [
                    'tax' => ['enabled' => true, 'rate_percent' => 10, 'inclusive' => false, 'label' => 'PB1'],
                    'modules' => ['cafe_restaurant' => true, 'retail_fashion' => false],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('store.name', 'Kopi Senja Cafe')
            ->assertJsonPath('settings.modules.cafe_restaurant', true)
            ->assertJsonPath('settings.tax.rate_percent', 10);

        $this->assertDatabaseHas('audit_logs', ['action' => 'store_settings.updated', 'actor_id' => $owner->id]);
    }
}