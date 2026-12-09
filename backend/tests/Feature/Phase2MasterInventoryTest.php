<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase2MasterInventoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Branch $branchMain;
    private Branch $branchSecond;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $tenant = Tenant::create([
            'code' => 'T-P2', 'name' => 'Toko Phase 2', 'owner_email' => 'owner@p2.id',
            'business_type' => 'grocery', 'status' => 'active',
        ]);
        $store = Store::create(['tenant_id' => $tenant->id, 'name' => 'Store P2']);
        $this->branchMain = Branch::create(['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => 'MAIN', 'name' => 'Pusat', 'is_main' => true]);
        $this->branchSecond = Branch::create(['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => 'CAB2', 'name' => 'Cabang 2']);

        $this->owner = User::create([
            'tenant_id' => $tenant->id, 'store_id' => $store->id, 'branch_id' => $this->branchMain->id,
            'name' => 'Owner P2', 'email' => 'owner@p2.id', 'password' => 'Password#123',
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);
    }

    public function test_can_create_variant_multi_unit_and_service_products(): void
    {
        $pcs = Unit::withoutGlobalScopes()->create(['tenant_id' => $this->owner->tenant_id, 'name' => 'Pieces', 'short_name' => 'pcs']);
        $dus = Unit::withoutGlobalScopes()->create(['tenant_id' => $this->owner->tenant_id, 'name' => 'Dus', 'short_name' => 'dus']);

        // 1. Produk multi-satuan + grosir
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'standard', 'sku' => 'IND-01', 'name' => 'Mie Instan',
                'base_unit_id' => $pcs->id, 'cost_price' => 2500, 'sell_price' => 3500,
                'initial_stock' => 40, 'min_stock' => 10,
                'product_units' => [['unit_id' => $dus->id, 'conversion_factor' => 40, 'sell_price' => 125000]],
                'price_tiers' => [['min_qty' => 10, 'unit_price' => 3200]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.product_units.0.conversion_factor', '40.0000')
            ->assertJsonPath('data.stocks.0.quantity', '40.0000');

        // 2. Produk bervariasi
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'variant', 'sku' => 'KAOS-01', 'name' => 'Kaos Polos',
                'cost_price' => 35000, 'sell_price' => 75000,
                'variants' => [
                    ['sku' => 'KAOS-01-M', 'name' => 'Hitam - M', 'sell_price' => 75000, 'initial_stock' => 15],
                    ['sku' => 'KAOS-01-L', 'name' => 'Hitam - L', 'sell_price' => 80000, 'initial_stock' => 10],
                ],
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'data.variants');

        // 3. Produk jasa tanpa stok -> mutasi stok harus ditolak
        $serviceId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'service', 'sku' => 'SRV-01', 'name' => 'Potong Rambut',
                'cost_price' => 0, 'sell_price' => 45000,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/inventory/movements', [
                'action' => 'in', 'product_id' => $serviceId, 'quantity' => 5,
            ])
            ->assertUnprocessable();
    }

    public function test_stock_transfer_and_stock_opname_ledger_integrity(): void
    {
        $productId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'standard', 'sku' => 'BRS-01', 'name' => 'Beras 5kg',
                'cost_price' => 60000, 'sell_price' => 72000, 'initial_stock' => 50,
            ])
            ->assertCreated()
            ->json('data.id');

        // Transfer 20 unit dari Pusat ke Cabang 2
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/inventory/movements', [
                'action' => 'transfer', 'product_id' => $productId,
                'to_branch_id' => $this->branchSecond->id, 'quantity' => 20,
            ])
            ->assertCreated();

        $this->assertEquals(30, (float) Stock::withoutGlobalScopes()->where('branch_id', $this->branchMain->id)->where('product_id', $productId)->value('quantity'));
        $this->assertEquals(20, (float) Stock::withoutGlobalScopes()->where('branch_id', $this->branchSecond->id)->where('product_id', $productId)->value('quantity'));

        // Stock Opname di Pusat: fisik ternyata 28 (selisih -2)
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'finalize' => true,
                'items' => [['product_id' => $productId, 'physical_qty' => 28]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.items.0.difference_qty', '-2.0000');

        $this->assertEquals(28, (float) Stock::withoutGlobalScopes()->where('branch_id', $this->branchMain->id)->where('product_id', $productId)->value('quantity'));
    }

    public function test_purchase_order_confirmation_updates_stock_and_moving_average_cost(): void
    {
        $productId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'standard', 'sku' => 'KOPI-01', 'name' => 'Biji Kopi 1kg',
                'cost_price' => 100000, 'sell_price' => 150000, 'initial_stock' => 10,
            ])->json('data.id');

        $supplierId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/suppliers', ['name' => 'Roastery Jaya'])->json('data.id');

        // Buat PO: beli 10 dus (isi 1) @ Rp 120.000 -> stok jadi 20, HPP moving avg = (10*100k + 10*120k)/20 = 110.000
        $poId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/purchases', [
                'supplier_id' => $supplierId,
                'items' => [['product_id' => $productId, 'quantity' => 10, 'conversion_factor' => 1, 'unit_cost' => 120000]],
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/purchases/{$poId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertDatabaseHas('products', ['id' => $productId, 'cost_price' => '110000.00']);
        $this->assertEquals(20, (float) Stock::withoutGlobalScopes()->where('branch_id', $this->branchMain->id)->where('product_id', $productId)->value('quantity'));
    }
}