<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Role;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase4FinanceReportsReturnsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private User $cashier;
    private PaymentMethod $cashMethod;
    private PaymentMethod $qrisMethod;
    private Product $productA;
    private Product $productB;
    private ExpenseCategory $expCat;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'T-P4',
            'name' => 'Toko Phase 4',
            'owner_email' => 'owner@p4.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Store Phase 4',
            'address' => 'Jl. Keuangan No. 4, Jakarta',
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
            'name' => 'Owner P4',
            'email' => 'owner@p4.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('654321'),
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Kasir P4',
            'email' => 'kasir@p4.id',
            'password' => 'Password#123',
        ]);
        $this->cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->cashMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'sort_order' => 1,
        ]);
        $this->qrisMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'qris_dynamic',
            'name' => 'QRIS',
            'type' => 'qris',
            'sort_order' => 2,
        ]);

        $pcs = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pieces',
            'short_name' => 'pcs',
        ]);
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Umum',
        ]);

        $this->productA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $cat->id,
            'base_unit_id' => $pcs->id,
            'type' => 'standard',
            'sku' => 'PRD-A',
            'name' => 'Produk A',
            'cost_price' => 5000,
            'sell_price' => 10000,
            'track_stock' => true,
            'min_stock' => 5,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $this->productA->id,
            'product_variant_id' => null,
            'quantity' => 50,
        ]);

        $this->productB = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $cat->id,
            'base_unit_id' => $pcs->id,
            'type' => 'standard',
            'sku' => 'PRD-B',
            'name' => 'Produk B',
            'cost_price' => 10000,
            'sell_price' => 15000,
            'track_stock' => true,
            'min_stock' => 10,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $this->productB->id,
            'product_variant_id' => null,
            'quantity' => 20,
        ]);

        $this->expCat = ExpenseCategory::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Operasional',
            'description' => 'Biaya harian',
        ]);

        $this->customer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pelanggan P4',
            'phone' => '08123000111',
        ]);
    }

    public function test_cashier_shift_lifecycle_and_cash_variance_accuracy(): void
    {
        // Pengeluaran dari cash_drawer sebelum buka shift harus ditolak 422
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'expense_category_id' => $this->expCat->id,
                'expense_date' => now()->toDateString(),
                'amount' => 25000,
                'payment_source' => 'cash_drawer',
                'description' => 'Beli plastik',
            ])
            ->assertUnprocessable();

        // 1. Buka shift oleh Owner (modal awal 200.000)
        $openRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', [
                'opening_cash' => 200000,
                'notes' => 'Shift Pagi',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.opening_cash', '200000.00');

        $sessionId = $openRes->json('data.id');

        // Membuka shift kedua saat masih open -> 422
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100000])
            ->assertUnprocessable();

        // 2. Transaksi tunai Rp 35.000 (2x Produk A @10k + 1x Produk B @15k), dibayar Rp 50.000 (kembalian 15.000 -> neto kas masuk +35.000)
        $txRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [
                    ['product_id' => $this->productA->id, 'quantity' => 2],
                    ['product_id' => $this->productB->id, 'quantity' => 1],
                ],
                'payments' => [
                    ['payment_method_id' => $this->cashMethod->id, 'amount' => 50000],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.cash_session_id', $sessionId)
            ->assertJsonPath('data.grand_total', '35000.00')
            ->assertJsonPath('data.change_amount', '15000.00');

        $txId = $txRes->json('data.id');
        $txItemAId = collect($txRes->json('data.items'))->firstWhere('product_id', $this->productA->id)['id'];

        // 3. Kas masuk manual 50.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/cash-sessions/{$sessionId}/movements", [
                'type' => 'cash_in',
                'amount' => 50000,
                'category' => 'Tambahan Modal',
                'notes' => 'Uang pecahan kecil',
            ])
            ->assertCreated();

        // 4. Pengeluaran dari cash_drawer 25.000 -> otomatis catat cash_out
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'expense_category_id' => $this->expCat->id,
                'expense_date' => now()->toDateString(),
                'amount' => 25000,
                'payment_source' => 'cash_drawer',
                'description' => 'Beli kertas struk',
            ])
            ->assertCreated()
            ->assertJsonPath('data.cash_session_id', $sessionId);

        // 5. Retur tunai 1 pcs Produk A = 10.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/returns", [
                'refund_method' => 'cash',
                'reason' => 'Pelanggan ganti pikiran',
                'items' => [
                    ['transaction_item_id' => $txItemAId, 'quantity' => 1, 'restock' => true, 'condition' => 'good'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_refund', '10000.00')
            ->assertJsonPath('data.cash_session_id', $sessionId);

        // Verifikasi live expected_cash = 200k + 35k + 50k - 25k - 10k = 250.000
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/cash-sessions/active')
            ->assertOk()
            ->assertJsonPath('data.cash_sales_total', '35000.00')
            ->assertJsonPath('data.cash_in_total', '50000.00')
            ->assertJsonPath('data.cash_out_total', '25000.00')
            ->assertJsonPath('data.cash_refund_total', '10000.00')
            ->assertJsonPath('data.expected_cash', '250000.00');

        // 6. Tutup shift dengan actual_cash = 248.000 -> variance = -2.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/cash-sessions/{$sessionId}/close", [
                'actual_cash' => 248000,
                'notes' => 'Selisih receh',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.expected_cash', '250000.00')
            ->assertJsonPath('data.actual_cash', '248000.00')
            ->assertJsonPath('data.variance', '-2000.00');

        $this->assertDatabaseHas('audit_logs', ['action' => 'cash_session.closed', 'auditable_id' => $sessionId]);
    }

    public function test_partial_and_full_return_restock_and_supervisor_pin(): void
    {
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertCreated();

        // Transaksi 5 pcs Produk A (stok 50 -> 45)
        $txRes = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'customer_id' => $this->customer->id,
                'items' => [['product_id' => $this->productA->id, 'quantity' => 5]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 50000]],
            ])
            ->assertCreated();

        $txId = $txRes->json('data.id');
        $txItemId = $txRes->json('data.items.0.id');
        $this->assertEquals(45.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));

        // Kasir retur tanpa PIN supervisor -> 403
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/returns", [
                'refund_method' => 'cash',
                'reason' => 'Barang kurang cocok',
                'items' => [['transaction_item_id' => $txItemId, 'quantity' => 2, 'restock' => true]],
            ])
            ->assertForbidden();

        // Retur 2 pcs dengan PIN Owner valid ('654321'), restock = true -> status partial_return, stok 45 -> 47
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/returns", [
                'refund_method' => 'cash',
                'reason' => 'Kelebihan beli',
                'supervisor_pin' => '654321',
                'items' => [['transaction_item_id' => $txItemId, 'quantity' => 2, 'restock' => true, 'condition' => 'good']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_refund', '20000.00')
            ->assertJsonPath('data.transaction.status', 'partial_return');

        $this->assertEquals(47.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));

        // Coba retur 4 pcs lagi (melebihi sisa 3) -> 422
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/returns", [
                'refund_method' => 'cash',
                'reason' => 'Lebih dari sisa',
                'supervisor_pin' => '654321',
                'items' => [['transaction_item_id' => $txItemId, 'quantity' => 4, 'restock' => true]],
            ])
            ->assertUnprocessable();

        // Retur sisa 3 pcs dengan restock = false, kondisi damaged -> status returned, stok TETAP 47
        $ret2Res = $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/returns", [
                'refund_method' => 'store_credit',
                'reason' => 'Kemasan rusak',
                'supervisor_pin' => '654321',
                'items' => [['transaction_item_id' => $txItemId, 'quantity' => 3, 'restock' => false, 'condition' => 'damaged']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_refund', '30000.00')
            ->assertJsonPath('data.transaction.status', 'returned');

        $this->assertEquals(47.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.returned', 'auditable_id' => $ret2Res->json('data.id')]);

        $this->customer->refresh();
        $this->assertEquals('0.00', $this->customer->total_spent);
    }

    public function test_gross_profit_report_uses_historical_cost_price_snapshot(): void
    {
        // Produk B saat ini: cost_price = 10.000, sell_price = 15.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertCreated();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productB->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 15000]],
            ])
            ->assertCreated();

        // Ubah master cost_price Produk B menjadi 12.000 setelah transaksi terjadi
        $this->productB->update(['cost_price' => 12000]);

        $today = now()->toDateString();
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/gross-profit?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('summary.sales_before_tax', 15000)
            ->assertJsonPath('summary.total_cogs', 10000)
            ->assertJsonPath('summary.gross_profit', 5000);
    }

    public function test_all_six_reports_and_pdf_xlsx_exports(): void
    {
        $today = now()->toDateString();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertCreated();

        // Buat 2 transaksi (Cash & QRIS) + 1 pengeluaran bank
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 3]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 50000]],
            ])
            ->assertCreated();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productB->id, 'quantity' => 2]],
                'payments' => [['payment_method_id' => $this->qrisMethod->id, 'amount' => 30000]],
            ])
            ->assertCreated();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'expense_category_id' => $this->expCat->id,
                'expense_date' => $today,
                'amount' => 45000,
                'payment_source' => 'bank',
                'description' => 'Tagihan internet',
            ])
            ->assertCreated();

        // 1. Sales (daily & monthly)
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/sales?date_from={$today}&date_to={$today}&period=daily")
            ->assertOk()
            ->assertJsonPath('summary.net_sales', 60000)
            ->assertJsonPath('summary.transaction_count', 2)
            ->assertJsonCount(1, 'series');

        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/sales?date_from={$today}&date_to={$today}&period=monthly")
            ->assertOk()
            ->assertJsonPath('summary.net_sales', 60000);

        // 2. Gross Profit: Rev 60.000, COGS = (3*5000) + (2*10000) = 35.000 -> Laba = 25.000
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/gross-profit?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('summary.net_revenue', 60000)
            ->assertJsonPath('summary.total_cogs', 35000)
            ->assertJsonPath('summary.gross_profit', 25000);

        // 3. Top Products
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/top-products?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('summary.product_count', 2);

        // 4. Inventory: Produk A sisa 47 (@5k=235k), Produk B sisa 18 (@10k=180k) => cost value 415k
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/reports/inventory')
            ->assertOk()
            ->assertJsonPath('summary.total_sku', 2)
            ->assertJsonPath('summary.total_cost_value', 415000);

        // 5. Expenses
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/expenses?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('summary.total_expenses', 45000)
            ->assertJsonPath('summary.bank_total', 45000);

        // 6. Payments: Cash bruto 50k - change 20k = 30k neto; QRIS 30k neto => total neto 60k
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/reports/payments?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('summary.total_gross', 80000)
            ->assertJsonPath('summary.total_change', 20000)
            ->assertJsonPath('summary.total_net', 60000);

        // Export PDF -> harus diawali '%PDF-'
        $pdfRes = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/reports/sales/export', [
                'format' => 'pdf',
                'date_from' => $today,
                'date_to' => $today,
                'period' => 'daily',
            ]);
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // Export XLSX -> harus diawali 'PK' (ZIP container OOXML)
        $xlsxRes = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/reports/sales/export', [
                'format' => 'xlsx',
                'date_from' => $today,
                'date_to' => $today,
                'period' => 'daily',
            ]);
        $xlsxRes->assertOk();
        $this->assertStringStartsWith('PK', $xlsxRes->getContent());
    }

    public function test_multi_tenant_isolation_for_shifts_expenses_returns_and_reports(): void
    {
        // Data milik Tenant A
        $sessionAId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100000])
            ->assertCreated()
            ->json('data.id');

        $expenseAId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'expense_category_id' => $this->expCat->id,
                'expense_date' => now()->toDateString(),
                'amount' => 30000,
                'payment_source' => 'bank',
                'description' => 'Expense Tenant A',
            ])
            ->assertCreated()
            ->json('data.id');

        $txA = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 2]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 20000]],
            ])
            ->assertCreated();
        $txAId = $txA->json('data.id');
        $txAItemId = $txA->json('data.items.0.id');

        // Buat Tenant B + Owner B
        $tenantB = Tenant::create([
            'code' => 'T-B-P4',
            'name' => 'Tenant B P4',
            'owner_email' => 'ownerb@p4.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Store B']);
        $branchB = Branch::create(['tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'code' => 'MAIN', 'name' => 'Cabang B', 'is_main' => true]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'branch_id' => $branchB->id,
            'name' => 'Owner B',
            'email' => 'ownerb@p4.id',
            'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->first()->id]);

        // Tenant B tidak boleh mengakses / melihat detail / menutup shift, menghapus expense, atau meretur transaksi Tenant A -> 404
        $this->actingAs($ownerB, 'sanctum')->getJson("/api/v1/cash-sessions/{$sessionAId}")->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/v1/cash-sessions/{$sessionAId}/close", ['actual_cash' => 100000])->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->deleteJson("/api/v1/expenses/{$expenseAId}")->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/v1/transactions/{$txAId}/returns", [
            'refund_method' => 'cash',
            'reason' => 'Cross tenant hack',
            'items' => [['transaction_item_id' => $txAItemId, 'quantity' => 1]],
        ])->assertNotFound();

        // Daftar shift, expense, dan laporan Tenant B harus kosong (0)
        $today = now()->toDateString();
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/v1/cash-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/v1/expenses')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($ownerB, 'sanctum')->getJson("/api/v1/reports/sales?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('summary.net_sales', 0)
            ->assertJsonPath('summary.transaction_count', 0);
    }

    public function test_cash_session_non_cash_breakdown_split_payment_and_z_report_detail(): void
    {
        $transferMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'bank_transfer',
            'name' => 'Transfer Bank',
            'type' => 'transfer',
            'sort_order' => 3,
        ]);
        $cardMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'card',
            'name' => 'Kartu Debit/Kredit',
            'type' => 'card',
            'sort_order' => 4,
        ]);

        // Produk khusus Rp 84.000 untuk transaksi QRIS presisi
        $productC = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->productA->category_id,
            'base_unit_id' => $this->productA->base_unit_id,
            'type' => 'standard',
            'sku' => 'PRD-C',
            'name' => 'Produk C',
            'cost_price' => 50000,
            'sell_price' => 84000,
            'track_stock' => true,
            'min_stock' => 2,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $productC->id,
            'product_variant_id' => null,
            'quantity' => 10,
        ]);

        // Buka shift modal Rp 100.000
        $sessionId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', [
                'opening_cash' => 100000,
                'notes' => 'Shift Z-Report Non-Tunai',
            ])
            ->assertCreated()
            ->json('data.id');

        // 1. Transaksi 1: Tunai Rp 50.000 (5x Produk A @10k), dibayar Rp 100.000 -> kembalian Rp 50.000, neto tunai Rp 50.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 5]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 100000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '50000.00')
            ->assertJsonPath('data.change_amount', '50000.00');

        // 2. Transaksi 2: QRIS Rp 84.000 (1x Produk C @84k)
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $productC->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->qrisMethod->id, 'amount' => 84000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '84000.00');

        // 3. Transaksi 3: Split Payment Transfer Bank Rp 40.000 + Kartu Debit Rp 60.000 = Rp 100.000 (10x Produk A @10k)
        $tx3 = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 10]],
                'payments' => [
                    ['payment_method_id' => $transferMethod->id, 'amount' => 40000],
                    ['payment_method_id' => $cardMethod->id, 'amount' => 60000],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.grand_total', '100000.00');

        $tx3Id = $tx3->json('data.id');
        $tx3ItemId = $tx3->json('data.items.0.id');

        // 4. Retur Transfer Rp 10.000 (1x Produk A, refund_method = 'transfer')
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/transactions/{$tx3Id}/returns", [
                'refund_method' => 'transfer',
                'reason' => 'Retur via transfer bank',
                'items' => [
                    ['transaction_item_id' => $tx3ItemId, 'quantity' => 1, 'restock' => true, 'condition' => 'good'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_refund', '10000.00')
            ->assertJsonPath('data.cash_session_id', $sessionId);

        // Verifikasi GET /api/v1/cash-sessions/active
        $activeRes = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/cash-sessions/active')
            ->assertOk()
            ->assertJsonPath('data.expected_cash', '150000.00')
            ->assertJsonPath('data.cash_sales_total', '50000.00')
            ->assertJsonPath('data.cash_refund_total', '0.00')
            ->assertJsonPath('summary.expected_cash', 150000)
            ->assertJsonPath('summary.non_cash_sales_total', 184000)
            ->assertJsonPath('summary.non_cash_breakdown.qris_total', 84000)
            ->assertJsonPath('summary.non_cash_breakdown.transfer_total', 40000)
            ->assertJsonPath('summary.non_cash_breakdown.card_total', 60000)
            ->assertJsonPath('summary.non_cash_breakdown.other_non_cash_total', 0)
            ->assertJsonPath('summary.non_cash_refund_total', 10000)
            ->assertJsonPath('summary.total_sales_gross', 234000)
            ->assertJsonPath('summary.total_sales_net', 224000)
            ->assertJsonPath('summary.transaction_count', 3);

        $breakdown = collect($activeRes->json('summary.payment_breakdown'))->keyBy('method_code');
        $this->assertEquals(100000, $breakdown['cash']['gross_amount']);
        $this->assertEquals(50000, $breakdown['cash']['change_amount']);
        $this->assertEquals(50000, $breakdown['cash']['net_amount']);
        $this->assertEquals(1, $breakdown['cash']['transaction_count']);
        $this->assertEquals(84000, $breakdown['qris_dynamic']['net_amount']);
        $this->assertEquals(40000, $breakdown['bank_transfer']['net_amount']);
        $this->assertEquals(60000, $breakdown['card']['net_amount']);

        // Verifikasi GET /api/v1/cash-sessions/{id} (Detail / Z-Report)
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/cash-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.session.id', $sessionId)
            ->assertJsonPath('data.summary.expected_cash', 150000)
            ->assertJsonPath('data.summary.non_cash_sales_total', 184000)
            ->assertJsonPath('data.summary.non_cash_breakdown.qris_total', 84000)
            ->assertJsonPath('data.summary.non_cash_breakdown.transfer_total', 40000)
            ->assertJsonPath('data.summary.non_cash_breakdown.card_total', 60000)
            ->assertJsonPath('data.summary.non_cash_refund_total', 10000)
            ->assertJsonPath('data.summary.total_sales_gross', 234000)
            ->assertJsonPath('data.summary.total_sales_net', 224000)
            ->assertJsonPath('data.summary.transaction_count', 3)
            ->assertJsonCount(4, 'data.summary.payment_breakdown');

        // Verifikasi listing GET /api/v1/cash-sessions memuat non_cash_sales_total & total_sales_net
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/cash-sessions')
            ->assertOk()
            ->assertJsonPath('data.0.non_cash_sales_total', 184000)
            ->assertJsonPath('data.0.total_sales_net', 224000);

        // Tutup shift dan pastikan summary tetap dikembalikan & expected_cash tetap 150.000
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/cash-sessions/{$sessionId}/close", [
                'actual_cash' => 150000,
                'notes' => 'Pas tunai & EDC cocok',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.expected_cash', '150000.00')
            ->assertJsonPath('data.variance', '0.00')
            ->assertJsonPath('summary.non_cash_sales_total', 184000)
            ->assertJsonPath('summary.total_sales_net', 224000);
    }
}
