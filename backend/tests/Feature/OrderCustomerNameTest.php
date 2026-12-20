<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\KitchenTicket;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Role;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderCustomerNameTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private PaymentMethod $cashMethod;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'T-OCN',
            'name' => 'Toko Pesanan',
            'owner_email' => 'owner@ocn.id',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kopi Pesanan',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);
        $this->branch = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'MAIN',
            'name' => 'Cabang Utama',
            'is_main' => true,
        ]);
        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Owner OCN',
            'email' => 'owner@ocn.id',
            'password' => 'Password#123',
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->firstOrFail()->id]);

        $this->cashMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
            'sort_order' => 1,
        ]);

        $pcs = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pieces',
            'short_name' => 'pcs',
        ]);
        $this->product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $pcs->id,
            'type' => 'standard',
            'sku' => 'OCN-001',
            'name' => 'Es Kopi Susu',
            'cost_price' => 8000,
            'sell_price' => 18000,
            'track_stock' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $this->product->id,
            'quantity' => 100,
        ]);

        // Aktifkan modul cafe agar tiket dapur ikut teruji & buka shift kasir aktif
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'])
            ->assertOk();

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertCreated();
    }

    public function test_online_checkout_with_customer_name_only_does_not_insert_into_customers_table(): void
    {
        $initialCustomerCount = Customer::withoutGlobalScopes()->count();

        $res = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'completed',
                'order_type' => 'takeaway',
                'customer_id' => null,
                'customer_name' => 'Saprudin',
                'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 18000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.customer_id', null)
            ->assertJsonPath('data.customer_name', 'Saprudin');

        $txId = (int) $res->json('data.id');
        $this->assertDatabaseHas('transactions', [
            'id' => $txId,
            'customer_id' => null,
            'customer_name' => 'Saprudin',
        ]);
        $this->assertDatabaseHas('kitchen_tickets', [
            'transaction_id' => $txId,
            'customer_name' => 'Saprudin',
        ]);

        // Tabel customers TIDAK boleh bertambah
        $this->assertSame($initialCustomerCount, Customer::withoutGlobalScopes()->count());
        $this->assertDatabaseMissing('customers', ['name' => 'Saprudin']);

        // Endpoint show() & KDS mengembalikan customer_name yang sama
        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/transactions/{$txId}")
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'Saprudin');

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonPath('data.0.customer_name', 'Saprudin');
    }

    public function test_hold_and_resume_preserves_customer_name_without_creating_customer(): void
    {
        $initialCustomerCount = Customer::withoutGlobalScopes()->count();

        $holdRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'order_type' => 'dine_in',
                'customer_id' => null,
                'customer_name' => 'Ucup',
                'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.customer_id', null)
            ->assertJsonPath('data.customer_name', 'Ucup');

        $txId = (int) $holdRes->json('data.id');

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/transactions/{$txId}/resume", [
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 36000]],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.customer_id', null)
            ->assertJsonPath('data.customer_name', 'Ucup');

        $this->assertDatabaseHas('transactions', [
            'id' => $txId,
            'customer_id' => null,
            'customer_name' => 'Ucup',
        ]);
        $this->assertSame('Ucup', KitchenTicket::withoutGlobalScopes()->where('transaction_id', $txId)->value('customer_name'));
        $this->assertSame($initialCustomerCount, Customer::withoutGlobalScopes()->count());
        $this->assertDatabaseMissing('customers', ['name' => 'Ucup']);
    }

    public function test_offline_sync_push_stores_customer_name_without_creating_customer(): void
    {
        $initialCustomerCount = Customer::withoutGlobalScopes()->count();

        $res = $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Device-ID', 'dev-ocn-' . Str::uuid())
            ->postJson('/api/v1/sync/push', [
                'items' => [
                    [
                        'client_uuid' => (string) Str::uuid(),
                        'idempotency_key' => (string) Str::uuid(),
                        'entity_type' => 'transaction',
                        'payload' => [
                            'status' => 'completed',
                            'order_type' => 'takeaway',
                            'customer_id' => null,
                            'customer_name' => 'Budi Walkin',
                            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
                            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 18000]],
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $txId = (int) $res->json('results.0.server_id');
        $this->assertDatabaseHas('transactions', [
            'id' => $txId,
            'customer_id' => null,
            'customer_name' => 'Budi Walkin',
        ]);
        $this->assertSame($initialCustomerCount, Customer::withoutGlobalScopes()->count());
        $this->assertDatabaseMissing('customers', ['name' => 'Budi Walkin']);
    }

    public function test_transaction_history_search_matches_order_customer_name_and_supports_legacy_fallback(): void
    {
        $saprudinRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'completed',
                'order_type' => 'retail',
                'customer_id' => null,
                'customer_name' => 'Saprudin',
                'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 18000]],
            ])
            ->assertCreated();

        // Transaksi lain sebagai pembanding
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'completed',
                'order_type' => 'retail',
                'customer_id' => null,
                'customer_name' => 'Orang Lain',
                'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 18000]],
            ])
            ->assertCreated();

        // Transaksi lama dengan customer_id terisi tetapi customer_name = null
        $member = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Member Lama',
            'phone' => '081200001111',
        ]);
        $legacyTx = Transaction::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->owner->id,
            'customer_id' => $member->id,
            'customer_name' => null,
            'invoice_number' => 'INV-OCN-LEGACY',
            'status' => 'completed',
            'order_type' => 'retail',
            'subtotal' => 18000,
            'item_discount_total' => 0,
            'discount_type' => 'none',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'grand_total' => 18000,
            'paid_amount' => 18000,
            'change_amount' => 0,
            'completed_at' => now(),
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/transactions?search=Saprudin')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $saprudinRes->json('data.id'))
            ->assertJsonPath('data.0.customer_name', 'Saprudin');

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/transactions?search=Member%20Lama')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $legacyTx->id)
            ->assertJsonPath('data.0.customer_name', 'Member Lama');

        $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/v1/transactions/{$legacyTx->id}")
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'Member Lama');
    }
}
