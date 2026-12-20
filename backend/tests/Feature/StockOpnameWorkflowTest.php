<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockOpnameWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch1;
    private Branch $branch2;
    private User $owner;
    private User $admin;
    private User $cashier;
    private Category $catFood;
    private Category $catDrink;
    private Unit $unitPcs;
    private Product $productFood;
    private Product $productVariantParent;
    private ProductVariant $variantSmall;
    private ProductVariant $variantLarge;
    private Product $productService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'OPN-T1',
            'name' => 'Toko Opname Utama',
            'owner_email' => 'owner@opname.test',
            'business_type' => 'grocery',
            'status' => 'active',
        ]);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Toko Opname Utama',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);

        $this->branch1 = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'BR-01',
            'name' => 'Cabang Pusat',
            'is_main' => true,
        ]);

        $this->branch2 = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'BR-02',
            'name' => 'Cabang Timur',
            'is_main' => false,
        ]);

        $ownerRole = Role::where('name', 'owner')->firstOrFail()->id;
        $adminRole = Role::where('name', 'admin')->firstOrFail()->id;
        $cashierRole = Role::where('name', 'cashier')->firstOrFail()->id;

        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'name' => 'Owner Opname',
            'email' => 'owner@opname.test',
            'password' => 'Password#123',
        ]);
        $this->owner->roles()->sync([$ownerRole]);

        $this->admin = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'name' => 'Admin Gudang',
            'email' => 'admin@opname.test',
            'password' => 'Password#123',
        ]);
        $this->admin->roles()->sync([$adminRole]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'name' => 'Kasir Satu',
            'email' => 'kasir@opname.test',
            'password' => 'Password#123',
        ]);
        $this->cashier->roles()->sync([$cashierRole]);

        $this->unitPcs = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pieces',
            'short_name' => 'pcs',
        ]);

        $this->catFood = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Makanan',
            'slug' => 'makanan',
            'is_active' => true,
        ]);

        $this->catDrink = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Minuman',
            'slug' => 'minuman',
            'is_active' => true,
        ]);

        // 1. Produk standar (Makanan), HPP 15.000, stok cabang 1 = 20
        $this->productFood = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->catFood->id,
            'base_unit_id' => $this->unitPcs->id,
            'type' => 'standard',
            'sku' => 'FOOD-01',
            'barcode' => '899000111222',
            'name' => 'Roti Bakar Keju',
            'cost_price' => 15000,
            'sell_price' => 25000,
            'track_stock' => true,
            'is_active' => true,
        ]);

        // 2. Produk varian (Minuman), 2 varian dengan HPP berbeda
        $this->productVariantParent = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->catDrink->id,
            'base_unit_id' => $this->unitPcs->id,
            'type' => 'variant',
            'sku' => 'DRK-01',
            'name' => 'Kopi Botol',
            'cost_price' => 20000,
            'sell_price' => 35000,
            'track_stock' => true,
            'is_active' => true,
        ]);

        $this->variantSmall = ProductVariant::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->productVariantParent->id,
            'sku' => 'DRK-01-S',
            'barcode' => '899000333444',
            'name' => '250ml',
            'cost_price' => 25000,
            'sell_price' => 38000,
            'is_active' => true,
        ]);

        $this->variantLarge = ProductVariant::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->productVariantParent->id,
            'sku' => 'DRK-01-L',
            'barcode' => '899000555666',
            'name' => '1 Liter',
            'cost_price' => 40000,
            'sell_price' => 65000,
            'is_active' => true,
        ]);

        // 3. Produk jasa (tidak boleh masuk sesi opname)
        $this->productService = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->catFood->id,
            'base_unit_id' => $this->unitPcs->id,
            'type' => 'service',
            'sku' => 'SRV-01',
            'name' => 'Jasa Bungkus Kado',
            'cost_price' => 0,
            'sell_price' => 10000,
            'track_stock' => false,
            'is_active' => true,
        ]);

        // Seed stok awal di Cabang 1
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch1->id,
            'product_id' => $this->productFood->id,
            'product_variant_id' => null,
            'quantity' => 20,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch1->id,
            'product_id' => $this->productVariantParent->id,
            'product_variant_id' => $this->variantSmall->id,
            'quantity' => 10,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch1->id,
            'product_id' => $this->productVariantParent->id,
            'product_variant_id' => $this->variantLarge->id,
            'quantity' => 8,
        ]);
    }

    public function test_draft_creation_scope_filtering_uniqueness_and_periodic_save_without_stock_mutation(): void
    {
        // Buka shift kasir di cabang 1 untuk memastikan peringatan shift aktif terdeteksi
        CashSession::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'user_id' => $this->cashier->id,
            'session_number' => 'SHF-TEST-001',
            'status' => 'open',
            'opening_cash' => 200000,
            'opened_at' => now(),
        ]);

        // 1. Buat draft baru scope = all (3 item fisik: productFood + 2 varian; service tidak masuk)
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'all',
                'is_blind_count' => false,
                'notes' => 'Opname bulanan Desember',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.total_items', 3)
            ->assertJsonPath('data.counted_items', 0)
            ->assertJsonPath('data.has_open_cash_session', true)
            ->assertJsonCount(3, 'data.items');

        $opnameId = $createRes->json('data.id');
        $items = $createRes->json('data.items');

        // Semua item awal physical_qty HARUS null (belum diisi otomatis)
        foreach ($items as $row) {
            $this->assertNull($row['physical_qty']);
            $this->assertNotEquals($this->productService->id, $row['product_id']);
        }

        // 2. Maksimal 1 draft aktif per cabang -> draft kedua harus ditolak 422 ACTIVE_DRAFT_EXISTS
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'all',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ACTIVE_DRAFT_EXISTS')
            ->assertJsonPath('active_draft_id', $opnameId);

        // 3. Simpan progres berkala (PUT /items) tanpa mengubah stok cabang maupun stock_movements
        $foodRow = collect($items)->firstWhere('product_id', $this->productFood->id);
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'notes' => 'Catatan diperbarui saat hitung',
                'items' => [
                    [
                        'id' => $foodRow['id'],
                        'physical_qty' => 17,
                        'notes' => 'Rusak/Kedaluwarsa',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.counted_items', 1)
            ->assertJsonPath('data.discrepancy_items', 1)
            ->assertJsonPath('data.total_variance_qty', -3)
            ->assertJsonPath('data.total_variance_value', -45000);

        // Pastikan stok sistem & stock_movements TIDAK berubah selama status draft
        $this->assertEquals(
            20.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_id', $this->productFood->id)
                ->value('quantity')
        );
        $this->assertEquals(
            0,
            StockMovement::withoutGlobalScopes()->where('type', 'opname')->count()
        );

        // 4. Cek endpoint list mengembalikan meta active_draft & has_open_cash_session
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/inventory/stock-opnames')
            ->assertOk()
            ->assertJsonPath('meta.has_open_cash_session', true)
            ->assertJsonPath('meta.active_draft.id', $opnameId);

        // 5. Batalkan draft pertama lalu uji pembuatan sesi per kategori (Minuman -> 2 varian saja)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'category',
                'category_id' => $this->catDrink->id,
                'notes' => 'Cycle count kategori minuman',
            ])
            ->assertCreated()
            ->assertJsonPath('data.scope_type', 'category')
            ->assertJsonPath('data.category_id', $this->catDrink->id)
            ->assertJsonPath('data.total_items', 2)
            ->assertJsonCount(2, 'data.items');
    }

    public function test_blind_count_hides_system_stock_and_variance_until_owner_review_and_completion(): void
    {
        // Admin membuat sesi Blind Count
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'all',
                'is_blind_count' => true,
                'notes' => 'Audit mendadak blind count',
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_blind_count', true)
            ->assertJsonPath('data.blind_masked', true)
            ->assertJsonPath('data.discrepancy_items', null)
            ->assertJsonPath('data.total_variance_qty', null)
            ->assertJsonPath('data.total_variance_value', null);

        $opnameId = $createRes->json('data.id');
        $items = $createRes->json('data.items');

        foreach ($items as $row) {
            $this->assertNull($row['system_qty']);
            $this->assertNull($row['difference_qty']);
            $this->assertNull($row['variance_qty']);
            $this->assertNull($row['unit_cost']);
            $this->assertNull($row['variance_value']);
        }

        // Admin mengisi hitungan fisik pada Blind Count (tetap termasking)
        $foodRow = collect($items)->firstWhere('product_id', $this->productFood->id);
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [
                    ['id' => $foodRow['id'], 'physical_qty' => 18],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.blind_masked', true)
            ->assertJsonPath('data.counted_items', 1)
            ->assertJsonPath('data.discrepancy_items', null)
            ->assertJsonPath('data.total_variance_value', null);

        // Admin mengajukan Blind Count tanpa perlu alasan selisih (agar tidak membocorkan item mana yg selisih)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.blind_masked', true)
            ->assertJsonPath('data.total_variance_value', null);

        // Saat pending_approval, Owner melihat angka penuh (tidak termasking) untuk review & keputusan
        $ownerDetail = $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/inventory/stock-opnames/{$opnameId}")
            ->assertOk()
            ->assertJsonPath('data.blind_masked', false)
            ->assertJsonPath('data.discrepancy_items', 1)
            ->assertJsonPath('data.total_variance_qty', -2)
            ->assertJsonPath('data.total_variance_value', -30000);

        $ownerFoodRow = collect($ownerDetail->json('data.items'))->firstWhere('id', $foodRow['id']);
        $this->assertEquals(20.0, (float) $ownerFoodRow['system_qty']);
        $this->assertEquals(-2.0, (float) $ownerFoodRow['difference_qty']);
        $this->assertEquals(-30000.0, (float) $ownerFoodRow['variance_value']);

        // Owner menyetujui Blind Count (dengan menambahkan catatan review)
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve", [
                'item_notes' => [
                    ['id' => $foodRow['id'], 'notes' => 'Susut display'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.blind_masked', false);

        // Setelah completed, Admin juga dapat melihat Berita Acara lengkap tanpa masking
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/inventory/stock-opnames/{$opnameId}")
            ->assertOk()
            ->assertJsonPath('data.blind_masked', false)
            ->assertJsonPath('data.total_variance_value', -30000);
    }

    public function test_rbac_admin_blocked_from_approve_reject_finalize_and_cashier_completely_blocked(): void
    {
        // Admin membuat draft
        $opnameId = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'all',
                'is_blind_count' => false,
            ])
            ->assertCreated()
            ->json('data.id');

        $foodRowId = StockOpname::withoutGlobalScopes()
            ->findOrFail($opnameId)
            ->items()
            ->where('product_id', $this->productFood->id)
            ->value('id');

        // CASHIER ditolak 403 pada seluruh endpoint Stock Opname
        $this->actingAs($this->cashier, 'sanctum')->getJson('/api/v1/inventory/stock-opnames')->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->postJson('/api/v1/inventory/stock-opnames', ['scope_type' => 'all'])->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->getJson("/api/v1/inventory/stock-opnames/{$opnameId}")->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
            'items' => [['id' => $foodRowId, 'physical_qty' => 19]],
        ])->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve")->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/reject", ['rejection_reason' => 'Test'])->assertForbidden();
        $this->actingAs($this->cashier, 'sanctum')->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/cancel")->assertForbidden();

        // Admin menyimpan selisih tanpa alasan -> submit ditolak 422 pada mode non-blind
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [['id' => $foodRowId, 'physical_qty' => 15, 'notes' => '']],
            ])
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertUnprocessable();

        // Lengkapi alasan -> Admin berhasil submit ke pending_approval
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [['id' => $foodRowId, 'physical_qty' => 15, 'notes' => 'Hilang di rak']],
            ])
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_approval');

        // Admin DILARANG approve, reject, finalize, maupun cancel sesi pending_approval (403)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve")
            ->assertForbidden();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/reject", [
                'rejection_reason' => 'Mencoba tolak sendiri',
            ])
            ->assertForbidden();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/finalize")
            ->assertForbidden();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/cancel")
            ->assertForbidden();

        // Stok cabang masih 20 (tidak berubah)
        $this->assertEquals(
            20.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_id', $this->productFood->id)
                ->value('quantity')
        );
    }

    public function test_owner_reject_resubmit_and_approve_updates_stocks_and_records_hpp_movements(): void
    {
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'all',
                'is_blind_count' => false,
                'notes' => 'Opname akhir pekan',
            ])
            ->assertCreated();

        $opnameId = $createRes->json('data.id');
        $items = collect($createRes->json('data.items'));
        $foodRow = $items->firstWhere('product_id', $this->productFood->id);
        $varSmallRow = $items->firstWhere('product_variant_id', $this->variantSmall->id);
        // variantLarge sengaja tidak dihitung (physical_qty tetap null)

        // Admin input hitungan awal & submit
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [
                    ['id' => $foodRow['id'], 'physical_qty' => 17, 'notes' => 'Rusak'],
                    ['id' => $varSmallRow['id'], 'physical_qty' => 12, 'notes' => 'Salah Input'],
                ],
            ])
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_approval');

        // Owner menolak dan meminta hitung ulang
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/reject", [
                'rejection_reason' => 'Mohon cek ulang stok Roti Bakar di etalase depan',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.rejection_reason', 'Mohon cek ulang stok Roti Bakar di etalase depan');

        // Admin memperbaiki hitungan Roti Bakar menjadi 18 (-2 x 15.000 = -30.000) + Kopi 250ml 12 (+2 x 25.000 = +50.000)
        // Total nilai selisih HPP = +20.000
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [
                    ['id' => $foodRow['id'], 'physical_qty' => 18, 'notes' => '2 pcs kedaluwarsa'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.total_variance_value', 20000);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.rejection_reason', null);

        // Owner menyetujui & menerapkan stok
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.approved_by', $this->owner->id)
            ->assertJsonPath('data.counted_items', 2)
            ->assertJsonPath('data.discrepancy_items', 2)
            ->assertJsonPath('data.total_variance_qty', 0)
            ->assertJsonPath('data.total_variance_value', 20000);

        // Verifikasi stok cabang aktual
        $this->assertEquals(
            18.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_id', $this->productFood->id)
                ->value('quantity')
        );
        $this->assertEquals(
            12.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_variant_id', $this->variantSmall->id)
                ->value('quantity')
        );
        // Item yang tidak dihitung (variantLarge) TIDAK BOLEH berubah (tetap 8)
        $this->assertEquals(
            8.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_variant_id', $this->variantLarge->id)
                ->value('quantity')
        );

        // Verifikasi stock_movements tercatat akurat dengan HPP unit_cost
        $movements = StockMovement::withoutGlobalScopes()
            ->where('type', 'opname')
            ->where('reference_id', $opnameId)
            ->get();

        $this->assertCount(2, $movements);

        $foodMove = $movements->firstWhere('product_id', $this->productFood->id);
        $this->assertEquals(-2.0, (float) $foodMove->change_qty);
        $this->assertEquals(15000.0, (float) $foodMove->unit_cost);
        $this->assertEquals(18.0, (float) $foodMove->after_qty);

        $varMove = $movements->firstWhere('product_variant_id', $this->variantSmall->id);
        $this->assertEquals(2.0, (float) $varMove->change_qty);
        $this->assertEquals(25000.0, (float) $varMove->unit_cost);
        $this->assertEquals(12.0, (float) $varMove->after_qty);
    }

    public function test_owner_can_approve_directly_from_draft_and_completed_is_permanently_locked(): void
    {
        $createRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', [
                'scope_type' => 'all',
                'is_blind_count' => false,
            ])
            ->assertCreated();

        $opnameId = $createRes->json('data.id');
        $foodRow = collect($createRes->json('data.items'))->firstWhere('product_id', $this->productFood->id);

        $this->actingAs($this->owner, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [
                    ['id' => $foodRow['id'], 'physical_qty' => 21, 'notes' => 'Bonus supplier belum tercatat'],
                ],
            ])
            ->assertOk();

        // Owner finalisasi langsung dari draft
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_variance_value', 15000);

        $this->assertEquals(
            21.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_id', $this->productFood->id)
                ->value('quantity')
        );

        // Sesi completed terkunci permanen (semua mutasi harus ditolak 422)
        $this->actingAs($this->owner, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [['id' => $foodRow['id'], 'physical_qty' => 25, 'notes' => 'Ubah paksa']],
            ])
            ->assertUnprocessable();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertUnprocessable();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve")
            ->assertUnprocessable();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/reject", ['rejection_reason' => 'Batal'])
            ->assertUnprocessable();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/cancel")
            ->assertUnprocessable();
    }

    public function test_pending_approval_can_be_cancelled_by_owner_without_mutating_stock(): void
    {
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', ['scope_type' => 'all'])
            ->assertCreated();

        $opnameId = $createRes->json('data.id');
        $foodRow = collect($createRes->json('data.items'))->firstWhere('product_id', $this->productFood->id);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/inventory/stock-opnames/{$opnameId}/items", [
                'items' => [['id' => $foodRow['id'], 'physical_qty' => 10, 'notes' => 'Selisih besar']],
            ])
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/submit")
            ->assertOk();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_by', $this->owner->id);

        $this->assertEquals(
            20.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branch1->id)
                ->where('product_id', $this->productFood->id)
                ->value('quantity')
        );
        $this->assertEquals(0, StockMovement::withoutGlobalScopes()->where('type', 'opname')->count());
    }

    public function test_multi_tenant_and_multi_branch_isolation(): void
    {
        // Buat opname di Tenant 1, Cabang 1
        $opnameId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/inventory/stock-opnames', ['scope_type' => 'all'])
            ->assertCreated()
            ->json('data.id');

        // 1. Multi-branch isolation: Owner Tenant 1 mengakses dari Cabang 2 -> 404
        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Branch-ID', (string) $this->branch2->id)
            ->getJson("/api/v1/inventory/stock-opnames/{$opnameId}")
            ->assertNotFound();

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Branch-ID', (string) $this->branch2->id)
            ->getJson('/api/v1/inventory/stock-opnames')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.active_draft', null);

        // 2. Multi-tenant isolation: Owner Tenant 2 tidak bisa melihat/mengakses opname Tenant 1 -> 404
        $tenantB = Tenant::create([
            'code' => 'OPN-T2',
            'name' => 'Toko Tetangga',
            'owner_email' => 'owner@tetangga.test',
            'business_type' => 'grocery',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Toko Tetangga']);
        $branchB = Branch::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'code' => 'B-MAIN',
            'name' => 'Cabang B',
            'is_main' => true,
        ]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'branch_id' => $branchB->id,
            'name' => 'Owner B',
            'email' => 'owner@tetangga.test',
            'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->firstOrFail()->id]);

        $this->actingAs($ownerB, 'sanctum')
            ->getJson("/api/v1/inventory/stock-opnames/{$opnameId}")
            ->assertNotFound();

        $this->actingAs($ownerB, 'sanctum')
            ->postJson("/api/v1/inventory/stock-opnames/{$opnameId}/approve")
            ->assertNotFound();
    }
}
