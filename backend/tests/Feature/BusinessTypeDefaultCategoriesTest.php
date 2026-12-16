<?php

namespace Tests\Feature;

use App\Domain\Tenant\BusinessCategoryPresetService;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessTypeDefaultCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);
    }

    private function registerWithType(string $businessType, string $email): array
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'owner_name' => 'Owner ' . $businessType,
            'email' => $email,
            'password' => 'Rahasia#2026',
            'password_confirmation' => 'Rahasia#2026',
            'phone' => '081234567890',
            'store_name' => 'Toko ' . $businessType,
            'business_type' => $businessType,
        ])->assertCreated();

        return [
            'tenant_id' => (int) $res->json('user.tenant.id'),
            'token' => (string) $res->json('token'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function categoryNamesForTenant(int $tenantId): array
    {
        return Category::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->pluck('name')
            ->all();
    }

    public function test_register_cafe_restaurant_seeds_cafe_categories(): void
    {
        $reg = $this->registerWithType('cafe_restaurant', 'cafe@preset.id');
        $names = $this->categoryNamesForTenant($reg['tenant_id']);

        $this->assertSame([
            'Makanan',
            'Minuman',
            'Kopi & Teh',
            'Snack & Cemilan',
            'Dessert & Pastry',
            'Paket Combo',
        ], $names);

        $icons = Category::withoutGlobalScopes()
            ->where('tenant_id', $reg['tenant_id'])
            ->pluck('icon', 'name')
            ->all();
        $this->assertSame('utensils', $icons['Makanan']);
        $this->assertSame('cup-soda', $icons['Minuman']);
        $this->assertSame('coffee', $icons['Kopi & Teh']);
        $this->assertSame('cookie', $icons['Snack & Cemilan']);
        $this->assertSame('cake', $icons['Dessert & Pastry']);
        $this->assertSame('tag', $icons['Paket Combo']);
    }

    public function test_register_fashion_seeds_fashion_categories_without_cafe_categories(): void
    {
        $reg = $this->registerWithType('fashion', 'fashion@preset.id');
        $names = $this->categoryNamesForTenant($reg['tenant_id']);

        $this->assertSame([
            'Atasan',
            'Bawahan',
            'Sepatu & Sandal',
            'Tas & Aksesoris',
            'Promo & Diskon',
        ], $names);
        $this->assertNotContains('Kopi & Teh', $names);
    }

    public function test_register_grocery_seeds_grocery_categories(): void
    {
        $reg = $this->registerWithType('grocery', 'grocery@preset.id');
        $names = $this->categoryNamesForTenant($reg['tenant_id']);

        $this->assertSame([
            'Sembako',
            'Minuman Kemasan',
            'Makanan Ringan',
            'Produk Segar',
            'Kebutuhan Rumah Tangga',
            'Perawatan & Kesehatan',
        ], $names);
    }

    public function test_register_service_seeds_service_categories(): void
    {
        $reg = $this->registerWithType('service', 'service@preset.id');
        $names = $this->categoryNamesForTenant($reg['tenant_id']);

        $this->assertSame([
            'Layanan Utama',
            'Perawatan & Maintenance',
            'Paket Layanan',
            'Layanan Tambahan',
            'Produk Pendukung',
        ], $names);
    }

    public function test_register_general_seeds_general_categories(): void
    {
        $reg = $this->registerWithType('general', 'general@preset.id');
        $names = $this->categoryNamesForTenant($reg['tenant_id']);

        $this->assertSame([
            'Produk Utama',
            'Produk Unggulan',
            'Promo & Paket',
            'Lainnya',
        ], $names);
    }

    public function test_seed_default_categories_is_idempotent_and_works_for_super_admin_and_preset_endpoint(): void
    {
        $reg = $this->registerWithType('cafe_restaurant', 'idem@preset.id');
        $tenantId = $reg['tenant_id'];

        $this->assertCount(6, $this->categoryNamesForTenant($tenantId));

        /** @var BusinessCategoryPresetService $service */
        $service = app(BusinessCategoryPresetService::class);
        $secondRun = $service->seedDefaultCategories($tenantId, 'cafe_restaurant');
        $this->assertSame([], $secondRun);
        $this->assertCount(6, $this->categoryNamesForTenant($tenantId));

        // Pastikan cek duplikasi bersifat case-insensitive dan tidak menimpa kategori yang sudah ada
        Category::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', 'Makanan')
            ->update(['name' => 'makanan', 'description' => 'Custom deskripsi']);
        $thirdRun = $service->seedDefaultCategories($tenantId, 'cafe_restaurant');
        $this->assertSame([], $thirdRun);
        $this->assertSame(
            'Custom deskripsi',
            Category::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('name', 'makanan')->value('description')
        );

        // Endpoint applyBusinessPreset dengan seed_categories = true menambah kategori baru tanpa menghapus lama
        $this->withHeader('Authorization', 'Bearer ' . $reg['token'])
            ->postJson('/api/v1/settings/business-preset', [
                'preset' => 'service',
                'seed_categories' => true,
            ])
            ->assertOk()
            ->assertJsonPath('seeded_categories_count', 5);
        $this->assertCount(11, $this->categoryNamesForTenant($tenantId));

        // Super Admin membuat tenant retail baru -> otomatis memiliki 5 kategori fashion/retail
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'sa@preset.id',
            'password' => 'SuperAdmin#2026',
            'is_active' => true,
        ]);
        $superAdmin->roles()->sync([Role::where('name', 'super_admin')->firstOrFail()->id]);

        $saRes = $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/v1/super-admin/tenants', [
                'name' => 'Butik SA',
                'business_type' => 'retail',
                'owner_name' => 'Dewi',
                'owner_email' => 'dewi@butiksa.id',
                'owner_password' => 'Rahasia#2026',
            ])
            ->assertCreated();

        $saTenantId = (int) $saRes->json('data.tenant.id');
        $this->assertCount(5, $this->categoryNamesForTenant($saTenantId));
        $this->assertContains('Atasan', $this->categoryNamesForTenant($saTenantId));
    }
}
