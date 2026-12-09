<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);
    }

    public function test_public_register_creates_tenant_store_branch_owner_trial_license_and_preset(): void
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'owner_name' => 'Rina Kartika',
            'email' => 'rina@kopisenja.id',
            'password' => 'Rahasia#2026',
            'password_confirmation' => 'Rahasia#2026',
            'phone' => '081234567899',
            'store_name' => 'Kopi Senja Nusantara',
            'business_type' => 'cafe_restaurant',
            'address' => 'Jl. Braga No. 88, Bandung',
        ]);

        $res->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'roles', 'tenant', 'store', 'branch', 'settings', 'license']])
            ->assertJsonPath('user.email', 'rina@kopisenja.id')
            ->assertJsonPath('user.store.name', 'Kopi Senja Nusantara')
            ->assertJsonPath('user.settings.modules.cafe_restaurant', true)
            ->assertJsonPath('user.settings.modules.retail_fashion', false)
            ->assertJsonPath('user.license.type', 'trial')
            ->assertJsonPath('user.license.status', 'active');

        $tenantId = $res->json('user.tenant.id');
        $this->assertEquals(4, PaymentMethod::withoutGlobalScopes()->where('tenant_id', $tenantId)->count());

        // Token yang diterima langsung dapat dipakai untuk mengakses endpoint terproteksi
        $token = $res->json('token');
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ])->assertOk()->assertJsonPath('user.email', 'rina@kopisenja.id');

        // Registrasi ulang dengan email sama harus ditolak 422
        $this->postJson('/api/v1/auth/register', [
            'owner_name' => 'Duplikat',
            'email' => 'rina@kopisenja.id',
            'password' => 'Rahasia#2026',
            'password_confirmation' => 'Rahasia#2026',
            'store_name' => 'Toko Lain',
            'business_type' => 'retail',
        ])->assertStatus(422);
    }
}
