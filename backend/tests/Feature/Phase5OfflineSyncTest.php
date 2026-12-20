<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\IdempotencyKey;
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

class Phase5OfflineSyncTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private User $cashier;
    private PaymentMethod $cashMethod;
    private PaymentMethod $qrisOnlineMethod;
    private Product $productA;
    private Category $category;
    private Unit $pcs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'T-P5',
            'name' => 'Toko Phase 5',
            'owner_email' => 'owner@p5.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Store Phase 5',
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
            'name' => 'Owner P5',
            'email' => 'owner@p5.id',
            'password' => 'Password#123',
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Kasir P5',
            'email' => 'kasir@p5.id',
            'password' => 'Password#123',
        ]);
        $this->cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);

        $this->cashMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
            'sort_order' => 1,
        ]);
        $this->qrisOnlineMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'qris_dynamic',
            'name' => 'QRIS Online',
            'type' => 'qris',
            'requires_online' => true,
            'sort_order' => 2,
        ]);

        $this->pcs = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pieces',
            'short_name' => 'pcs',
        ]);
        $this->category = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Minuman',
        ]);

        $this->productA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'P5-001',
            'barcode' => '8995550001',
            'name' => 'Kopi Susu',
            'cost_price' => 8000,
            'sell_price' => 15000,
            'track_stock' => true,
            'min_stock' => 5,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $this->productA->id,
            'product_variant_id' => null,
            'quantity' => 20,
        ]);
    }

    public function test_idempotency_middleware_prevents_double_checkout_and_rejects_mismatched_payload(): void
    {
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertCreated();

        $idemKey = (string) Str::uuid();
        $payload = [
            'items' => [['product_id' => $this->productA->id, 'quantity' => 2]],
            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 30000]],
        ];

        // Request 1 -> created (201)
        $res1 = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('Idempotency-Key', $idemKey)
            ->postJson('/api/v1/transactions', $payload)
            ->assertCreated();

        $txId = $res1->json('data.id');
        $this->assertEquals(18.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));

        // Request 2 dengan key dan payload sama -> replay respons identik, stok tidak berkurang lagi
        $res2 = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('Idempotency-Key', $idemKey)
            ->postJson('/api/v1/transactions', $payload)
            ->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $txId);

        $this->assertEquals(1, Transaction::withoutGlobalScopes()->count());
        $this->assertEquals(18.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));

        // Request 3 dengan key sama tapi payload beda -> ditolak 409 Conflict
        $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('Idempotency-Key', $idemKey)
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $this->productA->id, 'quantity' => 3]],
                'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 45000]],
            ])
            ->assertStatus(409);

        // Uji Artisan command prune expired keys
        IdempotencyKey::withoutGlobalScopes()->where('key', $idemKey)->update(['expires_at' => now()->subHour()]);
        $this->artisan('a2pos:prune-idempotency-keys')->assertSuccessful();
        $this->assertDatabaseMissing('idempotency_keys', ['key' => $idemKey]);
    }

    public function test_delta_sync_pull_returns_full_then_only_changes_and_deleted_ids(): void
    {
        $deviceId = 'dev-' . Str::uuid();

        // 1. Initial pull
        $initial = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->getJson('/api/v1/sync/pull')
            ->assertOk()
            ->assertJsonPath('sync_type', 'full')
            ->assertJsonCount(1, 'products')
            ->assertJsonCount(2, 'payment_methods')
            ->assertJsonStructure(['server_time', 'categories', 'units', 'products', 'customers', 'payment_methods', 'store_settings', 'deleted_ids']);

        // Pastikan perangkat terdaftar di sync_devices
        $this->assertDatabaseHas('sync_devices', ['tenant_id' => $this->tenant->id, 'device_uuid' => $deviceId]);

        // Maju 2 detik lalu buat 1 produk baru dan soft-delete produk lama
        $this->travel(2)->seconds();
        $since = now()->toIso8601String();
        $this->travel(1)->seconds();

        $productNew = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'P5-NEW',
            'name' => 'Teh Tarik',
            'cost_price' => 5000,
            'sell_price' => 10000,
            'track_stock' => true,
        ]);
        $this->productA->delete();

        // 2. Delta pull dengan ?since=...
        $delta = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->getJson('/api/v1/sync/pull?since=' . urlencode($since))
            ->assertOk()
            ->assertJsonPath('sync_type', 'delta')
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $productNew->id)
            ->assertJsonPath('deleted_ids.products.0', $this->productA->id);

        $this->assertNotEmpty($delta->json('server_time'));
    }

    public function test_batch_sync_push_and_duplicate_uuid_protection(): void
    {
        $deviceId = 'dev-' . Str::uuid();
        $uuid1 = (string) Str::uuid();
        $uuid2 = (string) Str::uuid();

        $batch = [
            'items' => [
                [
                    'client_uuid' => $uuid1,
                    'idempotency_key' => (string) Str::uuid(),
                    'entity_type' => 'transaction',
                    'created_offline_at' => now()->subMinutes(10)->toIso8601String(),
                    'payload' => [
                        'items' => [['product_id' => $this->productA->id, 'quantity' => 2]],
                        'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 30000]],
                    ],
                ],
                [
                    'client_uuid' => $uuid2,
                    'idempotency_key' => (string) Str::uuid(),
                    'entity_type' => 'transaction',
                    'created_offline_at' => now()->subMinutes(5)->toIso8601String(),
                    'payload' => [
                        'items' => [['product_id' => $this->productA->id, 'quantity' => 3]],
                        'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 50000]],
                    ],
                ],
            ],
        ];

        $res1 = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->postJson('/api/v1/sync/push', $batch)
            ->assertOk()
            ->assertJsonPath('summary.synced', 2)
            ->assertJsonPath('summary.failed', 0)
            ->assertJsonPath('results.0.duplicate_ignored', false)
            ->assertJsonPath('results.1.duplicate_ignored', false);

        // Verifikasi synced_at terisi dan stok berkurang 2 + 3 = 5 (sisa 15)
        $this->assertEquals(15.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));
        $tx1 = Transaction::withoutGlobalScopes()->where('uuid', $uuid1)->firstOrFail();
        $this->assertNotNull($tx1->synced_at);

        // Kirim ulang batch dengan client_uuid sama tanpa header Idempotency-Key -> duplicate_ignored = true, stok tetap 15
        $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->postJson('/api/v1/sync/push', $batch)
            ->assertOk()
            ->assertJsonPath('summary.synced', 2)
            ->assertJsonPath('results.0.duplicate_ignored', true)
            ->assertJsonPath('results.0.server_id', $res1->json('results.0.server_id'))
            ->assertJsonPath('results.1.duplicate_ignored', true);

        $this->assertEquals(2, Transaction::withoutGlobalScopes()->count());
        $this->assertEquals(15.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));
    }

    public function test_stock_conflict_accept_and_flag_and_resolution(): void
    {
        // Set stok Produk A tersisa 2
        Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->update(['quantity' => 2]);

        $clientUuid = (string) Str::uuid();
        $pushRes = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', 'dev-conflict')
            ->postJson('/api/v1/sync/push', [
                'items' => [
                    [
                        'client_uuid' => $clientUuid,
                        'entity_type' => 'transaction',
                        'created_offline_at' => now()->subMinutes(2)->toIso8601String(),
                        'payload' => [
                            'items' => [['product_id' => $this->productA->id, 'quantity' => 5]],
                            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 75000]],
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('summary.synced', 1)
            ->assertJsonPath('summary.conflicts', 1)
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.has_stock_conflict', true)
            ->assertJsonPath('results.0.conflict_details.0.before_qty', 2)
            ->assertJsonPath('results.0.conflict_details.0.after_qty', -3);

        // Stok cabang menjadi -3 (Accept-and-Flag)
        $this->assertEquals(-3.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));

        $syncLogId = $pushRes->json('results.0.sync_log_id');
        $this->assertDatabaseHas('sync_logs', [
            'id' => $syncLogId,
            'status' => 'conflict',
            'has_stock_conflict' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sync.stock_conflict', 'auditable_id' => $syncLogId]);

        // Admin/Owner melihat unresolved conflict & menandai selesai rekonsiliasi
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/sync/logs?unresolved_only=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $syncLogId);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/sync/logs/{$syncLogId}/resolve")
            ->assertOk()
            ->assertJsonPath('data.conflict_resolved_by', $this->owner->id);

        $this->assertDatabaseHas('audit_logs', ['action' => 'sync.conflict_resolved', 'auditable_id' => $syncLogId]);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/sync/logs?unresolved_only=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_qris_online_is_rejected_for_offline_sync_push(): void
    {
        $clientUuid = (string) Str::uuid();

        $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', 'dev-qris')
            ->postJson('/api/v1/sync/push', [
                'items' => [
                    [
                        'client_uuid' => $clientUuid,
                        'entity_type' => 'transaction',
                        'payload' => [
                            'items' => [['product_id' => $this->productA->id, 'quantity' => 2]],
                            'payments' => [['payment_method_id' => $this->qrisOnlineMethod->id, 'amount' => 30000]],
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('summary.synced', 0)
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.error_message', 'Pembayaran QRIS Online tidak dapat diproses dalam mode offline.');

        // Tidak ada transaksi tercipta & stok tetap 20
        $this->assertDatabaseMissing('transactions', ['uuid' => $clientUuid]);
        $this->assertEquals(20.0, (float) Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->value('quantity'));
        $this->assertDatabaseHas('sync_logs', ['client_uuid' => $clientUuid, 'status' => 'failed']);
    }

    public function test_multi_tenant_isolation_for_sync_logs_devices_and_idempotency_keys(): void
    {
        // Tenant A membuat sync log konflik + menggunakan Idempotency-Key bersama
        Stock::withoutGlobalScopes()->where('product_id', $this->productA->id)->update(['quantity' => 1]);
        $sharedKey = 'shared-idem-key-001';

        $pushA = $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Device-ID', 'dev-tenant-a')
            ->withHeader('Idempotency-Key', $sharedKey)
            ->postJson('/api/v1/sync/push', [
                'items' => [
                    [
                        'client_uuid' => (string) Str::uuid(),
                        'entity_type' => 'transaction',
                        'payload' => [
                            'items' => [['product_id' => $this->productA->id, 'quantity' => 3]],
                            'payments' => [['payment_method_id' => $this->cashMethod->id, 'amount' => 45000]],
                        ],
                    ],
                ],
            ])
            ->assertOk();
        $logAId = $pushA->json('results.0.sync_log_id');

        // Buat Tenant B + Owner B + Produk B + Payment Method Cash B
        $tenantB = Tenant::create([
            'code' => 'T-B-P5',
            'name' => 'Tenant B P5',
            'owner_email' => 'ownerb@p5.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Store B']);
        $branchB = Branch::create(['tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'code' => 'MAIN', 'name' => 'Main B', 'is_main' => true]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'branch_id' => $branchB->id,
            'name' => 'Owner B',
            'email' => 'ownerb@p5.id',
            'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $cashB = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id, 'store_id' => $storeB->id,
            'code' => 'cash', 'name' => 'Tunai', 'type' => 'cash', 'requires_online' => false,
        ]);
        $prodB = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id, 'type' => 'standard', 'sku' => 'B-01', 'name' => 'Produk B',
            'cost_price' => 1000, 'sell_price' => 2000, 'track_stock' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id, 'branch_id' => $branchB->id, 'product_id' => $prodB->id, 'quantity' => 10,
        ]);

        // Tenant B tidak bisa melihat sync logs / devices Tenant A atau me-resolve log Tenant A (404)
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/v1/sync/logs')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/v1/sync/devices')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/v1/sync/logs/{$logAId}/resolve")->assertNotFound();

        // Tenant B menggunakan Idempotency-Key yang IDENTIK dengan Tenant A -> tidak bentrok (harus 201 Created, bukan 409)
        $this->actingAs($ownerB, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100000])
            ->assertCreated();

        $this->actingAs($ownerB, 'sanctum')
            ->withHeader('Idempotency-Key', $sharedKey)
            ->postJson('/api/v1/transactions', [
                'items' => [['product_id' => $prodB->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $cashB->id, 'amount' => 2000]],
            ])
            ->assertCreated();
    }

    public function test_uncategorized_product_is_returned_in_initial_delta_pull_and_pos_catalog(): void
    {
        $deviceId = 'dev-uncat-' . Str::uuid();

        // Buat produk aktif tanpa kategori (category_id = null)
        $uncat = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => null,
            'base_unit_id' => $this->pcs->id,
            'type' => 'standard',
            'sku' => 'PRD - 02',
            'name' => 'Indomie',
            'cost_price' => 2500,
            'sell_price' => 3500,
            'track_stock' => true,
            'is_active' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'product_id' => $uncat->id,
            'product_variant_id' => null,
            'quantity' => 20,
        ]);

        // 1. Initial /sync/pull memuat produk tanpa kategori beserta tenant_id
        $initial = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->getJson('/api/v1/sync/pull')
            ->assertOk()
            ->assertJsonPath('sync_type', 'full')
            ->assertJsonCount(2, 'products');

        $initialIds = collect($initial->json('products'))->pluck('id')->all();
        $this->assertContains($uncat->id, $initialIds);
        $initialUncat = collect($initial->json('products'))->firstWhere('id', $uncat->id);
        $this->assertNull($initialUncat['category_id']);
        $this->assertSame($this->tenant->id, $initialUncat['tenant_id']);

        // 2. Delta /sync/pull setelah stok produk tanpa kategori berubah (dengan timezone +07:00)
        $this->travel(10)->seconds();
        $sinceJakarta = now()->setTimezone('Asia/Jakarta')->toIso8601String();
        $this->travel(1)->seconds();

        Stock::withoutGlobalScopes()
            ->where('product_id', $uncat->id)
            ->update(['quantity' => 25, 'updated_at' => now()]);

        $delta = $this->actingAs($this->cashier, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->getJson('/api/v1/sync/pull?since=' . urlencode($sinceJakarta))
            ->assertOk()
            ->assertJsonPath('sync_type', 'delta')
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $uncat->id);

        $this->assertNull($delta->json('products.0.category_id'));

        // 3. GET /api/v1/pos/catalog memuat produk tanpa kategori serta tenant_id pada kategori & metode pembayaran
        $catalog = $this->actingAs($this->cashier, 'sanctum')
            ->getJson('/api/v1/pos/catalog')
            ->assertOk()
            ->assertJsonCount(2, 'products');

        $this->assertContains($uncat->id, collect($catalog->json('products'))->pluck('id')->all());
        $this->assertSame($this->tenant->id, $catalog->json('categories.0.tenant_id'));
        $this->assertSame($this->tenant->id, $catalog->json('payment_methods.0.tenant_id'));
        $this->assertNotEmpty($catalog->json('server_time'));
    }

    public function test_product_created_within_same_second_after_initial_pull_is_captured_by_delta_sync(): void
    {
        $this->freezeTime();
        $deviceId = 'dev-samesec-' . Str::uuid();

        $initial = $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->getJson('/api/v1/sync/pull')
            ->assertOk()
            ->assertJsonPath('sync_type', 'full')
            ->assertJsonCount(1, 'products');

        $serverTime = (string) $initial->json('server_time');

        // Buat produk baru tepat pada detik yang sama dengan server_time initial pull
        $created = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/products', [
                'type' => 'standard',
                'sku' => 'PRD-SAMESEC',
                'name' => 'Indomie Goreng',
                'category_id' => null,
                'cost_price' => 2500,
                'sell_price' => 3500,
                'initial_stock' => 20,
                'is_active' => true,
            ])
            ->assertCreated();

        $newId = (int) $created->json('data.id');

        // Delta pull langsung memakai server_time dari initial pull (bahkan jika offset +07:00)
        $delta = $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Device-ID', $deviceId)
            ->getJson('/api/v1/sync/pull?since=' . urlencode($serverTime))
            ->assertOk()
            ->assertJsonPath('sync_type', 'delta');

        $deltaIds = collect($delta->json('products'))->pluck('id')->all();
        $this->assertContains($newId, $deltaIds);
    }
}
