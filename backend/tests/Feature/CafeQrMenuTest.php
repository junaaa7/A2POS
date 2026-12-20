<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CafeQrMenuTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Store $storeA;
    private Branch $branchA1;
    private Branch $branchA2;
    private User $ownerA;
    private User $cashierA;
    private PaymentMethod $cashMethodA;
    private Unit $cupUnitA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenantA = Tenant::create([
            'code' => 'CAFE-QR-A',
            'name' => 'Kopi Senja Cafe',
            'owner_email' => 'owner@kopisenja.test',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $this->storeA = Store::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Kopi Senja',
            'address' => 'Jl. Sudirman No. 12',
            'phone' => '081234567890',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);
        $this->branchA1 = Branch::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'CAB-01',
            'name' => 'Cabang Sudirman',
            'is_main' => true,
        ]);
        $this->branchA2 = Branch::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'CAB-02',
            'name' => 'Cabang Kemang',
            'is_main' => false,
        ]);

        $this->ownerA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA1->id,
            'name' => 'Owner Senja',
            'email' => 'owner@kopisenja.test',
            'password' => 'Password#123',
        ]);
        $this->ownerA->roles()->sync([Role::where('name', 'owner')->firstOrFail()->id]);

        $this->cashierA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA1->id,
            'name' => 'Kasir Senja',
            'email' => 'kasir@kopisenja.test',
            'password' => 'Password#123',
        ]);
        $this->cashierA->roles()->sync([Role::where('name', 'cashier')->firstOrFail()->id]);

        $this->cashMethodA = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
            'sort_order' => 1,
        ]);

        $this->cupUnitA = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Cup',
            'short_name' => 'cup',
        ]);

        // Aktifkan modul cafe_restaurant + pajak PPN 10% eksklusif pada Store A
        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'])
            ->assertOk();

        $this->actingAs($this->ownerA, 'sanctum')
            ->putJson('/api/v1/settings/store', [
                'settings' => [
                    'tax' => [
                        'enabled' => true,
                        'rate_percent' => 10,
                        'inclusive' => false,
                        'label' => 'PPN',
                    ],
                ],
            ])
            ->assertOk();

        // Reset guard auth agar test publik tidak membawa sesi actingAs
        $this->app['auth']->forgetGuards();
    }

    public function test_new_table_automatically_receives_unique_qr_token_and_can_be_fetched(): void
    {
        $res1 = $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/modules/cafe/tables', [
                'code' => 'M-01',
                'name' => 'Meja Bundar',
                'area' => 'Indoor',
                'capacity' => 4,
            ])
            ->assertCreated();

        $res2 = $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/modules/cafe/tables', [
                'code' => 'M-02',
                'name' => 'Meja Teras',
                'area' => 'Outdoor',
                'capacity' => 2,
            ])
            ->assertCreated();

        $token1 = (string) $res1->json('data.qr_token');
        $token2 = (string) $res2->json('data.qr_token');

        $this->assertGreaterThanOrEqual(24, strlen($token1));
        $this->assertGreaterThanOrEqual(24, strlen($token2));
        $this->assertNotSame($token1, $token2);

        $tableId = (int) $res1->json('data.id');
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson("/api/v1/modules/cafe/tables/{$tableId}/qr")
            ->assertOk()
            ->assertJsonPath('data.qr_token', $token1)
            ->assertJsonPath('data.code', 'M-01');
    }

    public function test_public_menu_enforces_strict_tenant_and_branch_isolation_without_auth(): void
    {
        $catA = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Kopi',
            'icon' => 'coffee',
            'is_active' => true,
        ]);

        $latteA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $catA->id,
            'base_unit_id' => $this->cupUnitA->id,
            'type' => 'standard',
            'sku' => 'LATTE-A',
            'name' => 'Kopi Susu Senja',
            'description' => 'Espresso house blend dengan gula aren',
            'cost_price' => 9000,
            'sell_price' => 25000,
            'track_stock' => true,
            'is_active' => true,
        ]);
        $soldOutA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $catA->id,
            'base_unit_id' => $this->cupUnitA->id,
            'type' => 'standard',
            'sku' => 'CAKE-A',
            'name' => 'Croissant Almond',
            'cost_price' => 12000,
            'sell_price' => 28000,
            'track_stock' => true,
            'is_active' => true,
        ]);
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $catA->id,
            'type' => 'standard',
            'sku' => 'INACTIVE-A',
            'name' => 'Menu Nonaktif',
            'cost_price' => 5000,
            'sell_price' => 15000,
            'track_stock' => false,
            'is_active' => false,
        ]);

        // Stok cabang 1: Latte 15, Croissant 0; Stok cabang 2: Croissant 50 (tidak boleh bocor ke cabang 1!)
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'product_id' => $latteA->id,
            'quantity' => 15,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'product_id' => $soldOutA->id,
            'quantity' => 0,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA2->id,
            'product_id' => $soldOutA->id,
            'quantity' => 50,
        ]);

        // Tenant B dengan produk berbeda
        $tenantB = Tenant::create([
            'code' => 'CAFE-QR-B',
            'name' => 'Resto Lain',
            'owner_email' => 'owner@restolain.test',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Resto Lain']);
        $branchB = Branch::create(['tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'code' => 'B-01', 'name' => 'Cabang B', 'is_main' => true]);
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id,
            'type' => 'standard',
            'sku' => 'SECRET-B',
            'name' => 'Menu Rahasia Tenant B',
            'cost_price' => 10000,
            'sell_price' => 50000,
            'track_stock' => false,
            'is_active' => true,
        ]);

        $tableA1 = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'code' => 'M-01',
            'name' => 'Meja 01',
            'area' => 'Indoor',
            'capacity' => 4,
        ]);

        // Request publik TANPA Authorization, bahkan dengan percobaan spoofing tenant_id & branch_id
        $res = $this->getJson("/api/v1/public/menu/{$tableA1->qr_token}?tenant_id={$tenantB->id}&branch_id={$branchB->id}")
            ->assertOk()
            ->assertJsonPath('data.store.name', 'Kopi Senja')
            ->assertJsonPath('data.store.tax.enabled', true)
            ->assertJsonPath('data.store.tax.rate_percent', 10)
            ->assertJsonPath('data.branch.name', 'Cabang Sudirman')
            ->assertJsonPath('data.table.code', 'M-01')
            ->assertJsonPath('data.table.area', 'Indoor')
            ->assertJsonCount(2, 'data.products')
            ->assertJsonCount(1, 'data.categories');

        $products = collect($res->json('data.products'))->keyBy('sku');
        $this->assertArrayHasKey('LATTE-A', $products);
        $this->assertArrayHasKey('CAKE-A', $products);
        $this->assertArrayNotHasKey('SECRET-B', $products);
        $this->assertArrayNotHasKey('INACTIVE-A', $products);

        // Pastikan stok sesuai Branch A1 dan HPP (cost_price) tidak pernah diekspos
        $this->assertTrue($products['LATTE-A']['is_available']);
        $this->assertEquals(15.0, (float) $products['LATTE-A']['available_stock']);
        $this->assertArrayNotHasKey('cost_price', $products['LATTE-A']);
        $this->assertFalse($products['CAKE-A']['is_available']);
        $this->assertEquals(0.0, (float) $products['CAKE-A']['available_stock']);
    }

    public function test_invalid_or_regenerated_qr_token_returns_404(): void
    {
        // Token acak yang tidak terdaftar -> 404
        $this->getJson('/api/v1/public/menu/token-tidak-ada-12345')
            ->assertNotFound()
            ->assertJsonPath('code', 'INVALID_QR_TOKEN');

        $table = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'code' => 'M-05',
            'name' => 'Meja Pojok',
            'area' => 'Outdoor',
            'capacity' => 4,
        ]);
        $oldToken = $table->qr_token;

        // Kasir tidak boleh mereset QR meja (403)
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/tables/{$table->id}/regenerate-qr")
            ->assertForbidden();

        // Owner berhasil regenerasi QR
        $regen = $this->actingAs($this->ownerA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/tables/{$table->id}/regenerate-qr")
            ->assertOk();

        $newToken = (string) $regen->json('data.qr_token');
        $this->assertNotEmpty($newToken);
        $this->assertNotSame($oldToken, $newToken);

        $this->app['auth']->forgetGuards();

        // Token lama langsung tidak berlaku untuk GET menu maupun POST order
        $this->getJson("/api/v1/public/menu/{$oldToken}")
            ->assertNotFound()
            ->assertJsonPath('code', 'INVALID_QR_TOKEN');

        $this->postJson("/api/v1/public/menu/{$oldToken}/orders", [
            'items' => [['product_id' => 1, 'qty' => 1]],
        ])->assertNotFound();

        // Token baru berfungsi normal
        $this->getJson("/api/v1/public/menu/{$newToken}")
            ->assertOk()
            ->assertJsonPath('data.table.code', 'M-05');

        // Jika meja dinonaktifkan -> 404
        $table->update(['is_active' => false]);
        $this->getJson("/api/v1/public/menu/{$newToken}")->assertNotFound();
    }

    private function enableQrisOnStoreA(): void
    {
        Storage::fake('public');
        $this->storeA->update([
            'self_order_qris_enabled' => true,
            'qris_image_path' => 'store-qris/tenant-' . $this->tenantA->id . '/qris-demo.png',
            'qris_merchant_name' => 'KOPI SENJA',
        ]);
        Storage::disk('public')->put($this->storeA->qris_image_path, 'fake-qris-png');
    }

    public function test_public_self_order_requires_qris_recalculates_prices_verifies_into_kds_and_keeps_internal_pos_intact(): void
    {
        $this->enableQrisOnStoreA();

        $latte = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'base_unit_id' => $this->cupUnitA->id,
            'type' => 'standard',
            'sku' => 'LATTE-01',
            'name' => 'Iced Latte',
            'cost_price' => 10000,
            'sell_price' => 25000,
            'track_stock' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'product_id' => $latte->id,
            'quantity' => 20,
        ]);

        $pasta = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'base_unit_id' => $this->cupUnitA->id,
            'type' => 'variant',
            'sku' => 'PASTA',
            'name' => 'Spaghetti Carbonara',
            'cost_price' => 18000,
            'sell_price' => 35000,
            'track_stock' => true,
        ]);
        $pastaLarge = ProductVariant::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'product_id' => $pasta->id,
            'sku' => 'PASTA-L',
            'name' => 'Large',
            'cost_price' => 22000,
            'sell_price' => 45000,
            'is_active' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'product_id' => $pasta->id,
            'product_variant_id' => $pastaLarge->id,
            'quantity' => 10,
        ]);

        $extraShot = ProductModifier::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'product_id' => null,
            'group_name' => 'Topping',
            'name' => 'Extra Shot',
            'price' => 5000,
            'is_active' => true,
        ]);

        $table = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'code' => 'M-10',
            'name' => 'Meja VIP',
            'area' => 'Indoor',
            'capacity' => 6,
            'status' => 'available',
        ]);

        // 0. Upaya mengirim payment_choice = cashier WAJIB ditolak 422
        $this->postJson("/api/v1/public/menu/{$table->qr_token}/orders", [
            'payment_choice' => 'cashier',
            'items' => [['product_id' => $latte->id, 'qty' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_choice']);

        // 1. Pesanan publik (tanpa payment_choice -> default qris_static; mencoba spoofing harga -> WAJIB diabaikan server)
        // Perhitungan server: 2 x (25.000 + 5.000) + 1 x 45.000 = 105.000; PPN 10% = 10.500; Grand Total = 115.500
        $order1 = $this->postJson("/api/v1/public/menu/{$table->qr_token}/orders", [
            'customer_name' => 'Kak Nadia',
            'notes' => 'Sajikan dingin',
            'subtotal' => 1,
            'grand_total' => 1,
            'items' => [
                [
                    'product_id' => $latte->id,
                    'qty' => 2,
                    'modifiers' => [$extraShot->id],
                    'item_notes' => 'Less sugar',
                    'unit_price' => 1,
                    'price' => 1,
                ],
                [
                    'product_id' => $pasta->id,
                    'variant_id' => $pastaLarge->id,
                    'qty' => 1,
                    'item_notes' => 'Extra keju',
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.payment_choice', 'qris_static')
            ->assertJsonPath('data.payment_verification_status', 'waiting_proof')
            ->assertJsonPath('data.kitchen_status', null)
            ->assertJsonPath('data.ticket_number', null)
            ->assertJsonPath('data.customer_name', 'Kak Nadia');

        $this->assertEquals(105000.0, (float) $order1->json('data.order_summary.subtotal'));
        $this->assertEquals(10500.0, (float) $order1->json('data.order_summary.tax_amount'));
        $this->assertEquals(115500.0, (float) $order1->json('data.order_summary.grand_total'));

        $txId = (int) $order1->json('data.transaction_id');
        $publicToken = (string) $order1->json('data.public_order_token');

        // Nama pemesan TIDAK masuk ke tabel customers & pesanan BELUM masuk KDS
        $this->assertSame(0, Customer::withoutGlobalScopes()->count());
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 2. Pelanggan unggah bukti QRIS -> kasir konfirmasi lunas -> masuk KDS, meja occupied, stok berkurang
        $this->app['auth']->forgetGuards();
        $this->post("/api/v1/public/orders/{$publicToken}/payment-proof", [
            'proof_image' => UploadedFile::fake()->image('bukti-nadia.jpg', 400, 600),
            'sender_name' => 'Nadia BCA',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'pending_verification');

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 150000])
            ->assertCreated();

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/verify-payment")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_verification_status', 'verified')
            ->assertJsonPath('data.kitchen_status', 'queued');

        $kdsRes = $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame('Kak Nadia', $kdsRes->json('data.0.customer_name'));
        $this->assertCount(2, $kdsRes->json('data.0.items_snapshot'));

        $table->refresh();
        $this->assertSame('occupied', $table->status);
        $this->assertEquals(18.0, (float) Stock::withoutGlobalScopes()->where('branch_id', $this->branchA1->id)->where('product_id', $latte->id)->value('quantity'));
        $this->assertEquals(9.0, (float) Stock::withoutGlobalScopes()->where('branch_id', $this->branchA1->id)->where('product_id', $pasta->id)->where('product_variant_id', $pastaLarge->id)->value('quantity'));

        // 3. Alur operasional internal kasir (buka pesanan meja / hold & resume di POS) tetap bekerja normal
        $internalHold = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'order_type' => 'dine_in',
                'dining_table_id' => $table->id,
                'customer_name' => 'Tamu Kasir Manual',
                'items' => [
                    ['product_id' => $latte->id, 'quantity' => 1],
                ],
            ])
            ->assertCreated();
        $internalTxId = (int) $internalHold->json('data.id');

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/transactions/{$internalTxId}/resume", [
                'payments' => [
                    ['payment_method_id' => $this->cashMethodA->id, 'amount' => 30000],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
    }

    public function test_public_order_rejects_out_of_stock_and_cross_tenant_products(): void
    {
        $this->enableQrisOnStoreA();

        $soldOut = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'type' => 'standard',
            'sku' => 'HABIS-01',
            'name' => 'Brownies Lumer',
            'cost_price' => 10000,
            'sell_price' => 20000,
            'track_stock' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'product_id' => $soldOut->id,
            'quantity' => 0,
        ]);

        $tenantB = Tenant::create([
            'code' => 'CAFE-QR-X',
            'name' => 'Tenant X',
            'owner_email' => 'owner@tenantx.test',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $prodB = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id,
            'type' => 'standard',
            'sku' => 'X-01',
            'name' => 'Produk Tenant Lain',
            'cost_price' => 5000,
            'sell_price' => 15000,
            'track_stock' => false,
        ]);

        $table = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA1->id,
            'code' => 'M-09',
            'name' => 'Meja 09',
            'area' => 'Indoor',
        ]);

        // Stok habis -> 422
        $this->postJson("/api/v1/public/menu/{$table->qr_token}/orders", [
            'items' => [['product_id' => $soldOut->id, 'qty' => 1]],
        ])->assertStatus(422);

        // Produk milik tenant lain -> 422
        $this->postJson("/api/v1/public/menu/{$table->qr_token}/orders", [
            'items' => [['product_id' => $prodB->id, 'qty' => 1]],
        ])->assertStatus(422);

        $this->assertSame(0, Transaction::withoutGlobalScopes()->count());
        $this->assertSame(0, KitchenTicket::withoutGlobalScopes()->count());
    }
}
