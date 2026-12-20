<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashSession;
use App\Models\DiningTable;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashSessionPosGuardTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch1;
    private Branch $branch2;
    private User $owner;
    private User $cashierA;
    private User $cashierB;
    private PaymentMethod $cashMethod;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'GUARD-01',
            'name' => 'Toko Shift Wajib',
            'owner_email' => 'owner@shiftwajib.test',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Toko Shift Wajib',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);
        $this->branch1 = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'CAB-01',
            'name' => 'Cabang Pusat',
            'is_main' => true,
        ]);
        $this->branch2 = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'CAB-02',
            'name' => 'Cabang Selatan',
            'is_main' => false,
        ]);

        $ownerRole = Role::where('name', 'owner')->firstOrFail()->id;
        $cashierRole = Role::where('name', 'cashier')->firstOrFail()->id;

        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'name' => 'Owner Shift',
            'email' => 'owner@shiftwajib.test',
            'password' => 'Password#123',
        ]);
        $this->owner->roles()->sync([$ownerRole]);

        $this->cashierA = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'name' => 'Kasir A',
            'email' => 'kasira@shiftwajib.test',
            'password' => 'Password#123',
        ]);
        $this->cashierA->roles()->sync([$cashierRole]);

        $this->cashierB = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch1->id,
            'name' => 'Kasir B',
            'email' => 'kasirb@shiftwajib.test',
            'password' => 'Password#123',
        ]);
        $this->cashierB->roles()->sync([$cashierRole]);

        $this->cashMethod = PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
            'sort_order' => 1,
        ]);

        $unit = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pcs',
            'short_name' => 'pcs',
        ]);

        $this->product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'base_unit_id' => $unit->id,
            'type' => 'standard',
            'sku' => 'KOPI-01',
            'name' => 'Kopi Susu',
            'cost_price' => 10000,
            'sell_price' => 25000,
            'track_stock' => true,
            'is_active' => true,
        ]);

        foreach ([$this->branch1->id, $this->branch2->id] as $branchId) {
            Stock::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenant->id,
                'branch_id' => $branchId,
                'product_id' => $this->product->id,
                'quantity' => 50,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function checkoutPayload(array $overrides = []): array
    {
        return array_merge([
            'status' => 'completed',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
            'payments' => [
                ['payment_method_id' => $this->cashMethod->id, 'amount' => 25000],
            ],
        ], $overrides);
    }

    public function test_open_shift_rejects_zero_negative_or_empty_opening_cash_and_duplicate_open(): void
    {
        $this->actingAs($this->cashierA, 'sanctum');

        $this->postJson('/api/v1/cash-sessions/open', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['opening_cash']);

        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['opening_cash']);

        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => -15000])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['opening_cash']);

        // Valid opening cash > 0
        $openRes = $this->postJson('/api/v1/cash-sessions/open', [
            'opening_cash' => 300000,
            'notes' => 'Shift Pagi',
        ])
            ->assertCreated()
            ->assertJsonStructure([
                'data' => ['id', 'session_number', 'shift_number', 'opening_cash', 'opened_at', 'user_id', 'branch_id'],
            ])
            ->assertJsonPath('data.user_id', $this->cashierA->id)
            ->assertJsonPath('data.branch_id', $this->branch1->id);

        $this->assertEquals(300000.0, (float) $openRes->json('data.opening_cash'));
        $this->assertSame($openRes->json('data.session_number'), $openRes->json('data.shift_number'));

        // Membuka shift kedua bersamaan di cabang yang sama ditolak 422
        $this->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertStatus(422);
    }

    public function test_pos_checkout_requires_open_shift_and_blocks_again_after_close(): void
    {
        // 1. Tanpa shift terbuka -> checkout & hold ditolak 422 dengan CASH_SESSION_REQUIRED
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/transactions', $this->checkoutPayload())
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'status' => 'held',
                'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        // 2. Buka shift dengan modal awal valid
        $shiftRes = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 500000])
            ->assertCreated();
        $shiftId = (int) $shiftRes->json('data.id');

        // 3. Checkout berhasil dan otomatis tertaut ke cash_session_id aktif
        $txRes = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/transactions', $this->checkoutPayload())
            ->assertCreated()
            ->assertJsonPath('data.cash_session_id', $shiftId);

        $this->assertSame($shiftId, (int) $txRes->json('data.cash_session_id'));

        // 4. Tutup shift -> checkout berikutnya wajib ditolak kembali dengan CASH_SESSION_REQUIRED
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/cash-sessions/{$shiftId}/close", ['actual_cash' => 525000])
            ->assertOk();

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/transactions', $this->checkoutPayload())
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');
    }

    public function test_open_shift_is_strictly_isolated_per_cashier_and_branch(): void
    {
        // Kasir A membuka shift di Cabang 1
        $shiftA = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 400000])
            ->assertCreated();
        $shiftAId = (int) $shiftA->json('data.id');

        // Kasir B di Cabang 1 TIDAK BOLEH checkout (meski mencoba spoof cash_session_id milik Kasir A)
        $this->actingAs($this->cashierB, 'sanctum')
            ->postJson('/api/v1/transactions', $this->checkoutPayload([
                'cash_session_id' => $shiftAId,
            ]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        // Owner (akses multi-cabang) membuka shift di Cabang 1 -> TIDAK BOLEH checkout di Cabang 2 tanpa membuka shift di Cabang 2
        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Branch-ID', (string) $this->branch1->id)
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 300000])
            ->assertCreated();

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Branch-ID', (string) $this->branch2->id)
            ->postJson('/api/v1/transactions', $this->checkoutPayload())
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        // Begitu Owner membuka shift di Cabang 2 -> checkout di Cabang 2 sukses dan tertaut ke shift Cabang 2
        $shiftBranch2 = $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Branch-ID', (string) $this->branch2->id)
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 250000])
            ->assertCreated();
        $shiftBranch2Id = (int) $shiftBranch2->json('data.id');

        $this->actingAs($this->owner, 'sanctum')
            ->withHeader('X-Branch-ID', (string) $this->branch2->id)
            ->postJson('/api/v1/transactions', $this->checkoutPayload())
            ->assertCreated()
            ->assertJsonPath('data.cash_session_id', $shiftBranch2Id);
    }

    public function test_cafe_qris_verify_payment_requires_open_shift_and_links_non_cash_revenue(): void
    {
        Storage::fake('public');

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'])
            ->assertOk();

        $this->store->update([
            'self_order_qris_enabled' => true,
            'qris_image_path' => "store-qris/tenant-{$this->tenant->id}/qris.png",
            'qris_merchant_name' => 'TOKO SHIFT WAJIB',
        ]);
        Storage::disk('public')->put($this->store->qris_image_path, 'fake-png');

        $table = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch1->id,
            'code' => 'M-01',
            'name' => 'Meja 01',
            'area' => 'Indoor',
            'capacity' => 4,
            'status' => 'available',
        ]);

        $this->app['auth']->forgetGuards();

        $orderRes = $this->postJson("/api/v1/public/menu/{$table->qr_token}/orders", [
            'customer_name' => 'Siti',
            'payment_choice' => 'qris_static',
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
        ])->assertCreated();

        $txId = (int) $orderRes->json('data.transaction_id');
        $publicToken = (string) $orderRes->json('data.public_order_token');

        $this->post("/api/v1/public/orders/{$publicToken}/payment-proof", [
            'proof_image' => UploadedFile::fake()->image('bukti.jpg', 300, 300),
            'sender_name' => 'Siti OVO',
        ], ['Accept' => 'application/json'])->assertOk();

        // Kasir A belum buka shift -> verify-payment WAJIB ditolak 422 + CASH_SESSION_REQUIRED
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/verify-payment")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'CASH_SESSION_REQUIRED');

        // Kasir A buka shift -> verify-payment sukses & tercatat di non_cash_breakdown shift tersebut
        $shiftRes = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 200000])
            ->assertCreated();
        $shiftId = (int) $shiftRes->json('data.id');

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/verify-payment")
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'verified');

        $this->assertSame($shiftId, (int) Transaction::withoutGlobalScopes()->whereKey($txId)->value('cash_session_id'));

        $activeShift = $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/cash-sessions/active')
            ->assertOk();
        $this->assertEquals(50000.0, (float) $activeShift->json('data.summary.non_cash_breakdown.qris_total'));
    }

    public function test_offline_sync_push_remains_compatible_with_closed_or_missing_shift(): void
    {
        // Kasir A buka shift lalu tutup shift sebelum data offline tersinkronisasi
        $shiftRes = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 150000])
            ->assertCreated();
        $closedShiftId = (int) $shiftRes->json('data.id');

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/cash-sessions/{$closedShiftId}/close", ['actual_cash' => 150000])
            ->assertOk();

        $uuidWithShift = (string) Str::uuid();
        $uuidWithoutShift = (string) Str::uuid();

        $syncRes = $this->actingAs($this->cashierA, 'sanctum')
            ->withHeader('X-Device-ID', 'offline-pos-device-01')
            ->postJson('/api/v1/sync/push', [
                'device_name' => 'Tablet Kasir Offline',
                'items' => [
                    [
                        'client_uuid' => $uuidWithShift,
                        'idempotency_key' => (string) Str::uuid(),
                        'entity_type' => 'transaction',
                        'created_offline_at' => now()->subMinutes(10)->toIso8601String(),
                        'payload' => $this->checkoutPayload(['cash_session_id' => $closedShiftId]),
                    ],
                    [
                        'client_uuid' => $uuidWithoutShift,
                        'idempotency_key' => (string) Str::uuid(),
                        'entity_type' => 'transaction',
                        'created_offline_at' => now()->subMinutes(5)->toIso8601String(),
                        'payload' => $this->checkoutPayload(),
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('summary.synced', 2)
            ->assertJsonPath('summary.failed', 0);

        $this->assertSame(
            $closedShiftId,
            (int) Transaction::withoutGlobalScopes()->where('uuid', $uuidWithShift)->value('cash_session_id')
        );
        $this->assertNull(
            Transaction::withoutGlobalScopes()->where('uuid', $uuidWithoutShift)->value('cash_session_id')
        );
        $this->assertCount(2, $syncRes->json('results'));
        $this->assertSame('closed', CashSession::withoutGlobalScopes()->whereKey($closedShiftId)->value('status'));
    }
}
