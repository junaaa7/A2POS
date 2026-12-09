<?php

namespace App\Domain\Pos;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\CashSessionService;
use App\Domain\Inventory\StockService;
use App\Domain\Tenant\TenantContext;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ReturnItem;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ReturnService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly CashSessionService $cashSessionService,
        private readonly AuditService $audit
    ) {}

    public function create(Transaction $transaction, array $payload, User $actor): SalesReturn
    {
        $approvedBy = $this->authorizeReturn($actor, $payload['supervisor_pin'] ?? null);

        return DB::transaction(function () use ($transaction, $payload, $actor, $approvedBy) {
            /** @var Transaction $lockedTx */
            $lockedTx = Transaction::with(['items.product', 'returns.items'])
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($lockedTx->status, ['completed', 'partial_return'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Hanya transaksi selesai atau retur sebagian yang dapat diretur.'],
                ]);
            }

            $txItemsById = $lockedTx->items->keyBy('id');

            // Hitung total kuantitas yang sudah pernah diretur untuk tiap item transaksi
            $alreadyReturnedMap = [];
            foreach ($lockedTx->returns as $existingReturn) {
                foreach ($existingReturn->items as $retItem) {
                    $tid = $retItem->transaction_item_id;
                    $alreadyReturnedMap[$tid] = round(($alreadyReturnedMap[$tid] ?? 0.0) + (float) $retItem->quantity, 4);
                }
            }

            $txSubtotal = (float) $lockedTx->subtotal;
            $txDiscount = (float) $lockedTx->discount_amount;
            $refundMethod = $payload['refund_method'] ?? 'cash';
            $reason = trim((string) $payload['reason']);

            $preparedItems = [];
            $totalRefund = 0.0;
            $runningMap = $alreadyReturnedMap;

            foreach ($payload['items'] as $index => $raw) {
                $txItemId = (int) $raw['transaction_item_id'];
                /** @var TransactionItem|null $txItem */
                $txItem = $txItemsById->get($txItemId);

                if (!$txItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.transaction_item_id" => ['Item tidak ditemukan pada transaksi ini.'],
                    ]);
                }

                $qtyNow = round((float) $raw['quantity'], 4);
                if ($qtyNow <= 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => ['Kuantitas retur harus lebih dari 0.'],
                    ]);
                }

                $originalQty = (float) $txItem->quantity;
                $alreadyReturned = $runningMap[$txItemId] ?? 0.0;

                if (round($alreadyReturned + $qtyNow, 4) > round($originalQty, 4) + 0.0001) {
                    $remaining = max(0, round($originalQty - $alreadyReturned, 4));
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => ["Kuantitas retur melebihi sisa yang dapat diretur ({$remaining})."],
                    ]);
                }

                $runningMap[$txItemId] = round($alreadyReturned + $qtyNow, 4);

                // Nilai bersih per unit memperhitungkan diskon item & proporsi diskon transaksi
                $itemNetSubtotal = (float) $txItem->subtotal;
                $txDiscShare = $txSubtotal > 0 ? $itemNetSubtotal * ($txDiscount / $txSubtotal) : 0.0;
                $netLineAfterTxDiscount = max(0.0, $itemNetSubtotal - $txDiscShare);
                $defaultUnitRefund = $originalQty > 0
                    ? round($netLineAfterTxDiscount / $originalQty, 2)
                    : 0.0;

                if (isset($raw['unit_refund']) && $raw['unit_refund'] !== null && $raw['unit_refund'] !== '') {
                    $unitRefund = round((float) $raw['unit_refund'], 2);
                    if ($unitRefund < 0 || $unitRefund > $defaultUnitRefund + 0.01) {
                        throw ValidationException::withMessages([
                            "items.{$index}.unit_refund" => ["Nominal refund per unit tidak boleh melebihi nilai bersih per unit ({$defaultUnitRefund})."],
                        ]);
                    }
                } else {
                    $unitRefund = $defaultUnitRefund;
                }

                $baseQty = round($qtyNow * (float) $txItem->conversion_factor, 4);
                $lineRefund = round($qtyNow * $unitRefund, 2);
                $totalRefund = round($totalRefund + $lineRefund, 2);

                $preparedItems[] = [
                    'tx_item' => $txItem,
                    'transaction_item_id' => $txItem->id,
                    'product_id' => $txItem->product_id,
                    'product_variant_id' => $txItem->product_variant_id,
                    'quantity' => $qtyNow,
                    'base_quantity' => $baseQty,
                    'unit_refund' => $unitRefund,
                    'subtotal' => $lineRefund,
                    'restock' => array_key_exists('restock', $raw) ? (bool) $raw['restock'] : true,
                    'condition' => $raw['condition'] ?? 'good',
                ];
            }

            // Kaitkan ke shift aktif jika refund tunai
            $cashSessionId = null;
            if ($refundMethod === 'cash') {
                $openSession = $this->cashSessionService->findOpenSession($actor, $lockedTx->branch_id);
                $cashSessionId = $openSession?->id;
            }

            $returnNumber = $this->generateReturnNumber($lockedTx->tenant_id);

            $salesReturn = SalesReturn::create([
                'tenant_id' => $lockedTx->tenant_id,
                'branch_id' => $lockedTx->branch_id,
                'transaction_id' => $lockedTx->id,
                'cash_session_id' => $cashSessionId,
                'processed_by' => $actor->id,
                'approved_by' => $approvedBy->id,
                'return_number' => $returnNumber,
                'refund_method' => $refundMethod,
                'total_refund' => $totalRefund,
                'reason' => $reason,
                'notes' => $payload['notes'] ?? null,
                'returned_at' => now(),
            ]);

            foreach ($preparedItems as $pItem) {
                ReturnItem::create([
                    'tenant_id' => $lockedTx->tenant_id,
                    'return_id' => $salesReturn->id,
                    'transaction_item_id' => $pItem['transaction_item_id'],
                    'product_id' => $pItem['product_id'],
                    'product_variant_id' => $pItem['product_variant_id'],
                    'quantity' => $pItem['quantity'],
                    'base_quantity' => $pItem['base_quantity'],
                    'unit_refund' => $pItem['unit_refund'],
                    'subtotal' => $pItem['subtotal'],
                    'restock' => $pItem['restock'],
                    'condition' => $pItem['condition'],
                ]);

                if ($pItem['restock']) {
                    /** @var TransactionItem $txItem */
                    $txItem = $pItem['tx_item'];
                    $product = $txItem->product ?? Product::withTrashed()->find($txItem->product_id);

                    if ($product && $product->track_stock && $product->type !== 'service') {
                        $this->stockService->recordMovement(
                            $lockedTx->branch_id,
                            $txItem->product_id,
                            $txItem->product_variant_id,
                            'return',
                            (float) $pItem['base_quantity'],
                            (float) $txItem->cost_price,
                            SalesReturn::class,
                            $salesReturn->id,
                            "Retur {$returnNumber}: {$reason}"
                        );
                    }
                }
            }

            // Tentukan apakah transaksi menjadi partial_return atau returned penuh
            $allReturned = true;
            foreach ($lockedTx->items as $item) {
                $returnedForThis = $runningMap[$item->id] ?? 0.0;
                if ($returnedForThis + 0.0001 < (float) $item->quantity) {
                    $allReturned = false;
                    break;
                }
            }

            $oldStatus = $lockedTx->status;
            $newStatus = $allReturned ? 'returned' : 'partial_return';
            $lockedTx->update(['status' => $newStatus]);

            // Kurangi total_spent pelanggan
            if ($lockedTx->customer_id && $totalRefund > 0) {
                $customer = Customer::whereKey($lockedTx->customer_id)->lockForUpdate()->first();
                if ($customer) {
                    $customer->update([
                        'total_spent' => round(max(0.0, (float) $customer->total_spent - $totalRefund), 2),
                    ]);
                }
            }

            $this->audit->log('transaction.returned', $salesReturn, ['transaction_status' => $oldStatus], [
                'return_number' => $returnNumber,
                'transaction_id' => $lockedTx->id,
                'invoice_number' => $lockedTx->invoice_number,
                'new_status' => $newStatus,
                'refund_method' => $refundMethod,
                'total_refund' => $totalRefund,
                'reason' => $reason,
                'processed_by' => $actor->id,
                'approved_by' => $approvedBy->id,
            ]);

            return $salesReturn->fresh([
                'transaction:id,invoice_number,status,grand_total',
                'items.product:id,name,sku',
                'items.variant:id,name,sku',
                'items.transactionItem:id,product_name,variant_name,unit_name,quantity,unit_price',
                'processedBy:id,name',
                'approvedBy:id,name',
                'branch:id,code,name',
            ]);
        });
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeReturn(User $actor, ?string $supervisorPin): User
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

        throw new AuthorizationException('Anda tidak memiliki izin memproses retur. Masukkan PIN Supervisor yang valid.');
    }

    private function generateReturnNumber(int $tenantId): string
    {
        $prefix = 'RET-' . now()->format('Ymd') . '-';

        $last = SalesReturn::where('tenant_id', $tenantId)
            ->where('return_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('return_number');

        $nextSeq = 1;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $nextSeq = ((int) substr($last, strlen($prefix))) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
