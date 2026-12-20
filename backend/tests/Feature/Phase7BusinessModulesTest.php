<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\ProductPriceTier;
use App\Models\ProductUnit;
use App\Models\Role;
use App\Models\ServiceAssignment;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase7BusinessModulesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private User $staff;
    private PaymentMethod $cashMethod;
    private Unit $pcs;
    private Unit $dus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'T-P7',
            'name' => 'Toko Phase 7',
            'owner_email' => 'owner@p7.id',
            'business_type' => 'general',
            'status' => 'active',
        ]);
        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Store P7',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);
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
            'name' => 'Owner P7',
            'email' => 'owner@p7.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('123456'),
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->staff = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Teknisi Budi',
            'email' => 'budi@p7.id',
            'password' => 'Password#123',
        ]);
        $this->staff->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->cashMethod = PaymentMethod::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->pcs = Unit::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Piece',
            'short_name' => 'pcs',
        ]);
        $this->dus = Unit::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Dus',
            'short_name' => 'dus',
        ]);

        CashSession::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id,
            'session_number' => 'SHF-P7-0001',
            'status' => 'open',
            'opening_cash' => 250000,
            'expected_cash' => 250000,
            'opened_at' => now(),
        ]);
    }

    private function authHeaders(?User $user = null, ?int $branchId = null): array
    {
        $u = $user ?? $this->owner;
        $token = $u->createToken('test-p7')->plainTextToken;

        return [
            'Authorization' => 'Bearer ' . $token,
            'X-Branch-ID' => (string) ($branchId ?? $u->branch_id),
            'Accept' => 'application/json',
        ];
    }

    public function test_module_guard_blocks_disabled_modules_and_opens_after_preset(): void
    {
        $headers = $this->authHeaders();

        $shirt = Product::create([
            'tenant_id' => $this->tenant->id,
            'type' => 'standard',
            'sku' => 'KAOS-01',
            'name' => 'Kaos Polos',
            'cost_price' => 40000,
            'sell_price' => 75000,
            'track_stock' => true,
        ]);

        // Default semua modul nonaktif -> ditolak 403 MODULE_DISABLED
        $this->getJson('/api/v1/modules/cafe/tables', $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'MODULE_DISABLED')
            ->assertJsonPath('module', 'cafe_restaurant');

        $this->postJson("/api/v1/modules/fashion/products/{$shirt->id}/variant-matrix", [
            'sizes' => ['S', 'M'],
            'colors' => ['Hitam'],
        ], $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'MODULE_DISABLED')
            ->assertJsonPath('module', 'retail_fashion');

        $this->getJson('/api/v1/modules/service/assignments', $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'MODULE_DISABLED')
            ->assertJsonPath('module', 'service_business');

        // Aktifkan preset cafe_restaurant
        $this->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'], $headers)
            ->assertOk()
            ->assertJsonPath('settings.modules.cafe_restaurant', true)
            ->assertJsonPath('settings.modules.retail_fashion', false);

        // Cafe terbuka, Fashion masih terkunci
        $this->getJson('/api/v1/modules/cafe/tables', $headers)->assertOk();
        $this->postJson("/api/v1/modules/fashion/products/{$shirt->id}/variant-matrix", [
            'sizes' => ['S'],
        ], $headers)->assertStatus(403);
    }

    public function test_fashion_variant_matrix_generates_cartesian_variants_without_duplicates(): void
    {
        $headers = $this->authHeaders();
        $this->postJson('/api/v1/settings/business-preset', ['preset' => 'fashion'], $headers)->assertOk();

        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'TSHIRT',
            'name' => 'T-Shirt Cotton Combed',
            'cost_price' => 50000,
            'sell_price' => 95000,
            'track_stock' => true,
        ]);

        // 3 ukuran x 2 warna = 6 varian unik + stok awal 10 per varian
        $res = $this->postJson("/api/v1/modules/fashion/products/{$product->id}/variant-matrix", [
            'sizes' => ['S', 'M', 'L'],
            'colors' => ['Hitam', 'Putih'],
            'default_cost' => 50000,
            'default_sell' => 95000,
            'default_min_stock' => 2,
            'initial_stock' => 10,
        ], $headers)->assertCreated();

        $res->assertJsonPath('created_count', 6)
            ->assertJsonPath('skipped_count', 0);

        $product->refresh();
        $this->assertEquals('variant', $product->type);
        $this->assertEquals(6, $product->variants()->count());

        $firstVariant = $product->variants()->where('name', 'Hitam - S')->first();
        $this->assertNotNull($firstVariant);
        $this->assertEquals(['color' => 'Hitam', 'size' => 'S'], $firstVariant->attributes);
        $this->assertEquals(
            10.0,
            (float) Stock::where('branch_id', $this->branch->id)
                ->where('product_id', $product->id)
                ->where('product_variant_id', $firstVariant->id)
                ->value('quantity')
        );

        // Panggil ulang dengan kombinasi sama -> tidak boleh duplikat (0 created, 6 skipped)
        $res2 = $this->postJson("/api/v1/modules/fashion/products/{$product->id}/variant-matrix", [
            'sizes' => ['S', 'M', 'L'],
            'colors' => ['Hitam', 'Putih'],
            'default_cost' => 50000,
            'default_sell' => 95000,
        ], $headers)->assertCreated();

        $res2->assertJsonPath('created_count', 0)
            ->assertJsonPath('skipped_count', 6);
        $this->assertEquals(6, $product->variants()->count());
    }

    public function test_cafe_module_tables_modifiers_hold_kot_status_flow_and_resume(): void
    {
        $headers = $this->authHeaders();
        $this->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'], $headers)->assertOk();

        $latte = Product::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'LATTE-01',
            'name' => 'Iced Cafe Latte',
            'cost_price' => 12000,
            'sell_price' => 25000,
            'track_stock' => true,
        ]);
        Stock::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $latte->id,
            'quantity' => 50,
        ]);

        // Buat meja M-01 & modifier Extra Shot (+5.000)
        $tableRes = $this->postJson('/api/v1/modules/cafe/tables', [
            'code' => 'M-01',
            'name' => 'Meja 01',
            'area' => 'Indoor',
            'capacity' => 4,
        ], $headers)->assertCreated();
        $tableId = $tableRes->json('data.id');

        $modRes = $this->postJson('/api/v1/modules/cafe/modifiers', [
            'product_id' => null,
            'group_name' => 'Topping',
            'name' => 'Extra Shot',
            'price' => 5000,
        ], $headers)->assertCreated();
        $modId = $modRes->json('data.id');

        // Katalog POS menyertakan dining_tables & modifiers saat modul aktif
        $this->getJson('/api/v1/pos/catalog', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'dining_tables')
            ->assertJsonCount(1, 'modifiers');

        // Hold (open bill) dine_in pada M-01: 2 x (25.000 + 5.000) = 60.000
        $holdRes = $this->postJson('/api/v1/transactions', [
            'status' => 'held',
            'order_type' => 'dine_in',
            'dining_table_id' => $tableId,
            'items' => [
                [
                    'product_id' => $latte->id,
                    'quantity' => 2,
                    'modifiers' => [$modId],
                    'notes' => 'Less Ice',
                ],
            ],
        ], $headers)->assertCreated();

        $txId = $holdRes->json('data.id');
        $this->assertEquals(60000.0, (float) $holdRes->json('data.grand_total'));
        $this->assertEquals(5000.0, (float) $holdRes->json('data.items.0.modifiers_total'));

        // Meja otomatis occupied & Kitchen Ticket queued terbuat
        $table = DiningTable::find($tableId);
        $this->assertEquals('occupied', $table->status);
        $this->assertEquals($txId, $table->active_transaction_id);

        $ticket = KitchenTicket::where('transaction_id', $txId)->first();
        $this->assertNotNull($ticket);
        $this->assertEquals('queued', $ticket->status);

        // Transisi KOT: queued -> preparing -> ready -> served
        $this->patchJson("/api/v1/modules/cafe/kitchen-tickets/{$ticket->id}/status", ['status' => 'preparing'], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'preparing');
        $this->patchJson("/api/v1/modules/cafe/kitchen-tickets/{$ticket->id}/status", ['status' => 'ready'], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');
        $servedRes = $this->patchJson("/api/v1/modules/cafe/kitchen-tickets/{$ticket->id}/status", ['status' => 'served'], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'served');
        $this->assertNotNull($servedRes->json('data.served_at'));

        // Resume & bayar transaksi -> meja kembali available, tidak ada duplikasi KOT
        $resumeRes = $this->postJson("/api/v1/transactions/{$txId}/resume", [
            'payments' => [
                ['payment_method_id' => $this->cashMethod->id, 'amount' => 60000],
            ],
        ], $headers)->assertOk();

        $this->assertEquals('completed', $resumeRes->json('data.status'));
        $this->assertEquals(60000.0, (float) $resumeRes->json('data.grand_total'));

        $table->refresh();
        $this->assertEquals('available', $table->status);
        $this->assertNull($table->active_transaction_id);
        $this->assertEquals(1, KitchenTicket::where('transaction_id', $txId)->count());
    }

    public function test_grocery_multi_unit_and_wholesale_price_tiers_checkout(): void
    {
        $headers = $this->authHeaders();
        $this->postJson('/api/v1/settings/business-preset', ['preset' => 'grocery'], $headers)->assertOk();

        $mie = Product::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'MIE-01',
            'name' => 'Mie Instan Goreng',
            'cost_price' => 2800,
            'sell_price' => 4000,
            'track_stock' => true,
        ]);
        ProductPriceTier::create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $mie->id,
            'min_qty' => 10,
            'unit_price' => 3500,
        ]);
        ProductUnit::create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $mie->id,
            'unit_id' => $this->dus->id,
            'conversion_factor' => 24,
            'sell_price' => 80000,
            'barcode' => '899000111222',
        ]);
        Stock::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $mie->id,
            'quantity' => 100,
        ]);

        // 1. Beli 12 pcs -> harga grosir otomatis 3.500 (subtotal 42.000)
        $res1 = $this->postJson('/api/v1/transactions', [
            'items' => [
                ['product_id' => $mie->id, 'unit_id' => $this->pcs->id, 'quantity' => 12],
            ],
            'payments' => [
                ['payment_method_id' => $this->cashMethod->id, 'amount' => 50000],
            ],
        ], $headers)->assertCreated();

        $this->assertEquals(3500.0, (float) $res1->json('data.items.0.unit_price'));
        $this->assertEquals(42000.0, (float) $res1->json('data.grand_total'));

        // 2. Beli 1 Dus (konversi 24 pcs, harga 80.000) -> stok turun dari 88 ke 64
        $res2 = $this->postJson('/api/v1/transactions', [
            'items' => [
                ['product_id' => $mie->id, 'unit_id' => $this->dus->id, 'quantity' => 1],
            ],
            'payments' => [
                ['payment_method_id' => $this->cashMethod->id, 'amount' => 80000],
            ],
        ], $headers)->assertCreated();

        $this->assertEquals(80000.0, (float) $res2->json('data.grand_total'));
        $this->assertEquals(24.0, (float) $res2->json('data.items.0.base_quantity'));

        $remainingStock = (float) Stock::where('branch_id', $this->branch->id)
            ->where('product_id', $mie->id)
            ->value('quantity');
        $this->assertEquals(64.0, $remainingStock);
    }

    public function test_service_business_assignments_lifecycle_customer_history_and_staff_summary(): void
    {
        $headers = $this->authHeaders();
        $this->postJson('/api/v1/settings/business-preset', ['preset' => 'service'], $headers)->assertOk();

        $customer = Customer::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pak Hendra',
            'phone' => '081234567890',
        ]);

        $serviceProduct = Product::create([
            'tenant_id' => $this->tenant->id,
            'type' => 'service',
            'sku' => 'SVC-AC',
            'name' => 'Cuci AC Split 1 PK',
            'cost_price' => 25000,
            'sell_price' => 120000,
            'track_stock' => false,
        ]);

        // Checkout item jasa dengan penugasan staf
        $txRes = $this->postJson('/api/v1/transactions', [
            'order_type' => 'service',
            'customer_id' => $customer->id,
            'items' => [
                [
                    'product_id' => $serviceProduct->id,
                    'quantity' => 1,
                    'assigned_user_id' => $this->staff->id,
                    'notes' => 'Unit ruang tamu',
                ],
            ],
            'payments' => [
                ['payment_method_id' => $this->cashMethod->id, 'amount' => 120000],
            ],
        ], $headers)->assertCreated();

        $txId = $txRes->json('data.id');
        $this->assertEquals(0, Stock::where('product_id', $serviceProduct->id)->count());

        $assignment = ServiceAssignment::where('transaction_id', $txId)->first();
        $this->assertNotNull($assignment);
        $this->assertEquals('pending', $assignment->status);
        $this->assertEquals($this->staff->id, $assignment->assigned_user_id);

        // Update status: pending -> in_progress -> completed
        $inProgress = $this->patchJson("/api/v1/modules/service/assignments/{$assignment->id}", [
            'status' => 'in_progress',
        ], $headers)->assertOk();
        $this->assertNotNull($inProgress->json('data.started_at'));

        $completed = $this->patchJson("/api/v1/modules/service/assignments/{$assignment->id}", [
            'status' => 'completed',
            'notes' => 'Selesai dibersihkan dan freon normal',
        ], $headers)->assertOk();
        $this->assertNotNull($completed->json('data.completed_at'));

        // Cek riwayat layanan pelanggan
        $this->getJson("/api/v1/modules/service/customers/{$customer->id}/history", $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'completed');

        // Cek rekap staf
        $summaryRes = $this->getJson('/api/v1/modules/service/staff-summary', $headers)->assertOk();
        $this->assertEquals(1, $summaryRes->json('data.0.completed_jobs'));
        $this->assertEquals(120000.0, (float) $summaryRes->json('data.0.completed_service_value'));
    }

    public function test_business_modules_enforce_strict_multi_tenant_isolation(): void
    {
        $this->actingAs($this->owner, 'sanctum')->putJson('/api/v1/settings/store', [
            'settings' => [
                'modules' => [
                    'retail_fashion' => true,
                    'cafe_restaurant' => true,
                    'grocery_minimarket' => true,
                    'service_business' => true,
                ],
            ],
        ])->assertOk();

        // Buat Tenant B dengan semua modul aktif
        $tenantB = Tenant::create([
            'code' => 'T-P7B',
            'name' => 'Toko B',
            'owner_email' => 'owner@p7b.id',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $storeB = Store::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Store B',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);
        $branchB = Branch::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'code' => 'MAIN',
            'name' => 'Cabang B',
            'is_main' => true,
        ]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'branch_id' => $branchB->id,
            'name' => 'Owner B',
            'email' => 'owner@p7b.id',
            'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->actingAs($ownerB, 'sanctum')->putJson('/api/v1/settings/store', [
            'settings' => [
                'modules' => [
                    'cafe_restaurant' => true,
                    'service_business' => true,
                ],
            ],
        ])->assertOk();

        // Buat meja, modifier, produk jasa, dan penugasan di Tenant B
        $tableBId = $this->actingAs($ownerB, 'sanctum')->postJson('/api/v1/modules/cafe/tables', [
            'code' => 'B-01',
            'name' => 'Meja Tenant B',
        ])->assertCreated()->json('data.id');

        $modBId = $this->actingAs($ownerB, 'sanctum')->postJson('/api/v1/modules/cafe/modifiers', [
            'group_name' => 'Topping',
            'name' => 'Boba B',
            'price' => 4000,
        ])->assertCreated()->json('data.id');

        $cashB = PaymentMethod::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $svcB = Product::create([
            'tenant_id' => $tenantB->id,
            'type' => 'service',
            'sku' => 'SVC-B',
            'name' => 'Jasa Tenant B',
            'cost_price' => 10000,
            'sell_price' => 50000,
            'track_stock' => false,
        ]);
        $this->actingAs($ownerB, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 150000])
            ->assertCreated();

        $txBId = $this->actingAs($ownerB, 'sanctum')->postJson('/api/v1/transactions', [
            'order_type' => 'service',
            'items' => [['product_id' => $svcB->id, 'quantity' => 1, 'assigned_user_id' => $ownerB->id]],
            'payments' => [['payment_method_id' => $cashB->id, 'amount' => 50000]],
        ])->assertCreated()->json('data.id');
        $assignBId = ServiceAssignment::withoutGlobalScopes()->where('transaction_id', $txBId)->value('id');

        // Tenant A tidak melihat atau bisa mengubah resource milik Tenant B (404)
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/modules/cafe/tables')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson("/api/v1/modules/cafe/tables/{$tableBId}/status", ['status' => 'occupied'])
            ->assertNotFound();

        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson("/api/v1/modules/cafe/modifiers/{$modBId}")
            ->assertNotFound();

        $this->actingAs($this->owner, 'sanctum')
            ->patchJson("/api/v1/modules/service/assignments/{$assignBId}", ['status' => 'completed'])
            ->assertNotFound();
    }

    public function test_api_responses_include_production_security_headers(): void
    {
        $res = $this->getJson('/api/v1/auth/me', $this->authHeaders());

        $res->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        $this->assertStringContainsString('camera=(self)', (string) $res->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('usb=(self)', (string) $res->headers->get('Permissions-Policy'));
    }

    public function test_kitchen_tickets_persist_and_resolve_customer_name_for_registered_walkin_empty_and_legacy_tickets(): void
    {
        $headers = $this->authHeaders();
        $this->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'], $headers)->assertOk();

        $coffee = Product::create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'KOPI-KDS',
            'name' => 'Kopi Aren',
            'cost_price' => 8000,
            'sell_price' => 20000,
            'track_stock' => true,
        ]);
        Stock::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $coffee->id,
            'quantity' => 50,
        ]);

        $customer = Customer::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Andi Pratama',
            'phone' => '081234567890',
        ]);

        // 1. Checkout Cafe dengan customer_id terdaftar
        $txRegistered = $this->postJson('/api/v1/transactions', [
            'status' => 'completed',
            'order_type' => 'dine_in',
            'customer_id' => $customer->id,
            'items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 20000]],
        ], $headers)
            ->assertCreated()
            ->assertJsonPath('data.customer_name', 'Andi Pratama');

        $ticketRegistered = KitchenTicket::where('transaction_id', $txRegistered->json('data.id'))->firstOrFail();
        $this->assertSame('Andi Pratama', $ticketRegistered->customer_name);

        // 2. Checkout Cafe Walk-in (customer_id = null) dengan input manual customer_name
        $txWalkIn = $this->postJson('/api/v1/transactions', [
            'status' => 'completed',
            'order_type' => 'takeaway',
            'customer_id' => null,
            'customer_name' => '  Kak Rina  ',
            'items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 20000]],
        ], $headers)
            ->assertCreated()
            ->assertJsonPath('data.customer_name', 'Kak Rina');

        $ticketWalkIn = KitchenTicket::where('transaction_id', $txWalkIn->json('data.id'))->firstOrFail();
        $this->assertSame('Kak Rina', $ticketWalkIn->customer_name);

        // 3. Checkout Cafe tanpa customer_id dan tanpa customer_name -> null
        $txEmpty = $this->postJson('/api/v1/transactions', [
            'status' => 'completed',
            'order_type' => 'takeaway',
            'items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 20000]],
        ], $headers)
            ->assertCreated();

        $this->assertNull($txEmpty->json('data.customer_name'));
        $ticketEmpty = KitchenTicket::where('transaction_id', $txEmpty->json('data.id'))->firstOrFail();
        $this->assertNull($ticketEmpty->customer_name);

        // 4. Fallback tiket lama: customer_name di kitchen_tickets & transactions null, tetapi transaction.customer_id terisi
        $legacyTx = Transaction::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->owner->id,
            'customer_id' => $customer->id,
            'customer_name' => null,
            'invoice_number' => 'INV-LEGACY-0001',
            'status' => 'completed',
            'order_type' => 'dine_in',
            'subtotal' => 20000,
            'item_discount_total' => 0,
            'discount_type' => 'none',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'grand_total' => 20000,
            'paid_amount' => 20000,
            'change_amount' => 0,
            'completed_at' => now(),
        ]);
        $legacyTicket = KitchenTicket::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'transaction_id' => $legacyTx->id,
            'customer_name' => null,
            'ticket_number' => 'KOT-LEGACY-0001',
            'order_type' => 'dine_in',
            'status' => 'queued',
            'items_snapshot' => [],
        ]);
        DB::table('kitchen_tickets')->where('id', $legacyTicket->id)->update(['customer_name' => null]);

        // 5. Offline sync push dengan customer_name walk-in tetap tersimpan di transaksi & KOT
        $syncRes = $this->postJson('/api/v1/sync/push', [
            'items' => [
                [
                    'client_uuid' => (string) Str::uuid(),
                    'idempotency_key' => (string) Str::uuid(),
                    'entity_type' => 'transaction',
                    'payload' => [
                        'status' => 'completed',
                        'order_type' => 'takeaway',
                        'customer_id' => null,
                        'customer_name' => 'Mas Budi',
                        'items' => [['product_id' => $coffee->id, 'quantity' => 1]],
                        'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 20000]],
                    ],
                ],
            ],
        ], array_merge($headers, ['X-Device-ID' => 'dev-kds-' . Str::uuid()]))
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $syncedTxId = (int) $syncRes->json('results.0.server_id');
        $ticketSynced = KitchenTicket::where('transaction_id', $syncedTxId)->firstOrFail();
        $this->assertSame('Mas Budi', $ticketSynced->customer_name);

        // Verifikasi GET /api/v1/modules/cafe/kitchen-tickets mengembalikan semua nama + fallback + phone
        $listRes = $this->getJson('/api/v1/modules/cafe/kitchen-tickets', $headers)->assertOk();
        $byId = collect($listRes->json('data'))->keyBy('id');

        $this->assertSame('Andi Pratama', $byId[$ticketRegistered->id]['customer_name']);
        $this->assertSame('081234567890', $byId[$ticketRegistered->id]['transaction']['customer']['phone']);
        $this->assertSame('Kak Rina', $byId[$ticketWalkIn->id]['customer_name']);
        $this->assertNull($byId[$ticketEmpty->id]['customer_name']);
        $this->assertSame('Andi Pratama', $byId[$legacyTicket->id]['customer_name']);
        $this->assertSame('Mas Budi', $byId[$ticketSynced->id]['customer_name']);
    }
}
