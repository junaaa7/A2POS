<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\KitchenTicket;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\SalesReturn;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SuperAdminTenantHardDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);

        $this->superAdmin = User::create([
            'name' => 'Super Admin Platform',
            'email' => 'sa@a2pos.id',
            'password' => 'SuperAdmin#2026',
            'is_active' => true,
        ]);
        $this->superAdmin->roles()->sync([Role::where('name', 'super_admin')->first()->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function seedFullTenant(string $code, string $ownerEmail, string $status = 'active'): array
    {
        $tenant = Tenant::create([
            'code' => $code,
            'name' => "Toko {$code}",
            'owner_email' => $ownerEmail,
            'business_type' => 'cafe_restaurant',
            'status' => $status,
        ]);

        $logoPath = UploadedFile::fake()
            ->image('logo.png', 128, 128)
            ->storeAs("store-logos/tenant-{$tenant->id}", 'logo.png', 'public');

        $store = Store::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => "Store {$code}",
            'logo_path' => $logoPath,
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);

        $branch = Branch::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'code' => 'MAIN',
            'name' => 'Cabang Pusat',
            'is_main' => true,
        ]);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => "Owner {$code}",
            'email' => $ownerEmail,
            'password' => 'Password#123',
            'is_active' => true,
        ]);
        $owner->roles()->sync([Role::where('name', 'owner')->first()->id]);
        $owner->createToken('owner-browser');

        $cashier = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => "Kasir {$code}",
            'email' => "kasir-{$code}@test.id",
            'password' => 'Password#123',
            'is_active' => true,
        ]);
        $cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);
        $cashier->createToken('cashier-pos');

        // User soft-deleted untuk memastikan hard delete ikut membersihkannya
        $deletedUser = User::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'name' => "Ex Staff {$code}",
            'email' => "ex-{$code}@test.id",
            'password' => 'Password#123',
            'is_active' => false,
        ]);
        $deletedUser->delete();

        $parentCat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Minuman',
        ]);
        $catImgPath = UploadedFile::fake()
            ->image('cat.png', 100, 100)
            ->storeAs("categories/tenant-{$tenant->id}", 'cat.png', 'public');
        $childCat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'parent_id' => $parentCat->id,
            'name' => 'Kopi',
            'image_path' => $catImgPath,
        ]);

        $unit = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Cup',
            'short_name' => 'cup',
        ]);

        $prodImgPath = UploadedFile::fake()
            ->image('kopi.jpg', 200, 200)
            ->storeAs("products/tenant-{$tenant->id}", 'kopi.jpg', 'public');
        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $childCat->id,
            'base_unit_id' => $unit->id,
            'type' => 'variant',
            'sku' => "SKU-{$code}",
            'name' => 'Es Kopi Susu',
            'image_path' => $prodImgPath,
            'cost_price' => 8000,
            'sell_price' => 18000,
            'track_stock' => true,
        ]);

        $variant = ProductVariant::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'sku' => "SKU-{$code}-L",
            'name' => 'Large',
            'cost_price' => 10000,
            'sell_price' => 22000,
        ]);

        ProductPriceTier::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'min_qty' => 5,
            'unit_price' => 16000,
        ]);

        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => 40,
        ]);

        $supplier = Supplier::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Roastery Nusantara',
            'phone' => '08111111111',
        ]);

        $po = PurchaseOrder::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'created_by' => $owner->id,
            'po_number' => "PO-{$code}-001",
            'status' => 'confirmed',
            'order_date' => now()->toDateString(),
            'total_amount' => 100000,
        ]);
        PurchaseOrderItem::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'unit_id' => $unit->id,
            'quantity' => 10,
            'unit_cost' => 10000,
            'subtotal' => 100000,
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Pelanggan Setia',
            'phone' => '08222222222',
        ]);

        $payMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'sort_order' => 1,
        ]);

        $session = CashSession::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'session_number' => "SHF-{$code}-001",
            'status' => 'open',
            'opening_cash' => 100000,
            'opened_at' => now(),
        ]);

        $table = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'code' => 'M01',
            'name' => 'Meja 01',
            'capacity' => 4,
            'status' => 'occupied',
        ]);

        $tx = Transaction::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'cashier_id' => $cashier->id,
            'customer_id' => $customer->id,
            'cash_session_id' => $session->id,
            'dining_table_id' => $table->id,
            'order_type' => 'dine_in',
            'invoice_number' => "INV-{$code}-001",
            'status' => 'completed',
            'subtotal' => 22000,
            'item_discount_total' => 0,
            'discount_type' => 'none',
            'discount_value' => 0,
            'discount_amount' => 0,
            'grand_total' => 22000,
            'paid_amount' => 22000,
            'change_amount' => 0,
            'completed_at' => now(),
        ]);
        // Buat referensi sirkular dining_tables.active_transaction_id <-> transactions.dining_table_id
        $table->update(['active_transaction_id' => $tx->id]);

        $txItem = TransactionItem::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'transaction_id' => $tx->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'unit_id' => $unit->id,
            'product_name' => 'Es Kopi Susu',
            'variant_name' => 'Large',
            'sku' => "SKU-{$code}-L",
            'unit_name' => 'cup',
            'conversion_factor' => 1,
            'quantity' => 1,
            'base_quantity' => 1,
            'cost_price' => 10000,
            'unit_price' => 22000,
            'subtotal' => 22000,
        ]);

        Payment::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'transaction_id' => $tx->id,
            'payment_method_id' => $payMethod->id,
            'method_code' => 'cash',
            'method_name' => 'Tunai',
            'method_type' => 'cash',
            'amount' => 22000,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        KitchenTicket::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'transaction_id' => $tx->id,
            'dining_table_id' => $table->id,
            'ticket_number' => "KOT-{$code}-001",
            'order_type' => 'dine_in',
            'status' => 'queued',
            'items_snapshot' => [['name' => 'Es Kopi Susu', 'qty' => 1]],
        ]);

        $expCat = ExpenseCategory::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Listrik',
        ]);
        $receiptPath = UploadedFile::fake()
            ->image('nota.png', 100, 100)
            ->storeAs("expenses/tenant-{$tenant->id}", 'nota.png', 'public');
        Expense::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'expense_category_id' => $expCat->id,
            'user_id' => $owner->id,
            'reference_number' => "EXP-{$code}-001",
            'expense_date' => now()->toDateString(),
            'amount' => 50000,
            'payment_source' => 'bank',
            'receipt_path' => $receiptPath,
        ]);

        SalesReturn::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'transaction_id' => $tx->id,
            'processed_by' => $owner->id,
            'return_number' => "RET-{$code}-001",
            'refund_method' => 'cash',
            'total_refund' => 22000,
            'reason' => 'Salah pesan',
            'returned_at' => now(),
        ]);

        $plan = Plan::where('code', 'business')->firstOrFail();
        $subscription = Subscription::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'amount_paid' => $plan->price,
        ]);
        $license = License::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'subscription_id' => $subscription->id,
            'license_key' => "A2POS-{$code}-1111-2222",
            'type' => 'business',
            'status' => 'active',
            'max_devices' => 5,
            'offline_grace_days' => 7,
            'issued_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);
        $activation = LicenseActivation::withoutGlobalScopes()->create([
            'license_id' => $license->id,
            'tenant_id' => $tenant->id,
            'device_fingerprint' => "fp-{$code}-01",
            'device_name' => 'Chrome di Windows',
            'is_active' => true,
            'activated_at' => now(),
        ]);

        return compact(
            'tenant', 'store', 'branch', 'owner', 'cashier', 'deletedUser',
            'product', 'po', 'tx', 'txItem', 'session', 'license', 'activation',
            'logoPath', 'catImgPath', 'prodImgPath', 'receiptPath'
        );
    }

    public function test_hard_delete_fails_when_tenant_is_still_active_layer_1(): void
    {
        Storage::fake('public');
        $data = $this->seedFullTenant('A2-ACT001', 'active@test.id', 'active');

        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/v1/super-admin/tenants/{$data['tenant']->id}", [
                'confirm_code' => 'A2-ACT001',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Customer harus ditangguhkan (Suspended) terlebih dahulu sebelum dapat dihapus permanen.');

        $this->assertDatabaseHas('tenants', ['id' => $data['tenant']->id, 'code' => 'A2-ACT001']);
    }

    public function test_hard_delete_fails_when_confirm_code_is_wrong_or_missing_layer_2(): void
    {
        Storage::fake('public');
        $data = $this->seedFullTenant('A2-SUS002', 'sus@test.id', 'suspended');

        // Kosong -> 422
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/v1/super-admin/tenants/{$data['tenant']->id}", [
                'confirm_code' => '',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_code']);

        // Huruf kecil / typo -> 422
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/v1/super-admin/tenants/{$data['tenant']->id}", [
                'confirm_code' => 'a2-sus002',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('tenants', ['id' => $data['tenant']->id]);
    }

    public function test_non_super_admin_cannot_hard_delete_tenant(): void
    {
        Storage::fake('public');
        $data = $this->seedFullTenant('A2-RBAC03', 'owner@rbac.id', 'suspended');

        $this->actingAs($data['owner'], 'sanctum')
            ->deleteJson("/api/v1/super-admin/tenants/{$data['tenant']->id}", [
                'confirm_code' => 'A2-RBAC03',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('tenants', ['id' => $data['tenant']->id]);
    }

    public function test_super_admin_can_completely_hard_delete_suspended_tenant_without_touching_others(): void
    {
        Storage::fake('public');

        $victim = $this->seedFullTenant('A2-WQQWFQ', 'hapus@testing.id', 'active');
        $survivor = $this->seedFullTenant('A2-KEEP99', 'keep@demo.id', 'active');

        $victimId = $victim['tenant']->id;
        $victimUserIds = [$victim['owner']->id, $victim['cashier']->id, $victim['deletedUser']->id];

        // Lapis 1: Suspend dulu
        $this->actingAs($this->superAdmin, 'sanctum')
            ->patchJson("/api/v1/super-admin/tenants/{$victimId}/status", ['status' => 'suspended'])
            ->assertOk();

        // Lapis 2: Hapus permanen dengan kode toko persis sama
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/v1/super-admin/tenants/{$victimId}", [
                'confirm_code' => 'A2-WQQWFQ',
            ])
            ->assertOk()
            ->assertJsonPath('deleted.tenant.code', 'A2-WQQWFQ');

        // 1. Seluruh record tenant korban hilang 100% (termasuk withTrashed)
        $this->assertNull(Tenant::withTrashed()->find($victimId));
        $this->assertSame(0, DB::table('stores')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('branches')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('users')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->whereIn('tokenable_id', $victimUserIds)->count());
        $this->assertSame(0, DB::table('products')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('purchase_orders')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('purchase_order_items')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('transactions')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('payments')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('returns')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('dining_tables')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('kitchen_tickets')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('cash_sessions')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('expenses')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('licenses')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('subscriptions')->where('tenant_id', $victimId)->count());
        $this->assertSame(0, DB::table('license_activations')->where('tenant_id', $victimId)->count());

        // 2. File fisik logo, kategori, produk, dan nota pengeluaran terhapus dari disk public
        Storage::disk('public')->assertMissing($victim['logoPath']);
        Storage::disk('public')->assertMissing($victim['catImgPath']);
        Storage::disk('public')->assertMissing($victim['prodImgPath']);
        Storage::disk('public')->assertMissing($victim['receiptPath']);
        $this->assertFalse(Storage::disk('public')->exists("store-logos/tenant-{$victimId}"));

        // 3. Data tenant lain & akun super_admin 100% utuh tidak tersentuh
        $this->assertDatabaseHas('users', ['id' => $this->superAdmin->id, 'email' => 'sa@a2pos.id']);
        $this->assertDatabaseHas('tenants', ['id' => $survivor['tenant']->id, 'code' => 'A2-KEEP99']);
        $this->assertDatabaseHas('products', ['id' => $survivor['product']->id]);
        $this->assertDatabaseHas('transactions', ['id' => $survivor['tx']->id]);
        $this->assertDatabaseHas('licenses', ['id' => $survivor['license']->id]);
        Storage::disk('public')->assertExists($survivor['logoPath']);
        Storage::disk('public')->assertExists($survivor['prodImgPath']);

        // 4. Tercatat 1 AuditLog level platform (tenant_id = null)
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => null,
            'actor_id' => $this->superAdmin->id,
            'action' => 'super_admin.tenant_hard_deleted',
            'auditable_id' => $victimId,
        ]);

        // 5. Email owner lama bisa langsung dipakai mendaftar ulang tanpa error duplicate email
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register', [
            'owner_name' => 'Owner Daftar Ulang',
            'email' => 'hapus@testing.id',
            'password' => 'Password#2026',
            'password_confirmation' => 'Password#2026',
            'store_name' => 'Toko Baru Fresh',
            'business_type' => 'retail',
        ])->assertCreated();
    }
}
