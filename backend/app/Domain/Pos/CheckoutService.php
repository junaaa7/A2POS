<?php

namespace App\Domain\Pos;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\CashSessionService;
use App\Domain\Inventory\StockService;
use App\Domain\Modules\Cafe\CafeModuleService;
use App\Domain\Modules\Service\ServiceAssignmentService;
use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Models\Branch;
use App\Models\CashSession;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TaxDiscountCalculator $calculator,
        private readonly StockService $stockService,
        private readonly StoreSettingService $storeSettings,
        private readonly CashSessionService $cashSessionService,
        private readonly CafeModuleService $cafeModule,
        private readonly ServiceAssignmentService $serviceAssignments,
        private readonly AuditService $audit
    ) {}

    public function create(array $payload, User $cashier, array $options = []): Transaction
    {
        $result = $this->createInternal($payload, $cashier, $options);

        return $result['transaction'];
    }

    /**
     * @return array{transaction: Transaction, stock_conflicts: array<int, array<string, mixed>>}
     */
    public function createForSync(array $payload, User $cashier, array $options = []): array
    {
        return $this->createInternal($payload, $cashier, $options);
    }

    /**
     * @return array{transaction: Transaction, stock_conflicts: array<int, array<string, mixed>>}
     */
    private function createInternal(array $payload, User $cashier, array $options = []): array
    {
        return DB::transaction(function () use ($payload, $cashier, $options) {
            [$tenantId, $store, $branchId] = $this->resolveStoreContext($cashier);
            $settings = $this->storeSettings->getStructuredSettings($store)['settings'];

            $status = ($payload['status'] ?? 'completed') === 'held' ? 'held' : 'completed';
            $clientUuid = isset($options['client_uuid']) && $options['client_uuid'] !== ''
                ? (string) $options['client_uuid']
                : null;
            $allowNegativeStock = (bool) ($options['allow_negative_stock'] ?? false);
            $isOfflineSync = (bool) ($options['is_offline_sync'] ?? false);
            $offlineCreatedAt = !empty($options['offline_created_at'])
                ? Carbon::parse((string) $options['offline_created_at'])
                : null;

            $calc = $this->calculator->calculate(
                $payload['items'],
                [
                    'type' => $payload['discount_type'] ?? 'none',
                    'value' => $payload['discount_value'] ?? 0,
                ],
                $settings['tax']
            );

            $paymentResult = null;
            if ($status === 'completed') {
                $paymentResult = $this->resolveAndValidatePayments(
                    $payload['payments'] ?? [],
                    $calc['grand_total'],
                    $store->id
                );
            }

            $invoiceNumber = $this->generateInvoiceNumber($tenantId);
            if ($isOfflineSync) {
                $cashSessionId = $this->resolveOfflineSyncCashSessionId(
                    $payload['cash_session_id'] ?? null,
                    $cashier,
                    $tenantId,
                    $branchId
                );
            } else {
                $openSession = $this->cashSessionService->requireOpenSession($cashier, $branchId);
                $cashSessionId = $openSession->id;
            }

            $diningTableId = !empty($payload['dining_table_id']) ? (int) $payload['dining_table_id'] : null;
            if ($diningTableId !== null) {
                $validTable = DiningTable::where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->whereKey($diningTableId)
                    ->exists();
                if (!$validTable) {
                    throw ValidationException::withMessages([
                        'dining_table_id' => ['Meja tidak ditemukan pada cabang aktif.'],
                    ]);
                }
            }

            $orderType = (string) ($payload['order_type'] ?? ($diningTableId ? 'dine_in' : 'retail'));
            if (!in_array($orderType, ['retail', 'dine_in', 'takeaway', 'service'], true)) {
                $orderType = 'retail';
            }

            $customerId = !empty($payload['customer_id']) ? (int) $payload['customer_id'] : null;
            $resolvedCustomerName = $this->resolveCustomerName($payload, $customerId, $tenantId, null);

            $txAttributes = [
                'tenant_id' => $tenantId,
                'store_id' => $store->id,
                'branch_id' => $branchId,
                'cashier_id' => $cashier->id,
                'customer_id' => $customerId,
                'customer_name' => $resolvedCustomerName,
                'cash_session_id' => $cashSessionId,
                'invoice_number' => $invoiceNumber,
                'status' => $status,
                'order_type' => $orderType,
                'dining_table_id' => $diningTableId,
                'subtotal' => $calc['subtotal'],
                'item_discount_total' => $calc['item_discount_total'],
                'discount_type' => $calc['discount_type'],
                'discount_value' => $calc['discount_value'],
                'discount_amount' => $calc['discount_amount'],
                'tax_label' => $calc['tax_label'],
                'tax_rate' => $calc['tax_rate'],
                'tax_inclusive' => $calc['tax_inclusive'],
                'tax_amount' => $calc['tax_amount'],
                'grand_total' => $calc['grand_total'],
                'paid_amount' => $paymentResult['paid_amount'] ?? 0,
                'change_amount' => $paymentResult['change_amount'] ?? 0,
                'notes' => $payload['notes'] ?? null,
                'completed_at' => $status === 'completed' ? ($offlineCreatedAt ?? now()) : null,
                'synced_at' => $isOfflineSync ? now() : null,
            ];

            if ($clientUuid !== null) {
                $txAttributes['uuid'] = $clientUuid;
            }

            $transaction = Transaction::create($txAttributes);

            $persistedItems = $this->persistItems($transaction, $calc['items']);

            $modules = $settings['modules'] ?? [];
            if (!empty($modules['cafe_restaurant']) && in_array($transaction->order_type, ['dine_in', 'takeaway'], true)) {
                $this->cafeModule->createKitchenTicketForTransaction(
                    $transaction->fresh(['items', 'diningTable', 'customer']),
                    (bool) ($payload['release_table'] ?? true)
                );
            }
            if (!empty($modules['service_business'])) {
                $this->serviceAssignments->createAssignmentsForTransaction($transaction, $persistedItems);
            }

            $stockConflicts = [];
            if ($status === 'completed') {
                $this->persistPayments($transaction, $paymentResult['payments']);
                $stockConflicts = $this->deductStockForItems($transaction, $calc['items'], $allowNegativeStock);
                $this->incrementCustomerStats($transaction->customer_id, $calc['grand_total']);

                $this->audit->log('transaction.completed', $transaction, null, [
                    'invoice_number' => $transaction->invoice_number,
                    'grand_total' => (float) $transaction->grand_total,
                    'paid_amount' => (float) $transaction->paid_amount,
                    'change_amount' => (float) $transaction->change_amount,
                    'payment_methods' => collect($paymentResult['payments'])->pluck('method_code')->all(),
                    'is_offline_sync' => $isOfflineSync,
                    'has_stock_conflict' => !empty($stockConflicts),
                ]);
            } else {
                $this->audit->log('transaction.held', $transaction, null, [
                    'invoice_number' => $transaction->invoice_number,
                    'grand_total' => (float) $transaction->grand_total,
                ]);
            }

            return [
                'transaction' => $this->loadFullTransaction($transaction),
                'stock_conflicts' => $stockConflicts,
            ];
        });
    }

    public function resumeAndComplete(Transaction $transaction, array $payload, User $cashier): Transaction
    {
        return DB::transaction(function () use ($transaction, $payload, $cashier) {
            /** @var Transaction $lockedTx */
            $lockedTx = Transaction::with('items')
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTx->status !== 'held') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya transaksi berstatus tertahan (held) yang dapat dilanjutkan.'],
                ]);
            }

            $store = Store::findOrFail($lockedTx->store_id);
            $settings = $this->storeSettings->getStructuredSettings($store)['settings'];

            $rawItems = !empty($payload['items'])
                ? $payload['items']
                : $lockedTx->items->map(fn (TransactionItem $item) => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'unit_id' => $item->unit_id,
                    'quantity' => (float) $item->quantity,
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) $item->discount_value,
                    'notes' => $item->notes,
                    'modifiers' => collect($item->modifiers ?? [])->pluck('id')->filter()->values()->all(),
                ])->all();

            $discountType = array_key_exists('discount_type', $payload)
                ? ($payload['discount_type'] ?? 'none')
                : $lockedTx->discount_type;
            $discountValue = array_key_exists('discount_value', $payload)
                ? (float) ($payload['discount_value'] ?? 0)
                : (float) $lockedTx->discount_value;

            $calc = $this->calculator->calculate(
                $rawItems,
                ['type' => $discountType, 'value' => $discountValue],
                $settings['tax']
            );

            $paymentResult = $this->resolveAndValidatePayments(
                $payload['payments'] ?? [],
                $calc['grand_total'],
                $store->id
            );

            $customerId = array_key_exists('customer_id', $payload)
                ? (!empty($payload['customer_id']) ? (int) $payload['customer_id'] : null)
                : $lockedTx->customer_id;

            $customerFallback = array_key_exists('customer_name', $payload)
                ? null
                : ((array_key_exists('customer_id', $payload) && (int) ($payload['customer_id'] ?? 0) !== (int) ($lockedTx->customer_id ?? 0))
                    ? null
                    : $lockedTx->customer_name);

            $resolvedCustomerName = $this->resolveCustomerName($payload, $customerId, $lockedTx->tenant_id, $customerFallback);

            $notes = array_key_exists('notes', $payload)
                ? $payload['notes']
                : $lockedTx->notes;

            $lockedTx->items()->delete();
            $persistedItems = $this->persistItems($lockedTx, $calc['items']);

            $openSession = $this->cashSessionService->requireOpenSession($cashier, $lockedTx->branch_id);
            $resolvedCashSessionId = $openSession->id;

            $orderType = array_key_exists('order_type', $payload)
                ? (string) $payload['order_type']
                : ($lockedTx->order_type ?: 'retail');
            $diningTableId = array_key_exists('dining_table_id', $payload)
                ? ($payload['dining_table_id'] ? (int) $payload['dining_table_id'] : null)
                : $lockedTx->dining_table_id;

            $lockedTx->update([
                'cashier_id' => $cashier->id,
                'customer_id' => $customerId,
                'customer_name' => $resolvedCustomerName,
                'cash_session_id' => $resolvedCashSessionId,
                'status' => 'completed',
                'order_type' => $orderType,
                'dining_table_id' => $diningTableId,
                'subtotal' => $calc['subtotal'],
                'item_discount_total' => $calc['item_discount_total'],
                'discount_type' => $calc['discount_type'],
                'discount_value' => $calc['discount_value'],
                'discount_amount' => $calc['discount_amount'],
                'tax_label' => $calc['tax_label'],
                'tax_rate' => $calc['tax_rate'],
                'tax_inclusive' => $calc['tax_inclusive'],
                'tax_amount' => $calc['tax_amount'],
                'grand_total' => $calc['grand_total'],
                'paid_amount' => $paymentResult['paid_amount'],
                'change_amount' => $paymentResult['change_amount'],
                'notes' => $notes,
                'completed_at' => now(),
            ]);

            $this->persistPayments($lockedTx, $paymentResult['payments']);
            $this->deductStockForItems($lockedTx, $calc['items']);
            $this->incrementCustomerStats($lockedTx->customer_id, $calc['grand_total']);

            $modules = $settings['modules'] ?? [];
            if (!empty($modules['cafe_restaurant']) && in_array($lockedTx->order_type, ['dine_in', 'takeaway'], true)) {
                $this->cafeModule->createKitchenTicketForTransaction(
                    $lockedTx->fresh(['items', 'diningTable', 'customer']),
                    (bool) ($payload['release_table'] ?? true)
                );
            }
            if (!empty($modules['service_business'])) {
                $this->serviceAssignments->createAssignmentsForTransaction($lockedTx, $persistedItems);
            }

            $this->audit->log('transaction.completed', $lockedTx, ['status' => 'held'], [
                'invoice_number' => $lockedTx->invoice_number,
                'resumed' => true,
                'grand_total' => (float) $lockedTx->grand_total,
                'paid_amount' => (float) $lockedTx->paid_amount,
                'change_amount' => (float) $lockedTx->change_amount,
            ]);

            return $this->loadFullTransaction($lockedTx);
        });
    }

    public function deleteHeld(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            /** @var Transaction $lockedTx */
            $lockedTx = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($lockedTx->status !== 'held') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya transaksi berstatus tertahan (held) yang dapat dihapus.'],
                ]);
            }

            $old = $lockedTx->only(['invoice_number', 'status', 'grand_total']);
            $this->cafeModule->releaseTableForTransaction($lockedTx);
            $lockedTx->delete();

            $this->audit->log('transaction.held_deleted', $lockedTx, $old, null);
        });
    }

    public function void(Transaction $transaction, User $actor, string $reason, ?string $supervisorPin = null): Transaction
    {
        $authorizedBy = $this->authorizeVoid($actor, $supervisorPin);

        return DB::transaction(function () use ($transaction, $actor, $authorizedBy, $reason) {
            /** @var Transaction $lockedTx */
            $lockedTx = Transaction::with(['items.product', 'payments'])
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTx->status !== 'completed') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya transaksi berstatus selesai (completed) yang dapat dibatalkan (void).'],
                ]);
            }

            foreach ($lockedTx->items as $item) {
                $product = $item->product ?? Product::withTrashed()->find($item->product_id);
                if ($product && $product->track_stock && $product->type !== 'service') {
                    $this->stockService->recordMovement(
                        $lockedTx->branch_id,
                        $item->product_id,
                        $item->product_variant_id,
                        'return',
                        (float) $item->base_quantity,
                        (float) $item->cost_price,
                        Transaction::class,
                        $lockedTx->id,
                        "Void {$lockedTx->invoice_number}: {$reason}"
                    );
                }
            }

            if ($lockedTx->customer_id) {
                $customer = Customer::whereKey($lockedTx->customer_id)->lockForUpdate()->first();
                if ($customer) {
                    $customer->update([
                        'total_transactions' => max(0, (int) $customer->total_transactions - 1),
                        'total_spent' => round(max(0.0, (float) $customer->total_spent - (float) $lockedTx->grand_total), 2),
                    ]);
                }
            }

            $lockedTx->payments()->update(['status' => 'refunded']);

            $lockedTx->update([
                'status' => 'voided',
                'voided_by' => $authorizedBy->id,
                'voided_at' => now(),
                'void_reason' => $reason,
            ]);

            $this->audit->log('transaction.voided', $lockedTx, ['status' => 'completed'], [
                'invoice_number' => $lockedTx->invoice_number,
                'status' => 'voided',
                'void_reason' => $reason,
                'actor_id' => $actor->id,
                'authorized_by_id' => $authorizedBy->id,
            ]);

            return $this->loadFullTransaction($lockedTx);
        });
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeVoid(User $actor, ?string $supervisorPin): User
    {
        if ($actor->hasPermission('transactions.void')) {
            return $actor;
        }

        if ($supervisorPin !== null && trim($supervisorPin) !== '') {
            $tenantId = $this->context->tenantId() ?? $actor->tenant_id;
            $candidates = User::with(['roles.permissions', 'customPermissions'])
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereNotNull('pin_hash')
                ->get();

            foreach ($candidates as $candidate) {
                if (Hash::check($supervisorPin, $candidate->pin_hash) && $candidate->hasPermission('transactions.void')) {
                    return $candidate;
                }
            }
        }

        throw new AuthorizationException('Anda tidak memiliki izin membatalkan transaksi. Masukkan PIN Supervisor yang valid.');
    }

    /**
     * @return array{0: int, 1: Store, 2: int}
     */
    private function resolveStoreContext(User $cashier): array
    {
        $tenantId = $this->context->tenantId() ?? $cashier->tenant_id;
        $storeId = $this->context->storeId() ?? $cashier->store_id;
        $branchId = $this->context->branchId() ?? $cashier->branch_id;

        if (!$tenantId || !$storeId) {
            throw ValidationException::withMessages([
                'store' => ['Konteks toko tidak valid untuk melakukan transaksi.'],
            ]);
        }

        $store = Store::findOrFail($storeId);

        if (!$branchId) {
            $branch = Branch::where('store_id', $store->id)
                ->where('is_active', true)
                ->orderByDesc('is_main')
                ->first();
            $branchId = $branch?->id;
        }

        if (!$branchId) {
            throw ValidationException::withMessages([
                'branch' => ['Cabang aktif tidak ditemukan.'],
            ]);
        }

        return [$tenantId, $store, $branchId];
    }

    private function resolveOfflineSyncCashSessionId(
        mixed $requestedId,
        User $cashier,
        int $tenantId,
        int $branchId
    ): ?int {
        if (!empty($requestedId) && is_numeric($requestedId)) {
            $validSession = CashSession::where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereKey((int) $requestedId)
                ->first();

            if ($validSession) {
                return $validSession->id;
            }
        }

        return $this->cashSessionService->findOpenSession($cashier, $branchId)?->id;
    }

    private function generateInvoiceNumber(int $tenantId): string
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
     * @param  array<int, array<string, mixed>>  $rawPayments
     * @return array{payments: array<int, array<string, mixed>>, paid_amount: float, change_amount: float}
     */
    private function resolveAndValidatePayments(array $rawPayments, float $grandTotal, int $storeId): array
    {
        if (empty($rawPayments) && $grandTotal > 0) {
            throw ValidationException::withMessages([
                'payments' => ['Minimal harus memilih 1 metode pembayaran.'],
            ]);
        }

        $resolved = [];
        $paidAmount = 0.0;
        $cashPaid = 0.0;

        foreach ($rawPayments as $index => $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0 && $grandTotal > 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.amount" => ['Nominal pembayaran harus lebih dari 0.'],
                ]);
            }

            $method = null;
            if (!empty($row['payment_method_id'])) {
                $method = PaymentMethod::where('store_id', $storeId)
                    ->where('is_active', true)
                    ->find($row['payment_method_id']);
            } elseif (!empty($row['method_code'])) {
                $method = PaymentMethod::where('store_id', $storeId)
                    ->where('code', $row['method_code'])
                    ->where('is_active', true)
                    ->first();
            }

            if (!$method) {
                throw ValidationException::withMessages([
                    "payments.{$index}.payment_method_id" => ['Metode pembayaran tidak ditemukan atau tidak aktif.'],
                ]);
            }

            $paidAmount = round($paidAmount + $amount, 2);
            if ($method->type === 'cash') {
                $cashPaid = round($cashPaid + $amount, 2);
            }

            $resolved[] = [
                'payment_method_id' => $method->id,
                'method_code' => $method->code,
                'method_name' => $method->name,
                'method_type' => $method->type,
                'amount' => $amount,
                'reference_number' => isset($row['reference_number']) && $row['reference_number'] !== ''
                    ? (string) $row['reference_number']
                    : null,
                'status' => 'paid',
                'paid_at' => now(),
            ];
        }

        if ($paidAmount < $grandTotal) {
            throw ValidationException::withMessages([
                'payments' => ['Total pembayaran kurang dari total tagihan.'],
            ]);
        }

        $changeAmount = round(max(0.0, $paidAmount - $grandTotal), 2);

        // Kembalian hanya diperbolehkan jika terdapat tunai dan tidak melebihi nominal tunai yang dibayarkan
        if ($changeAmount > 0 && ($cashPaid <= 0 || $changeAmount > $cashPaid)) {
            throw ValidationException::withMessages([
                'payments' => ['Pembayaran non-tunai tidak boleh melebihi sisa tagihan. Kembalian hanya berlaku untuk pembayaran tunai.'],
            ]);
        }

        return [
            'payments' => $resolved,
            'paid_amount' => $paidAmount,
            'change_amount' => $changeAmount,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $computedItems
     * @return array<int, array{item: TransactionItem, product_type: string, assigned_user_id: int|null, scheduled_at: mixed, notes: string|null, create_service_assignment: bool}>
     */
    private function persistItems(Transaction $transaction, array $computedItems): array
    {
        $persisted = [];

        foreach ($computedItems as $item) {
            $txItem = TransactionItem::create([
                'tenant_id' => $transaction->tenant_id,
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
                'discount_type' => $item['discount_type'],
                'discount_value' => $item['discount_value'],
                'discount_amount' => $item['discount_amount'],
                'subtotal' => $item['subtotal'],
                'notes' => $item['notes'],
                'modifiers' => $item['modifiers'] ?? null,
                'modifiers_total' => $item['modifiers_total'] ?? 0,
            ]);

            $persisted[] = [
                'item' => $txItem,
                'product_type' => $item['product']->type ?? 'standard',
                'assigned_user_id' => $item['assigned_user_id'] ?? null,
                'scheduled_at' => $item['scheduled_at'] ?? null,
                'notes' => $item['notes'] ?? null,
                'create_service_assignment' => (bool) ($item['create_service_assignment'] ?? false),
            ];
        }

        return $persisted;
    }

    /**
     * @param  array<int, array<string, mixed>>  $payments
     */
    private function persistPayments(Transaction $transaction, array $payments): void
    {
        foreach ($payments as $p) {
            Payment::create([
                'tenant_id' => $transaction->tenant_id,
                'transaction_id' => $transaction->id,
                'payment_method_id' => $p['payment_method_id'],
                'method_code' => $p['method_code'],
                'method_name' => $p['method_name'],
                'method_type' => $p['method_type'],
                'amount' => $p['amount'],
                'reference_number' => $p['reference_number'],
                'status' => $p['status'],
                'paid_at' => $p['paid_at'],
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $computedItems
     * @return array<int, array<string, mixed>>
     */
    private function deductStockForItems(Transaction $transaction, array $computedItems, bool $allowNegative = false): array
    {
        $conflicts = [];

        foreach ($computedItems as $item) {
            /** @var Product $product */
            $product = $item['product'];
            if (!$product->track_stock || $product->type === 'service') {
                continue;
            }

            $movement = $this->stockService->recordMovement(
                $transaction->branch_id,
                $item['product_id'],
                $item['product_variant_id'],
                'sale',
                -(float) $item['base_quantity'],
                (float) $item['cost_price'],
                Transaction::class,
                $transaction->id,
                "Penjualan {$transaction->invoice_number}",
                $allowNegative
            );

            if ($allowNegative && ((float) $movement->before_qty < (float) $item['base_quantity'] || (float) $movement->after_qty < 0)) {
                $conflicts[] = [
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'],
                    'product_name' => $item['product_name'],
                    'variant_name' => $item['variant_name'],
                    'sku' => $item['sku'],
                    'requested_base_qty' => round((float) $item['base_quantity'], 4),
                    'before_qty' => round((float) $movement->before_qty, 4),
                    'after_qty' => round((float) $movement->after_qty, 4),
                    'shortage_qty' => round(max(0.0, (float) $item['base_quantity'] - max(0.0, (float) $movement->before_qty)), 4),
                ];
            }
        }

        return $conflicts;
    }

    private function incrementCustomerStats(?int $customerId, float $grandTotal): void
    {
        if (!$customerId) {
            return;
        }

        $customer = Customer::whereKey($customerId)->lockForUpdate()->first();
        if ($customer) {
            $customer->update([
                'total_transactions' => (int) $customer->total_transactions + 1,
                'total_spent' => round((float) $customer->total_spent + $grandTotal, 2),
            ]);
        }
    }

    private function resolveCustomerName(array $payload, ?int $customerId, int $tenantId, ?string $fallback = null): ?string
    {
        if (array_key_exists('customer_name', $payload) && is_string($payload['customer_name'])) {
            $trimmed = trim($payload['customer_name']);
            if ($trimmed !== '') {
                return mb_substr($trimmed, 0, 120);
            }
        }

        if ($customerId !== null) {
            $registeredName = Customer::where('tenant_id', $tenantId)
                ->whereKey($customerId)
                ->value('name');
            if (is_string($registeredName) && trim($registeredName) !== '') {
                return mb_substr(trim($registeredName), 0, 120);
            }
        }

        if (is_string($fallback) && trim($fallback) !== '') {
            return mb_substr(trim($fallback), 0, 120);
        }

        return null;
    }

    private function loadFullTransaction(Transaction $transaction): Transaction
    {
        return $transaction->fresh([
            'items',
            'payments',
            'cashier:id,name,email',
            'customer:id,name,phone,email,address',
            'branch:id,code,name,phone,address',
            'store:id,name,legal_name,phone,email,address,currency,timezone,logo_path',
            'voidedBy:id,name',
            'diningTable:id,code,name,area,status',
            'kitchenTickets',
            'serviceAssignments.assignedUser:id,name',
        ]);
    }
}
