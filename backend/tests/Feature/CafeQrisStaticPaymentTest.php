<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\Payment;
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
use Tests\TestCase;

class CafeQrisStaticPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Store $storeA;
    private Branch $branchA;
    private User $ownerA;
    private User $cashierA;
    private Product $latteA;
    private DiningTable $tableA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');

        $this->tenantA = Tenant::create([
            'code' => 'QRIS-CAFE-A',
            'name' => 'Coffee Shop Berkah',
            'owner_email' => 'owner@berkah.test',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $this->storeA = Store::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Coffee Shop Berkah',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);
        $this->branchA = Branch::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'MAIN-A',
            'name' => 'Cabang Utama',
            'is_main' => true,
        ]);

        $this->ownerA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Owner Berkah',
            'email' => 'owner@berkah.test',
            'password' => 'Password#123',
        ]);
        $this->ownerA->roles()->sync([Role::where('name', 'owner')->firstOrFail()->id]);

        $this->cashierA = User::create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Kasir Berkah',
            'email' => 'kasir@berkah.test',
            'password' => 'Password#123',
        ]);
        $this->cashierA->roles()->sync([Role::where('name', 'cashier')->firstOrFail()->id]);

        PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'cash',
            'name' => 'Tunai',
            'type' => 'cash',
            'requires_online' => false,
            'sort_order' => 1,
        ]);
        PaymentMethod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'store_id' => $this->storeA->id,
            'code' => 'qris_dynamic',
            'name' => 'QRIS',
            'type' => 'qris',
            'requires_online' => true,
            'sort_order' => 2,
        ]);

        $cup = Unit::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Cup',
            'short_name' => 'cup',
        ]);
        $this->latteA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'base_unit_id' => $cup->id,
            'type' => 'standard',
            'sku' => 'LATTE-QRIS',
            'name' => 'Es Kopi Susu Gula Aren',
            'cost_price' => 10000,
            'sell_price' => 22500,
            'track_stock' => true,
            'is_active' => true,
        ]);
        Stock::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA->id,
            'product_id' => $this->latteA->id,
            'quantity' => 25,
        ]);

        $this->tableA = DiningTable::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'branch_id' => $this->branchA->id,
            'code' => 'M-01',
            'name' => 'Meja Bundar',
            'area' => 'Indoor',
            'capacity' => 4,
            'status' => 'available',
        ]);

        $this->actingAs($this->ownerA, 'sanctum')
            ->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'])
            ->assertOk();

        $this->app['auth']->forgetGuards();
    }

    private function enableQrisForStoreA(): void
    {
        $qrisFile = UploadedFile::fake()->image('qris-toko.png', 400, 400);

        $this->actingAs($this->ownerA, 'sanctum')
            ->post('/api/v1/store/qris', ['qris_image' => $qrisFile], ['Accept' => 'application/json'])
            ->assertOk();

        $this->actingAs($this->ownerA, 'sanctum')
            ->putJson('/api/v1/settings/store', [
                'store' => [
                    'self_order_qris_enabled' => true,
                    'qris_merchant_name' => 'COFFEE SHOP BERKAH',
                    'qris_instructions' => 'Pastikan nominal sesuai total tagihan, lalu unggah bukti bayar.',
                ],
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
    }

    public function test_owner_can_upload_replace_delete_qris_and_non_enabled_qris_order_is_rejected(): void
    {
        // Awalnya QRIS nonaktif -> menu publik qris_enabled = false, order (eksplisit qris_static maupun default) ditolak 422
        $this->getJson("/api/v1/public/menu/{$this->tableA->qr_token}")
            ->assertOk()
            ->assertJsonPath('data.payment_config.qris_enabled', false)
            ->assertJsonPath('data.payment_config.qris_image_url', null);

        $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'payment_choice' => 'qris_static',
            'items' => [['product_id' => $this->latteA->id, 'qty' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_choice']);

        $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'items' => [['product_id' => $this->latteA->id, 'qty' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_choice']);

        // Opsi cashier selalu ditolak 422
        $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'payment_choice' => 'cashier',
            'items' => [['product_id' => $this->latteA->id, 'qty' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_choice']);

        // Kasir tidak boleh upload QRIS toko (403)
        $this->actingAs($this->cashierA, 'sanctum')
            ->post('/api/v1/store/qris', [
                'qris_image' => UploadedFile::fake()->image('qris.png', 200, 200),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        // Owner ditolak jika unggah file bukan gambar (422)
        $this->actingAs($this->ownerA, 'sanctum')
            ->post('/api/v1/store/qris', [
                'qris_image' => UploadedFile::fake()->create('fake.pdf', 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // Owner unggah QRIS pertama
        $up1 = $this->actingAs($this->ownerA, 'sanctum')
            ->post('/api/v1/store/qris', [
                'qris_image' => UploadedFile::fake()->image('qris-1.png', 300, 300),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $path1 = (string) $up1->json('store.qris_image_path');
        Storage::disk('public')->assertExists($path1);

        // Aktifkan toggle + merchant name
        $this->actingAs($this->ownerA, 'sanctum')
            ->putJson('/api/v1/settings/store', [
                'store' => [
                    'self_order_qris_enabled' => true,
                    'qris_merchant_name' => 'COFFEE SHOP BERKAH',
                    'qris_instructions' => 'Scan dan upload bukti transfer.',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('store.self_order_qris_enabled', true);

        // Ganti gambar QRIS -> file lama terhapus dari disk public
        $up2 = $this->actingAs($this->ownerA, 'sanctum')
            ->post('/api/v1/store/qris', [
                'qris_image' => UploadedFile::fake()->image('qris-2.jpg', 300, 300),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $path2 = (string) $up2->json('store.qris_image_path');
        Storage::disk('public')->assertMissing($path1);
        Storage::disk('public')->assertExists($path2);

        $this->app['auth']->forgetGuards();

        // Menu publik sekarang mengembalikan payment_config.qris_enabled = true
        $this->getJson("/api/v1/public/menu/{$this->tableA->qr_token}")
            ->assertOk()
            ->assertJsonPath('data.payment_config.qris_enabled', true)
            ->assertJsonPath('data.payment_config.qris_merchant_name', 'COFFEE SHOP BERKAH')
            ->assertJsonPath('data.payment_config.qris_image_url', '/storage/' . $path2);

        // Meskipun QRIS aktif, payment_choice = cashier TETAP ditolak 422
        $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'payment_choice' => 'cashier',
            'items' => [['product_id' => $this->latteA->id, 'qty' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_choice']);

        // Hapus gambar QRIS -> file terhapus & toggle otomatis nonaktif
        $this->actingAs($this->ownerA, 'sanctum')
            ->deleteJson('/api/v1/store/qris')
            ->assertOk()
            ->assertJsonPath('store.qris_image_path', null)
            ->assertJsonPath('store.self_order_qris_enabled', false);

        Storage::disk('public')->assertMissing($path2);
    }

    public function test_qris_order_stays_out_of_kds_until_cashier_verifies_and_prevents_double_verification(): void
    {
        $this->enableQrisForStoreA();

        // Kasir membuka shift aktif agar kita juga memverifikasi integrasi omzet Non-Tunai QRIS
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 100000])
            ->assertCreated();
        $this->app['auth']->forgetGuards();

        // 1. Pelanggan buat pesanan QRIS Statis (2 x 22.500 = 45.000)
        $orderRes = $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'customer_name' => 'Rina Putri',
            'notes' => 'Less ice',
            'payment_choice' => 'qris_static',
            'items' => [
                ['product_id' => $this->latteA->id, 'qty' => 2, 'item_notes' => 'Gula sedikit'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.payment_choice', 'qris_static')
            ->assertJsonPath('data.payment_verification_status', 'waiting_proof')
            ->assertJsonPath('data.kitchen_status', null);

        $publicToken = (string) $orderRes->json('data.public_order_token');
        $txId = (int) $orderRes->json('data.transaction_id');
        $this->assertGreaterThanOrEqual(32, strlen($publicToken));
        $this->assertEquals(45000.0, (float) $orderRes->json('data.grand_total'));

        // Saat waiting_proof: TIDAK BOLEH muncul di Dapur (KDS) dan meja masih available
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertSame('available', $this->tableA->fresh()->status);

        $this->app['auth']->forgetGuards();

        // 2. Upload bukti bayar non-gambar ditolak 422
        $this->post("/api/v1/public/orders/{$publicToken}/payment-proof", [
            'proof_image' => UploadedFile::fake()->create('malware.txt', 10, 'text/plain'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 3. Upload bukti bayar gambar valid -> status jadi pending_verification
        $proofRes = $this->post("/api/v1/public/orders/{$publicToken}/payment-proof", [
            'proof_image' => UploadedFile::fake()->image('bukti-bca.jpg', 600, 800),
            'sender_name' => 'Rina - BCA',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'pending_verification')
            ->assertJsonPath('data.payment_sender_name', 'Rina - BCA')
            ->assertJsonPath('data.kitchen_status', null);

        $this->assertNotEmpty($proofRes->json('data.payment_proof_url'));

        // Saat pending_verification: TETAP TIDAK BOLEH muncul di Dapur (KDS)
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Daftar verifikasi kasir menampilkan 1 antrean pending + badge meja = 1
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/payment-verifications')
            ->assertOk()
            ->assertJsonPath('pending_count', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $txId)
            ->assertJsonPath('data.0.payment_sender_name', 'Rina - BCA');

        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/tables')
            ->assertOk()
            ->assertJsonPath('data.0.pending_qris_count', 1);

        // 4. Kasir klik Konfirmasi Lunas -> transaksi lunas, QRIS tercatat, stok berkurang, meja jadi occupied, masuk KDS
        $verifyRes = $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/verify-payment")
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'verified')
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.kitchen_status', 'queued');

        $this->assertNotEmpty($verifyRes->json('data.ticket_number'));

        // Double-approve pada pesanan yang sama WAJIB ditolak 422
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/verify-payment")
            ->assertStatus(422);

        // Verifikasi pencatatan Payment QRIS (tepat 1 record) & stok berkurang dari 25 -> 23
        $this->assertSame(1, Payment::withoutGlobalScopes()->where('transaction_id', $txId)->count());
        $payment = Payment::withoutGlobalScopes()->where('transaction_id', $txId)->firstOrFail();
        $this->assertSame('qris', $payment->method_type);
        $this->assertSame('qris_static', $payment->method_code);
        $this->assertEquals(45000.0, (float) $payment->amount);

        $this->assertEquals(
            23.0,
            (float) Stock::withoutGlobalScopes()
                ->where('branch_id', $this->branchA->id)
                ->where('product_id', $this->latteA->id)
                ->value('quantity')
        );

        // Meja sekarang Terisi (occupied), dan pesanan langsung muncul di Dapur (KDS)!
        $this->assertSame('occupied', $this->tableA->fresh()->status);
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_name', 'Rina Putri');

        // Shift kasir aktif mencatat Rp 45.000 di Non-Tunai QRIS tanpa menambah kas laci tunai (tetap Rp 100.000)
        $shiftRes = $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/cash-sessions/active')
            ->assertOk();
        $this->assertEquals(100000.0, (float) $shiftRes->json('data.expected_cash'));
        $this->assertEquals(45000.0, (float) $shiftRes->json('data.summary.non_cash_breakdown.qris_total'));

        // Endpoint status publik kini menampilkan verified + status KDS tanpa membocorkan data internal
        $this->app['auth']->forgetGuards();
        $statusRes = $this->getJson("/api/v1/public/orders/{$publicToken}/status")
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'verified')
            ->assertJsonPath('data.kitchen_status', 'queued');
        $this->assertNotEmpty($statusRes->json('data.queue_number'));
        $this->assertArrayNotHasKey('tenant_id', $statusRes->json('data'));
        $this->assertArrayNotHasKey('cashier_id', $statusRes->json('data'));
    }

    public function test_reject_payment_keeps_order_out_of_kds_allows_reupload_and_blocks_switch_to_cashier(): void
    {
        $this->enableQrisForStoreA();

        $orderRes = $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'customer_name' => 'Andi',
            'payment_choice' => 'qris_static',
            'items' => [['product_id' => $this->latteA->id, 'qty' => 1]],
        ])->assertCreated();

        $publicToken = (string) $orderRes->json('data.public_order_token');
        $txId = (int) $orderRes->json('data.transaction_id');

        // Upload bukti pertama
        $this->post("/api/v1/public/orders/{$publicToken}/payment-proof", [
            'proof_image' => UploadedFile::fake()->image('bukti-salah.png', 300, 300),
            'sender_name' => 'Andi DANA',
        ], ['Accept' => 'application/json'])->assertOk();

        $oldProofPath = Transaction::withoutGlobalScopes()->whereKey($txId)->value('payment_proof_path');
        Storage::disk('public')->assertExists($oldProofPath);

        // Kasir menolak pembayaran dengan alasan jelas
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/reject-payment", [
                'reason' => 'Nominal transfer kurang Rp 5.000',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'rejected')
            ->assertJsonPath('data.payment_rejection_reason', 'Nominal transfer kurang Rp 5.000');

        // Pesanan ditolak TETAP tidak muncul di Dapur (KDS)
        $this->actingAs($this->cashierA, 'sanctum')
            ->getJson('/api/v1/modules/cafe/kitchen-tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Endpoint switch-to-cashier sudah dihapus (404) agar tidak ada celah pindah ke bayar di kasir
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/public/orders/{$publicToken}/switch-to-cashier")
            ->assertNotFound();

        // Pelanggan melihat status rejected & alasan penolakan
        $this->getJson("/api/v1/public/orders/{$publicToken}/status")
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'rejected')
            ->assertJsonPath('data.payment_rejection_reason', 'Nominal transfer kurang Rp 5.000');

        // Pelanggan mengunggah ulang bukti baru -> status kembali pending_verification & file lama terhapus
        $this->post("/api/v1/public/orders/{$publicToken}/payment-proof", [
            'proof_image' => UploadedFile::fake()->image('bukti-benar.png', 300, 300),
            'sender_name' => 'Andi BCA',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'pending_verification')
            ->assertJsonPath('data.payment_rejection_reason', null);

        Storage::disk('public')->assertMissing($oldProofPath);

        // Setelah bukti ulang diverifikasi kasir (dengan shift terbuka) -> baru masuk KDS & meja occupied
        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson('/api/v1/cash-sessions/open', ['opening_cash' => 150000])
            ->assertCreated();

        $this->actingAs($this->cashierA, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txId}/verify-payment")
            ->assertOk()
            ->assertJsonPath('data.payment_verification_status', 'verified')
            ->assertJsonPath('data.kitchen_status', 'queued');

        $this->assertSame('occupied', $this->tableA->fresh()->status);
        $this->assertSame(1, KitchenTicket::withoutGlobalScopes()->where('transaction_id', $txId)->count());
    }

    public function test_multi_tenant_isolation_blocks_cross_tenant_verification_and_listing(): void
    {
        $this->enableQrisForStoreA();

        // Buat pesanan QRIS di Tenant A + upload bukti
        $orderRes = $this->postJson("/api/v1/public/menu/{$this->tableA->qr_token}/orders", [
            'customer_name' => 'Tamu Tenant A',
            'payment_choice' => 'qris_static',
            'items' => [['product_id' => $this->latteA->id, 'qty' => 1]],
        ])->assertCreated();

        $txAId = (int) $orderRes->json('data.transaction_id');
        $tokenA = (string) $orderRes->json('data.public_order_token');

        $this->post("/api/v1/public/orders/{$tokenA}/payment-proof", [
            'proof_image' => UploadedFile::fake()->image('proof-a.png', 200, 200),
        ], ['Accept' => 'application/json'])->assertOk();

        // Buat Tenant B dengan modul cafe aktif
        $tenantB = Tenant::create([
            'code' => 'QRIS-CAFE-B',
            'name' => 'Cafe Tenant B',
            'owner_email' => 'owner@cafeb.test',
            'business_type' => 'cafe_restaurant',
            'status' => 'active',
        ]);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'name' => 'Cafe B']);
        $branchB = Branch::create(['tenant_id' => $tenantB->id, 'store_id' => $storeB->id, 'code' => 'MAIN-B', 'name' => 'Main B', 'is_main' => true]);
        $ownerB = User::create([
            'tenant_id' => $tenantB->id,
            'store_id' => $storeB->id,
            'branch_id' => $branchB->id,
            'name' => 'Owner B',
            'email' => 'owner@cafeb.test',
            'password' => 'Password#123',
        ]);
        $ownerB->roles()->sync([Role::where('name', 'owner')->firstOrFail()->id]);

        $this->actingAs($ownerB, 'sanctum')
            ->postJson('/api/v1/settings/business-preset', ['preset' => 'cafe_restaurant'])
            ->assertOk();

        // Tenant B tidak boleh melihat daftar verifikasi Tenant A
        $this->actingAs($ownerB, 'sanctum')
            ->getJson('/api/v1/modules/cafe/payment-verifications')
            ->assertOk()
            ->assertJsonPath('pending_count', 0)
            ->assertJsonCount(0, 'data');

        // Tenant B tidak boleh verify atau reject pesanan Tenant A (404 Route Model Binding per tenant)
        $this->actingAs($ownerB, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txAId}/verify-payment")
            ->assertNotFound();

        $this->actingAs($ownerB, 'sanctum')
            ->postJson("/api/v1/modules/cafe/orders/{$txAId}/reject-payment", ['reason' => 'Akses ilegal'])
            ->assertNotFound();
    }
}
