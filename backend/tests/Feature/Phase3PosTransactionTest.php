<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductUnit;
use App\Models\Role;
use App\Models\Stock;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase3PosTransactionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private User $cashier;
    private Unit $pcs;
    private Unit $dus;
    private PaymentMethod $cashMethod;
    private PaymentMethod $qrisMethod;
    private PaymentMethod $transferMethod;
    private Customer $customer;
    private Product $mineral;
    private Product $serviceProduct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'T-P3',
            'name' => 'Toko Phase 3',
            'owner_email' => 'owner@p3.id',
            'business_type' => 'grocery',
            'status' => 'active',
        ]);
        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Store P3',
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
            'name' => 'Owner P3',
            'email' => 'owner@p3.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('123456'),
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Kasir P3',
            'email' => 'kasir@p3.id',
            'password' => 'Password#123',
        ]);
        $this->cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->cashMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id,
            'code' => 'cash', 'name' => 'Tunai', 'type' => 'cash', 'sort_order' => 1,
        ]);
        $this->qrisMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id,
            'code' => 'qris_dynamic', 'name' => 'QRIS', 'type' => 'qris', 'sort_order' => 2,
        ]);
        $this->transferMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'store_id' => $this->store->id,
            'code' => 'bank_transfer', 'name' => 'Transfer Bank', 'type' => 'transfer', 'sort_order' => 3,
        ]);

        $this->pcs = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'name' => 'Pieces', 'short_name' => 'pcs',
        ]);
        $this->dus = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'name' => 'Dus', 'short_name' => 'dus',
        ]);

        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'name' => 'Minuman',
        ]);

        $this->mineral = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $cat->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'MNM-01',
            'barcode' => '8990001112221',
            'name' => 'Air Mineral 600ml',
            'cost_price' => 2500,
            'sell_price' => 4000,
            'track_stock' => true,
            'min_stock' => 10,
        ]);

        ProductUnit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->mineral->id,
            'unit_id' => $this->dus->id,
            'conversion_factor' => 24,
            'barcode' => '8990001112229',
            'sell_price' => 84000,
        ]);

        ProductPriceTier::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'product_id' => $this->mineral->id,
            'min_qty' => 10,
            'unit_price' => 3500,
        ]);

        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $this->mineral->id,
            'product_variant_id' => null,
            'quantity' => 100,
        ]);

        $this->serviceProduct = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $cat->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'service',
            'sku' => 'SRV-01',
            'name' => 'Jasa Pengantaran',
            'cost_price' => 0,
            'sell_price' => 12000,
            'track_stock' => false,
            'min_stock' => 0,
        ]);

        $this->customer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Budi Pelanggan',
            'phone' => '08123456789',
        ]);

        // Buka shift aktif untuk owner & cashier agar pengujian checkout POS memenuhi syarat shift wajib
        foreach ([$this->owner, $this->cashier] as $idx => $staff) {
            CashSession::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenant->id,
                'store_id' => $this->store->id,
                'branch_id' => $this->branch->id,
                'user_id' => $staff->id,
                'session_number' => 'SHF-P3-000' . ($idx + 1),
                'status' => 'open',
                'opening_cash' => 200000,
                'expected_cash' => 200000,
                'opened_at' => now(),
            ]);
        }
    }

    private function setTaxSettings(bool $enabled, float $rate, bool $inclusive, string $label = 'PPN'): void
    {
        foreach (['enabled' => $enabled, 'rate_percent' => $rate, 'inclusive' => $inclusive, 'label' => $label] as $key => $value) {
            StoreSetting::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $this->tenant->id,
                    'store_id' => $this->store->id,
                    'group' => 'tax',
                    'key' => $key,
                ],
                ['value' => $value]
            );
        }
    }

    public function test_checkout_multi_unit_service_discounts_exclusive_and_inclusive_tax_and_cost_snapshot(): void
    {
        // 1. Pajak Eksklusif 10%
        $this->setTaxSettings(true, 10, false, 'PPN');

        // Item 1: 2 Dus Air Mineral (= 48 pcs) @ 84.000 = 168.000, item disc fixed 8.000 => 160.000
        // Item 2: 10 pcs Air Mineral (kena tier grosir min_qty 10 => @ 3.500 = 35.000), disc 0 => 35.000
        // Item 3: 1 Jasa Pengantaran @ 12.000, disc 0 => 12.000
        // Subtotal = 160.000 + 35.000 + 12.000 = 207.000
        // Diskon transaksi fixed 7.000 => taxable base = 200.000
        // Pajak eksklusif 10% => 20.000, Grand Total = 220.000
        $res = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'completed',
                'customer_id' => $this->customer->id,
                'discount_type' => 'fixed',
                'discount_value' => 7000,
                'items' => [
                    [
                        'product_id' => $this->mineral->id,
                        'unit_id' => $this->dus->id,
                        'quantity' => 2,
                        'discount_type' => 'fixed',
                        'discount_value' => 8000,
                    ],
                    [
                        'product_id' => $this->mineral->id,
                        'unit_id' => $this->pcs->id,
                        'quantity' => 10,
                    ],
                    [
                        'product_id' => $this->serviceProduct->id,
                        'quantity' => 1,
                    ],
                ],
                'payments' => [
                    ['payment_method_id' => $this->cashMethod->id, 'amount' => 250000],
                ],
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.subtotal', '207000.00')
            ->assertJsonPath('data.item_discount_total', '8000.00')
            ->assertJsonPath('data.discount_amount', '7000.00')
            ->assertJsonPath('data.tax_amount', '20000.00')
            ->assertJsonPath('data.grand_total', '220000.00')
            ->assertJsonPath('data.paid_amount', '250000.00')
            ->assertJsonPath('data.change_amount', '30000.00');

        // Verifikasi snapshot cost_price & base_quantity
        $txId = $res->json('data.id');
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $txId,
            'product_id' => $this->mineral->id,
            'unit_id' => $this->dus->id,
            'conversion_factor' => '24.0000',
            'quantity' => '2.0000',
            'base_quantity' => '48.0000',
            'cost_price' => '2500.00',
        ]);
        // Verifikasi tier grosir pada 10 pcs
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $txId,
            'product_id' => $this->mineral->id,
            'unit_id' => $this->pcs->id,
            'unit_price' => '3500.00',
        ]);

        // Stok Air Mineral berkurang 48 + 10 = 58 => sisa 42; Jasa tidak menciptakan baris stok
        $remaining = (float) Stock::withoutGlobalScopes()
            ->where('branch_id', $this->branch->id)
            ->where('product_id', $this->mineral->id)
            ->value('quantity');
        $this->assertEquals(42.0, $remaining);
        $this->assertDatabaseMissing('stocks', ['product_id' => $this->serviceProduct->id]);

        // Customer stats terupdate
        $this->customer->refresh();
        $this->assertEquals(1, $this->customer->total_transactions);
        $this->assertEquals('220000.00', $this->customer->total_spent);

        // 2. Pajak Inklusif 10%
        $this->setTaxSettings(true, 10, true, 'PPN');
        // 1 Jasa @ 12.000 + 2 pcs mineral @ 4.000 = 20.000 (diskon 0)
        // Tax inclusive 10%: 20000 - (20000 / 1.1) = 1818.18, Grand Total tetap 20.000
        $resInc = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'completed',
                'items' => [
                    ['product_id' => $this->serviceProduct->id, 'quantity' => 1],
                    ['product_id' => $this->mineral->id, 'quantity' => 2],
                ],
                'payments' => [
                    ['method_code' => 'cash', 'amount' => 20000],
                ],
            ]);

        $resInc->assertCreated()
            ->assertJsonPath('data.tax_inclusive', true)
            ->assertJsonPath('data.tax_amount', '1818.18')
            ->assertJsonPath('data.grand_total', '20000.00');
    }

    public function test_split_payment_and_underpayment_validation(): void
    {
        $this->setTaxSettings(false, 0, false);

        // 1 Dus Air Mineral = 84.000
        // Pembayaran kurang (50.000) -> ditolak 422
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->mineral->id, 'unit_id' => $this->dus->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 50000]],
            ])
            ->assertUnprocessable();

        // Pembayaran non-tunai melebihi total (QRIS 100.000 untuk tagihan 84.000) -> ditolak 422
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->mineral->id, 'unit_id' => $this->dus->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->qrisMethod->id, 'amount' => 100000]],
            ])
            ->assertUnprocessable();

        // Split Payment: QRIS 50.000 + Cash 50.000 = 100.000 untuk tagihan 84.000 -> kembalian 16.000
        $res = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->mineral->id, 'unit_id' => $this->dus->id, 'quantity' => 1]],
                'payments' => [
                    ['payment_method_id' => $this->qrisMethod->id, 'amount' => 50000, 'reference_number' => 'QRIS-9988'],
                    ['payment_method_id' => $this->cashMethod->id, 'amount' => 50000],
                ],
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.grand_total', '84000.00')
            ->assertJsonPath('data.paid_amount', '100000.00')
            ->assertJsonPath('data.change_amount', '16000.00')
            ->assertJsonCount(2, 'data.payments');
    }

    public function test_hold_and_resume_transaction_workflow(): void
    {
        $this->setTaxSettings(false, 0, false);

        // Hold 5 pcs Air Mineral -> stok tetap 100 dan tidak ada baris payment
        $holdRes = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'notes' => 'Pelanggan ambil dompet dulu',
                'items' => [['product_id' => $this->mineral->id, 'quantity' => 5]],
            ]);

        $holdRes->assertCreated()
            ->assertJsonPath('data.status', 'held')
            ->assertJsonCount(0, 'data.payments');

        $txId = $holdRes->json('data.id');
        $stockAfterHold = (float) Stock::withoutGlobalScopes()
            ->where('branch_id', $this->branch->id)
            ->where('product_id', $this->mineral->id)
            ->value('quantity');
        $this->assertEquals(100.0, $stockAfterHold);

        // Resume & ubah jadi 6 pcs lalu bayar tunai 30.000 (tagihan 24.000, kembali 6.000)
        $resumeRes = $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/resume", [
                'items' => [['product_id' => $this->mineral->id, 'quantity' => 6]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 30000]],
            ]);

        $resumeRes->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.grand_total', '24000.00')
            ->assertJsonPath('data.change_amount', '6000.00');

        $stockAfterResume = (float) Stock::withoutGlobalScopes()
            ->where('branch_id', $this->branch->id)
            ->where('product_id', $this->mineral->id)
            ->value('quantity');
        $this->assertEquals(94.0, $stockAfterResume);

        // Menghapus transaksi completed harus ditolak 422
        $this->actingAs($this->cashier, 'sanctum')
            ->deleteJson("/api/v1/transactions/{$txId}")
            ->assertUnprocessable();

        // Buat 1 hold lagi lalu hapus -> sukses
        $hold2Id = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'items' => [['product_id' => $this->mineral->id, 'quantity' => 2]],
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($this->cashier, 'sanctum')
            ->deleteJson("/api/v1/transactions/{$hold2Id}")
            ->assertOk();
    }

    public function test_void_requires_permission_or_valid_supervisor_pin_and_restores_stock(): void
    {
        $this->setTaxSettings(false, 0, false);

        // Checkout 1 Dus (24 pcs) oleh Kasir dengan customer
        $txId = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'customer_id' => $this->customer->id,
                'items' => [['product_id' => $this->mineral->id, 'unit_id' => $this->dus->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 84000]],
            ])
            ->assertCreated()
            ->json('data.id');

        $this->assertEquals(76.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->mineral->id)->value('quantity'));

        // Kasir void tanpa PIN supervisor -> 403
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/void", ['reason' => 'Salah input'])
            ->assertForbidden();

        // Kasir void dengan PIN salah -> 403
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/void", ['reason' => 'Salah input', 'supervisor_pin' => '999999'])
            ->assertForbidden();

        // Kasir void dengan PIN Owner valid ('123456') -> 200, stok kembali 100, audit log tercatat
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/void", [
                'reason' => 'Pelanggan membatalkan pesanan',
                'supervisor_pin' => '123456',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided')
            ->assertJsonPath('data.void_reason', 'Pelanggan membatalkan pesanan');

        $this->assertEquals(100.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->mineral->id)->value('quantity'));
        $this->customer->refresh();
        $this->assertEquals(0, $this->customer->total_transactions);
        $this->assertEquals('0.00', $this->customer->total_spent);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.voided', 'auditable_id' => $txId]);
    }

    public function test_multi_tenant_isolation_on_transactions(): void
    {
        // Buat transaksi di Tenant A (utama)
        $txA = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'items' => [['product_id' => $this->mineral->id, 'quantity' => 1]],
            ])
            ->assertCreated()
            ->json('data.id');

        // Buat Tenant B + Owner B
        $tenantB = Tenant::create([
            'code' => 'T-B-P3',
            'name' => 'Tenant B',
            'owner_email' => 'ownerb@p3.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Store B']);
        $branchB = Branch::create(['tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'code' => 'MAIN', 'name' => 'Main B', 'is_main' => true]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'branch_id' => $branchB->id,
            'name' => 'Owner B', 'email' => 'ownerb@p3.id', 'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->first()->id]);

        // Tenant B tidak bisa view, resume, void, atau delete transaksi Tenant A -> 404
        $this->actingAs($ownerB, 'sanctum')->getJson("/api/v1/transactions/{$txA}")->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/v1/transactions/{$txA}/resume", ['payments' => []])->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/v1/transactions/{$txA}/void", ['reason' => 'Hack'])->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->deleteJson("/api/v1/transactions/{$txA}")->assertNotFound();
    }

    public function test_cashier_can_load_pos_catalog_and_checkout_without_products_manage_permission(): void
    {
        // Kasir tetap ditolak akses CRUD produk
        $this->actingAs($this->cashier, 'sanctum')
            ->getJson('/api/v1/products')
            ->assertForbidden();

        // Kasir dapat memuat katalog POS dan metode pembayaran
        $this->actingAs($this->cashier, 'sanctum')
            ->getJson('/api/v1/pos/catalog')
            ->assertOk()
            ->assertJsonStructure(['categories', 'products', 'customers', 'payment_methods', 'store', 'branch', 'settings'])
            ->assertJsonCount(2, 'products')
            ->assertJsonCount(3, 'payment_methods');

        $this->actingAs($this->cashier, 'sanctum')
            ->getJson('/api/v1/payment-methods')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // Kasir bisa melakukan checkout
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->mineral->id, 'quantity' => 2]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 10000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '8000.00')
            ->assertJsonPath('data.change_amount', '2000.00');
    }

    public function test_dashboard_kpi_aggregates_real_transactions_accurately(): void
    {
        $this->setTaxSettings(false, 0, false);

        // Transaksi 1: 1 Dus (24 pcs) @ 84.000, HPP = 24 * 2.500 = 60.000, diskon transaksi 4.000
        // Grand total = 80.000, Laba kotor = (84.000 - 60.000) - 4.000 = 20.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'discount_type' => 'fixed',
                'discount_value' => 4000,
                'items' => [['product_id' => $this->mineral->id, 'unit_id' => $this->dus->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 80000]],
            ])
            ->assertCreated();

        // Transaksi 2: 1 Jasa @ 12.000, HPP = 0 -> Grand total = 12.000, Laba kotor = 12.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->serviceProduct->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->transferMethod->id, 'amount' => 12000]],
            ])
            ->assertCreated();

        // Transaksi 3 (Held -> tidak dihitung di omzet hari ini)
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'items' => [['product_id' => $this->serviceProduct->id, 'quantity' => 2]],
            ])
            ->assertCreated();

        $summary = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk();

        $summary->assertJsonPath('kpi.today_sales', 92000)
            ->assertJsonPath('kpi.today_transactions', 2)
            ->assertJsonPath('kpi.estimated_gross_profit', 32000)
            ->assertJsonCount(7, 'sales_chart')
            ->assertJsonCount(2, 'top_products')
            ->assertJsonCount(3, 'recent_transactions')
            ->assertJsonPath('top_products.0.product_name', 'Air Mineral 600ml')
            ->assertJsonPath('sales_chart.6.total', 92000);
    }

    public function test_variant_checkout_owner_direct_void_and_transaction_filters(): void
    {
        $this->setTaxSettings(false, 0, false);

        // Buat produk bervariasi
        $variantProdRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'variant',
                'sku' => 'KAOS-P3',
                'name' => 'Kaos Polo',
                'cost_price' => 40000,
                'sell_price' => 85000,
                'variants' => [
                    ['sku' => 'KAOS-P3-M', 'name' => 'Navy - M', 'cost_price' => 42000, 'sell_price' => 85000, 'initial_stock' => 10],
                ],
            ])
            ->assertCreated();

        $prodId = $variantProdRes->json('data.id');
        $variantId = $variantProdRes->json('data.variants.0.id');

        // Checkout 2 pcs varian dengan diskon item 10%
        $txRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'customer_id' => $this->customer->id,
                'items' => [
                    [
                        'product_id' => $prodId,
                        'product_variant_id' => $variantId,
                        'quantity' => 2,
                        'discount_type' => 'percent',
                        'discount_value' => 10,
                    ],
                ],
                'payments' => [
                    ['payment_method_id' => $this->qrisMethod->id, 'amount' => 153000],
                ],
            ]);

        $txRes->assertCreated()
            ->assertJsonPath('data.grand_total', '153000.00')
            ->assertJsonPath('data.items.0.variant_name', 'Navy - M')
            ->assertJsonPath('data.items.0.cost_price', '42000.00');

        $txId = $txRes->json('data.id');
        $invoice = $txRes->json('data.invoice_number');

        $this->assertEquals(8.0, (float) Stock::withoutGlobalScopes()
            ->where('product_id', $prodId)
            ->where('product_variant_id', $variantId)
            ->value('quantity'));

        // Filter riwayat transaksi (bisa diakses kasir juga)
        $this->actingAs($this->cashier, 'sanctum')
            ->getJson('/api/v1/transactions/filters')
            ->assertOk()
            ->assertJsonStructure(['cashiers', 'payment_methods']);

        $this->actingAs($this->cashier, 'sanctum')
            ->getJson("/api/v1/transactions?status=completed&payment_method=qris_dynamic&search={$invoice}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', $invoice);

        // Owner langsung void tanpa supervisor_pin
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/void", ['reason' => 'Retur langsung oleh owner'])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        // Stok varian kembali ke 10
        $this->assertEquals(10.0, (float) Stock::withoutGlobalScopes()
            ->where('product_id', $prodId)
            ->where('product_variant_id', $variantId)
            ->value('quantity'));
    }
}
