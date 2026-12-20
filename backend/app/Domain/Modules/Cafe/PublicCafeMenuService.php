<?php

namespace App\Domain\Modules\Cafe;

use App\Domain\Audit\AuditService;
use App\Domain\Pos\TaxDiscountCalculator;
use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Models\Branch;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PublicCafeMenuService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StoreSettingService $storeSettings,
        private readonly TaxDiscountCalculator $calculator,
        private readonly AuditService $audit
    ) {}

    /**
     * Mengambil katalog menu digital publik & informasi toko/cabang/meja berdasarkan qr_token.
     * Tenant & cabang di-resolve EKSKLUSIF dari qr_token di database.
     *
     * @return array<string, mixed>
     */
    public function getMenuByQrToken(string $qrToken): array
    {
        try {
            [$table, $tenant, $store, $branch, $storeConfig] = $this->resolveActiveTableContext($qrToken);
            $settings = $storeConfig['settings'];

            $categories = Category::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'icon']);

            $modifiers = ProductModifier::where('is_active', true)
                ->orderBy('group_name')
                ->orderBy('name')
                ->get(['id', 'product_id', 'group_name', 'name', 'price'])
                ->map(fn (ProductModifier $m) => [
                    'id' => $m->id,
                    'product_id' => $m->product_id,
                    'group_name' => $m->group_name,
                    'name' => $m->name,
                    'price' => round((float) $m->price, 2),
                ])
                ->values();

            $products = Product::with([
                'category:id,name',
                'baseUnit:id,name,short_name',
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('name'),
                'stocks' => fn ($q) => $q->where('branch_id', $branch->id),
            ])
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(fn (Product $product) => $this->formatPublicProduct($product))
                ->values();

            $hasActiveOrder = $table->active_transaction_id !== null
                && Transaction::whereKey($table->active_transaction_id)
                    ->where('status', 'held')
                    ->exists();

            return [
                'store' => [
                    'name' => $store->name,
                    'address' => $branch->address ?: $store->address,
                    'phone' => $branch->phone ?: $store->phone,
                    'currency' => $store->currency ?: 'IDR',
                    'logo_url' => $store->logo_url,
                    'tax' => [
                        'enabled' => (bool) ($settings['tax']['enabled'] ?? false),
                        'rate_percent' => round((float) ($settings['tax']['rate_percent'] ?? 0), 2),
                        'inclusive' => (bool) ($settings['tax']['inclusive'] ?? false),
                        'label' => (string) ($settings['tax']['label'] ?? 'PPN'),
                    ],
                ],
                'branch' => [
                    'id' => $branch->id,
                    'code' => $branch->code,
                    'name' => $branch->name,
                    'address' => $branch->address,
                    'phone' => $branch->phone,
                ],
                'table' => [
                    'code' => $table->code,
                    'name' => $table->name,
                    'area' => $table->area,
                    'capacity' => $table->capacity,
                    'status' => $table->status,
                    'has_active_order' => $hasActiveOrder,
                ],
                'payment_config' => $this->formatPaymentConfig($store),
                'categories' => $categories,
                'modifiers' => $modifiers,
                'products' => $products,
            ];
        } finally {
            $this->context->clear();
        }
    }

    /**
     * Memproses self-order pelanggan via QR meja (khusus pembayaran QRIS Statis).
     * Seluruh harga, subtotal, dan pajak dihitung ulang 100% di sisi server dari database.
     * Pesanan masuk dengan status waiting_proof dan tidak pernah langsung masuk ke Dapur (KDS)
     * sebelum kasir mengonfirmasi pembayaran (verify-payment).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function placeOrderByQrToken(string $qrToken, array $payload): array
    {
        try {
            [$resolvedTable, $tenant, $store, $branch, $storeConfig] = $this->resolveActiveTableContext($qrToken);
            $settings = $storeConfig['settings'];

            return DB::transaction(function () use ($resolvedTable, $tenant, $store, $branch, $settings, $payload) {
                /** @var DiningTable $table */
                $table = DiningTable::whereKey($resolvedTable->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (!$table) {
                    throw new NotFoundHttpException('QR Code meja tidak valid atau sudah tidak berlaku.');
                }

                $rawChoice = $payload['payment_choice'] ?? null;
                $paymentChoice = ($rawChoice === null || $rawChoice === '') ? 'qris_static' : (string) $rawChoice;

                if ($paymentChoice !== 'qris_static') {
                    throw ValidationException::withMessages([
                        'payment_choice' => ['Pemesanan meja hanya mendukung pembayaran via QRIS.'],
                    ]);
                }

                if (!($store->self_order_qris_enabled && !empty($store->qris_image_path))) {
                    throw ValidationException::withMessages([
                        'payment_choice' => ['Pembayaran QRIS belum diaktifkan oleh toko.'],
                    ]);
                }

                $normalizedItems = $this->normalizePublicItems($payload['items'] ?? []);

                // Hitung ulang harga & validasi kepemilikan produk/varian/modifier dalam tenant ini
                $newCalc = $this->calculator->calculate(
                    $normalizedItems,
                    ['type' => 'none', 'value' => 0],
                    $settings['tax']
                );

                // Validasi stok tersedia di cabang (memperhitungkan open bill meja internal jika ada)
                /** @var Transaction|null $existingOpenBill */
                $existingOpenBill = null;
                if ($table->active_transaction_id !== null) {
                    $existingOpenBill = Transaction::with('items')
                        ->whereKey($table->active_transaction_id)
                        ->where('branch_id', $branch->id)
                        ->where('status', 'held')
                        ->first();
                }

                $this->assertStockAvailableForOrder($branch->id, $newCalc['items'], $existingOpenBill);

                $customerName = isset($payload['customer_name']) && trim((string) $payload['customer_name']) !== ''
                    ? mb_substr(trim((string) $payload['customer_name']), 0, 120)
                    : null;
                $orderNotes = isset($payload['notes']) && trim((string) $payload['notes']) !== ''
                    ? mb_substr(trim((string) $payload['notes']), 0, 500)
                    : null;

                // Seluruh pesanan publik QRIS Statis dibuat terpisah dengan status waiting_proof (BELUM masuk KDS!)
                $systemCashier = $this->resolveSystemCashier($tenant->id);
                $transaction = $this->createAwaitingQrisOrder(
                    $tenant,
                    $store,
                    $branch,
                    $table,
                    $systemCashier,
                    $newCalc,
                    $customerName,
                    $orderNotes
                );

                $table->refresh();

                $this->audit->log('cafe.public_qr_order_placed', $transaction, null, [
                    'invoice_number' => $transaction->invoice_number,
                    'ticket_number' => null,
                    'dining_table_id' => $table->id,
                    'table_code' => $table->code,
                    'customer_name' => $customerName ?: $transaction->customer_name,
                    'payment_choice' => 'qris_static',
                    'payment_verification_status' => $transaction->payment_verification_status,
                    'order_total' => (float) $newCalc['grand_total'],
                ]);

                return [
                    'order_number' => $transaction->invoice_number,
                    'invoice_number' => $transaction->invoice_number,
                    'public_order_token' => $transaction->public_order_token,
                    'transaction_id' => $transaction->id,
                    'queue_number' => null,
                    'ticket_number' => null,
                    'kitchen_status' => null,
                    'payment_choice' => $transaction->payment_choice,
                    'payment_verification_status' => $transaction->payment_verification_status,
                    'payment_config' => $this->formatPaymentConfig($store),
                    'is_additional_order' => false,
                    'customer_name' => $customerName ?: $transaction->customer_name,
                    'notes' => $orderNotes,
                    'grand_total' => round((float) $newCalc['grand_total'], 2),
                    'table' => [
                        'code' => $table->code,
                        'name' => $table->name,
                        'area' => $table->area,
                        'status' => $table->status,
                    ],
                    'order_summary' => [
                        'items' => collect($newCalc['items'])->map(fn (array $item) => [
                            'product_id' => $item['product_id'],
                            'product_variant_id' => $item['product_variant_id'],
                            'product_name' => $item['product_name'],
                            'variant_name' => $item['variant_name'],
                            'quantity' => (float) $item['quantity'],
                            'unit_name' => $item['unit_name'],
                            'unit_price' => (float) $item['unit_price'],
                            'modifiers' => $item['modifiers'] ?? [],
                            'modifiers_total' => (float) ($item['modifiers_total'] ?? 0),
                            'subtotal' => (float) $item['subtotal'],
                            'notes' => $item['notes'],
                        ])->values()->all(),
                        'subtotal' => (float) $newCalc['subtotal'],
                        'tax_label' => $newCalc['tax_label'],
                        'tax_rate' => (float) $newCalc['tax_rate'],
                        'tax_inclusive' => (bool) $newCalc['tax_inclusive'],
                        'tax_amount' => (float) $newCalc['tax_amount'],
                        'grand_total' => (float) $newCalc['grand_total'],
                    ],
                    'table_bill_total' => round((float) $transaction->grand_total, 2),
                    'created_at' => now()->toIso8601String(),
                ];
            });
        } finally {
            $this->context->clear();
        }
    }

    /**
     * Resolve tenant, store, branch, dan table secara eksklusif dari qr_token.
     *
     * @return array{0: DiningTable, 1: Tenant, 2: Store, 3: Branch, 4: array<string, mixed>}
     */
    private function resolveActiveTableContext(string $qrToken): array
    {
        $cleanToken = trim($qrToken);
        if ($cleanToken === '') {
            throw new NotFoundHttpException('QR Code meja tidak valid atau sudah tidak berlaku. Silakan hubungi staf kami.');
        }

        // Gunakan withoutGlobalScope('tenant') agar SoftDeletingScope tetap aktif!
        $table = DiningTable::withoutGlobalScope('tenant')
            ->where('qr_token', $cleanToken)
            ->where('is_active', true)
            ->first();

        if (!$table) {
            throw new NotFoundHttpException('QR Code meja tidak valid atau sudah tidak berlaku. Silakan hubungi staf kami.');
        }

        $tenant = Tenant::whereKey($table->tenant_id)
            ->where('status', 'active')
            ->first();

        if (!$tenant) {
            throw new NotFoundHttpException('Toko sedang tidak aktif. Silakan hubungi staf kami.');
        }

        $branch = Branch::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->whereKey($table->branch_id)
            ->where('is_active', true)
            ->first();

        if (!$branch) {
            throw new NotFoundHttpException('Cabang tidak aktif atau tidak ditemukan.');
        }

        $store = Store::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->whereKey($branch->store_id)
            ->where('is_active', true)
            ->first();

        if (!$store) {
            throw new NotFoundHttpException('Toko tidak aktif atau tidak ditemukan.');
        }

        $this->context->set($tenant->id, $store->id, $branch->id);

        $storeConfig = $this->storeSettings->getStructuredSettings($store);
        if (empty($storeConfig['settings']['modules']['cafe_restaurant'])) {
            throw new NotFoundHttpException('Layanan menu digital belum diaktifkan untuk toko ini.');
        }

        return [$table, $tenant, $store, $branch, $storeConfig];
    }

    /**
     * Format data produk publik tanpa mengekspos HPP/cost_price.
     *
     * @return array<string, mixed>
     */
    private function formatPublicProduct(Product $product): array
    {
        $isStockTracked = (bool) ($product->track_stock && $product->type !== 'service');
        $stocksByVariant = $product->stocks->keyBy(fn (Stock $s) => $s->product_variant_id ?? 0);

        $variants = $product->variants->map(function ($variant) use ($isStockTracked, $stocksByVariant) {
            $stockQty = $isStockTracked
                ? round((float) ($stocksByVariant->get($variant->id)?->quantity ?? 0), 4)
                : null;

            return [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'name' => $variant->name,
                'attributes' => $variant->attributes,
                'sell_price' => round((float) $variant->sell_price, 2),
                'available_stock' => $stockQty,
                'is_available' => !$isStockTracked || ($stockQty !== null && $stockQty > 0),
            ];
        })->values();

        if ($product->type === 'variant') {
            $availableStock = $isStockTracked
                ? round((float) $variants->sum(fn ($v) => max(0.0, (float) ($v['available_stock'] ?? 0))), 4)
                : null;
            $isAvailable = $variants->isNotEmpty()
                && (!$isStockTracked || $variants->contains(fn ($v) => $v['is_available'] === true));
            $displayPrice = $variants->isNotEmpty()
                ? round((float) $variants->min('sell_price'), 2)
                : round((float) $product->sell_price, 2);
        } else {
            $availableStock = $isStockTracked
                ? round((float) ($stocksByVariant->get(0)?->quantity ?? 0), 4)
                : null;
            $isAvailable = !$isStockTracked || ($availableStock !== null && $availableStock > 0);
            $displayPrice = round((float) $product->sell_price, 2);
        }

        $imageUrl = null;
        if (!empty($product->image_path)) {
            $imageUrl = (str_starts_with($product->image_path, 'http://') || str_starts_with($product->image_path, 'https://'))
                ? $product->image_path
                : '/storage/' . ltrim($product->image_path, '/');
        }

        return [
            'id' => $product->id,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'type' => $product->type,
            'sku' => $product->sku,
            'name' => $product->name,
            'description' => $product->description,
            'image_path' => $product->image_path,
            'image_url' => $imageUrl,
            'sell_price' => $displayPrice,
            'base_unit' => $product->baseUnit
                ? [
                    'id' => $product->baseUnit->id,
                    'name' => $product->baseUnit->name,
                    'short_name' => $product->baseUnit->short_name,
                ]
                : null,
            'track_stock' => $isStockTracked,
            'available_stock' => $availableStock,
            'is_available' => $isAvailable,
            'variants' => $variants,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array<int, array<string, mixed>>
     */
    private function normalizePublicItems(array $rawItems): array
    {
        $normalized = [];

        foreach ($rawItems as $raw) {
            $variantId = !empty($raw['variant_id'])
                ? (int) $raw['variant_id']
                : (!empty($raw['product_variant_id']) ? (int) $raw['product_variant_id'] : null);

            $qty = (float) ($raw['qty'] ?? $raw['quantity'] ?? 0);

            $rawNote = $raw['item_notes'] ?? ($raw['notes'] ?? null);
            $note = is_string($rawNote) && trim($rawNote) !== '' ? mb_substr(trim($rawNote), 0, 255) : null;

            $normalized[] = [
                'product_id' => (int) ($raw['product_id'] ?? 0),
                'product_variant_id' => $variantId,
                'quantity' => $qty,
                'notes' => $note,
                'modifiers' => is_array($raw['modifiers'] ?? null) ? $raw['modifiers'] : [],
                'discount_type' => 'none',
                'discount_value' => 0,
            ];
        }

        return $normalized;
    }

    /**
     * Memastikan stok cabang cukup untuk item yang dipesan pelanggan.
     *
     * @param  array<int, array<string, mixed>>  $computedItems
     */
    private function assertStockAvailableForOrder(int $branchId, array $computedItems, ?Transaction $existingOpenBill): void
    {
        $requested = [];

        foreach ($computedItems as $item) {
            /** @var Product $product */
            $product = $item['product'];
            if (!$product->track_stock || $product->type === 'service') {
                continue;
            }

            $key = $item['product_id'] . ':' . ($item['product_variant_id'] ?? 0);
            if (!isset($requested[$key])) {
                $requested[$key] = [
                    'product_id' => (int) $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'] !== null ? (int) $item['product_variant_id'] : null,
                    'label' => $item['variant_name']
                        ? "{$item['product_name']} ({$item['variant_name']})"
                        : $item['product_name'],
                    'qty' => 0.0,
                ];
            }
            $requested[$key]['qty'] = round($requested[$key]['qty'] + (float) $item['base_quantity'], 4);
        }

        if (empty($requested)) {
            return;
        }

        $alreadyHeld = [];
        if ($existingOpenBill !== null) {
            foreach ($existingOpenBill->items as $heldItem) {
                $key = $heldItem->product_id . ':' . ($heldItem->product_variant_id ?? 0);
                $alreadyHeld[$key] = round(($alreadyHeld[$key] ?? 0.0) + (float) $heldItem->base_quantity, 4);
            }
        }

        foreach ($requested as $key => $entry) {
            $stockRow = Stock::where('branch_id', $branchId)
                ->where('product_id', $entry['product_id'])
                ->when(
                    $entry['product_variant_id'] !== null,
                    fn ($q) => $q->where('product_variant_id', $entry['product_variant_id']),
                    fn ($q) => $q->whereNull('product_variant_id')
                )
                ->first();

            $branchStock = round((float) ($stockRow?->quantity ?? 0), 4);
            $effectiveAvailable = round(max(0.0, $branchStock - ($alreadyHeld[$key] ?? 0.0)), 4);

            if ($effectiveAvailable < $entry['qty']) {
                $displayStock = fmod($effectiveAvailable, 1.0) === 0.0
                    ? (string) (int) $effectiveAvailable
                    : rtrim(rtrim(number_format($effectiveAvailable, 2, '.', ''), '0'), '.');

                throw ValidationException::withMessages([
                    'items' => [
                        $effectiveAvailable <= 0
                            ? "Maaf, menu {$entry['label']} saat ini sedang habis."
                            : "Stok {$entry['label']} tidak mencukupi (tersisa {$displayStock}).",
                    ],
                ]);
            }
        }
    }

    private function resolveSystemCashier(int $tenantId): User
    {
        $owner = User::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', 'owner'))
            ->orderBy('id')
            ->first();

        if ($owner) {
            return $owner;
        }

        $fallback = User::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('id')
            ->first()
            ?? User::where('tenant_id', $tenantId)->orderBy('id')->first();

        if (!$fallback) {
            throw ValidationException::withMessages([
                'table' => ['Toko belum memiliki akun staf aktif untuk memproses pesanan.'],
            ]);
        }

        return $fallback;
    }

    /**
     * Unggah bukti pembayaran QRIS statis oleh pelanggan menggunakan public_order_token.
     *
     * @return array<string, mixed>
     */
    public function uploadPaymentProof(string $publicOrderToken, UploadedFile $proofImage, ?string $senderName = null): array
    {
        try {
            [$resolvedTx, $store] = $this->resolvePublicOrderContext($publicOrderToken);

            return DB::transaction(function () use ($resolvedTx, $store, $proofImage, $senderName) {
                /** @var Transaction $locked */
                $locked = Transaction::with(['diningTable', 'items', 'kitchenTickets'])
                    ->whereKey($resolvedTx->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->payment_choice !== 'qris_static') {
                    throw ValidationException::withMessages([
                        'order' => ['Pesanan ini tidak menggunakan pembayaran QRIS Statis.'],
                    ]);
                }

                if (!in_array($locked->payment_verification_status, ['waiting_proof', 'rejected'], true)) {
                    throw ValidationException::withMessages([
                        'order' => $locked->payment_verification_status === 'verified'
                            ? ['Pembayaran pesanan ini sudah dikonfirmasi lunas.']
                            : ['Bukti pembayaran sudah dikirim dan sedang menunggu verifikasi kasir.'],
                    ]);
                }

                $oldPath = $locked->payment_proof_path;
                $extension = strtolower($proofImage->getClientOriginalExtension() ?: $proofImage->extension() ?: 'jpg');
                $directory = "payment-proofs/tenant-{$locked->tenant_id}";
                $filename = (string) Str::uuid() . '.' . $extension;
                $storedPath = $proofImage->storeAs($directory, $filename, 'public');

                $cleanSender = is_string($senderName) && trim($senderName) !== ''
                    ? mb_substr(trim($senderName), 0, 100)
                    : $locked->payment_sender_name;

                $locked->update([
                    'payment_proof_path' => $storedPath,
                    'payment_sender_name' => $cleanSender,
                    'payment_verification_status' => 'pending_verification',
                    'payment_rejection_reason' => null,
                ]);

                if (
                    $oldPath
                    && $oldPath !== $storedPath
                    && !str_starts_with($oldPath, 'http://')
                    && !str_starts_with($oldPath, 'https://')
                    && Storage::disk('public')->exists($oldPath)
                ) {
                    Storage::disk('public')->delete($oldPath);
                }

                $this->audit->log('cafe.qris_proof_uploaded', $locked, null, [
                    'invoice_number' => $locked->invoice_number,
                    'sender_name' => $cleanSender,
                    'payment_verification_status' => 'pending_verification',
                ]);

                return $this->formatPublicOrderStatus($locked->fresh(['diningTable', 'items', 'kitchenTickets']), $store);
            });
        } finally {
            $this->context->clear();
        }
    }

    /**
     * Mengambil status pesanan publik untuk live polling pelanggan tanpa membocorkan data internal.
     *
     * @return array<string, mixed>
     */
    public function getPublicOrderStatus(string $publicOrderToken): array
    {
        try {
            [$tx, $store] = $this->resolvePublicOrderContext($publicOrderToken);
            $tx->load(['diningTable:id,code,name,area,status', 'items', 'kitchenTickets']);

            return $this->formatPublicOrderStatus($tx, $store);
        } finally {
            $this->context->clear();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPaymentConfig(Store $store): array
    {
        $enabled = (bool) ($store->self_order_qris_enabled && !empty($store->qris_image_path));

        return [
            'qris_enabled' => $enabled,
            'qris_image_url' => $enabled ? $store->qris_image_url : null,
            'qris_merchant_name' => $store->qris_merchant_name ?: $store->name,
            'qris_instructions' => $store->qris_instructions,
        ];
    }

    /**
     * Membuat transaksi self-order QRIS statis (status held, payment_verification_status = waiting_proof)
     * tanpa membuat tiket KDS dan tanpa mengunci open bill meja.
     *
     * @param  array<string, mixed>  $calc
     */
    private function createAwaitingQrisOrder(
        Tenant $tenant,
        Store $store,
        Branch $branch,
        DiningTable $table,
        User $systemCashier,
        array $calc,
        ?string $customerName,
        ?string $orderNotes
    ): Transaction {
        $invoiceNumber = $this->generatePublicInvoiceNumber($tenant->id);

        $transaction = Transaction::create([
            'public_order_token' => Transaction::generateUniquePublicOrderToken(),
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'cashier_id' => $systemCashier->id,
            'customer_id' => null,
            'customer_name' => $customerName,
            'cash_session_id' => null,
            'invoice_number' => $invoiceNumber,
            'status' => 'held',
            'order_type' => 'dine_in',
            'dining_table_id' => $table->id,
            'kitchen_status' => null,
            'payment_choice' => 'qris_static',
            'payment_verification_status' => 'waiting_proof',
            'subtotal' => $calc['subtotal'],
            'item_discount_total' => $calc['item_discount_total'],
            'discount_type' => 'none',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_label' => $calc['tax_label'],
            'tax_rate' => $calc['tax_rate'],
            'tax_inclusive' => $calc['tax_inclusive'],
            'tax_amount' => $calc['tax_amount'],
            'grand_total' => $calc['grand_total'],
            'paid_amount' => 0,
            'change_amount' => 0,
            'notes' => $orderNotes,
            'completed_at' => null,
        ]);

        foreach ($calc['items'] as $item) {
            TransactionItem::create([
                'tenant_id' => $tenant->id,
                'transaction_id' => $transaction->id,
                'product_id' => $item['product_id'],
                'product_variant_id' => $item['product_variant_id'],
                'unit_id' => $item['unit_id'],
                'product_name' => $item['product_name'],
                'variant_name' => $item['variant_name'],
                'sku' => $item['sku'],
                'unit_name' => $item['unit_name'],
                'conversion_factor' => $item['conversion_factor'],
                'quantity' => $item['quantity'],
                'base_quantity' => $item['base_quantity'],
                'cost_price' => $item['cost_price'],
                'unit_price' => $item['unit_price'],
                'discount_type' => 'none',
                'discount_value' => 0,
                'discount_amount' => 0,
                'subtotal' => $item['subtotal'],
                'notes' => $item['notes'],
                'modifiers' => $item['modifiers'] ?? null,
                'modifiers_total' => $item['modifiers_total'] ?? 0,
            ]);
        }

        return $transaction->fresh(['items', 'diningTable']);
    }

    private function generatePublicInvoiceNumber(int $tenantId): string
    {
        $prefix = 'INV-' . now()->format('Ymd') . '-';

        $lastInvoice = Transaction::where('tenant_id', $tenantId)
            ->where('invoice_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('invoice_number');

        $nextSeq = 1;
        if (is_string($lastInvoice) && str_starts_with($lastInvoice, $prefix)) {
            $nextSeq = ((int) substr($lastInvoice, strlen($prefix))) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Resolve transaksi publik secara eksklusif melalui public_order_token dan set TenantContext.
     *
     * @return array{0: Transaction, 1: Store}
     */
    private function resolvePublicOrderContext(string $publicOrderToken): array
    {
        $clean = trim($publicOrderToken);
        if ($clean === '') {
            throw new NotFoundHttpException('Pesanan tidak ditemukan.');
        }

        $tx = Transaction::withoutGlobalScope('tenant')
            ->where('public_order_token', $clean)
            ->first();

        if (!$tx) {
            throw new NotFoundHttpException('Pesanan tidak ditemukan atau tautan sudah kedaluwarsa.');
        }

        $tenant = Tenant::whereKey($tx->tenant_id)->where('status', 'active')->first();
        if (!$tenant) {
            throw new NotFoundHttpException('Toko sedang tidak aktif.');
        }

        $store = Store::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->whereKey($tx->store_id)
            ->where('is_active', true)
            ->first();

        if (!$store) {
            throw new NotFoundHttpException('Toko tidak ditemukan.');
        }

        $this->context->set($tenant->id, $store->id, $tx->branch_id);

        return [$tx, $store];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPublicOrderStatus(Transaction $tx, Store $store): array
    {
        $canShowKitchen = $tx->payment_choice !== 'qris_static'
            || $tx->payment_verification_status === 'verified';
        $latestTicket = $canShowKitchen
            ? $tx->kitchenTickets->where('status', '!=', 'cancelled')->sortByDesc('id')->first()
            : null;

        return [
            'order_number' => $tx->invoice_number,
            'public_order_token' => $tx->public_order_token,
            'status' => $tx->status,
            'payment_choice' => $tx->payment_choice,
            'payment_verification_status' => $tx->payment_verification_status,
            'payment_proof_url' => $tx->payment_proof_url,
            'payment_sender_name' => $tx->payment_sender_name,
            'payment_rejection_reason' => $tx->payment_rejection_reason,
            'payment_verified_at' => $tx->payment_verified_at?->toIso8601String(),
            'queue_number' => $latestTicket?->ticket_number,
            'kitchen_status' => $canShowKitchen ? ($latestTicket?->status ?? $tx->kitchen_status) : null,
            'customer_name' => $tx->customer_name,
            'notes' => $tx->notes,
            'currency' => $store->currency ?: 'IDR',
            'payment_config' => $tx->payment_choice === 'qris_static' ? $this->formatPaymentConfig($store) : null,
            'table' => $tx->diningTable ? [
                'code' => $tx->diningTable->code,
                'name' => $tx->diningTable->name,
                'area' => $tx->diningTable->area,
            ] : null,
            'order_summary' => [
                'items' => $tx->items->map(fn ($item) => [
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'quantity' => (float) $item->quantity,
                    'unit_name' => $item->unit_name,
                    'unit_price' => round((float) $item->unit_price, 2),
                    'modifiers' => $item->modifiers ?? [],
                    'subtotal' => round((float) $item->subtotal, 2),
                    'notes' => $item->notes,
                ])->values()->all(),
                'subtotal' => round((float) $tx->subtotal, 2),
                'tax_label' => $tx->tax_label,
                'tax_rate' => round((float) $tx->tax_rate, 2),
                'tax_inclusive' => (bool) $tx->tax_inclusive,
                'tax_amount' => round((float) $tx->tax_amount, 2),
                'grand_total' => round((float) $tx->grand_total, 2),
            ],
            'grand_total' => round((float) $tx->grand_total, 2),
            'created_at' => $tx->created_at?->toIso8601String(),
            'updated_at' => $tx->updated_at?->toIso8601String(),
        ];
    }
}
