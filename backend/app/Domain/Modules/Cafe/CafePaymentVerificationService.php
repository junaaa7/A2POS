<?php

namespace App\Domain\Modules\Cafe;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\CashSessionService;
use App\Domain\Inventory\StockService;
use App\Domain\Tenant\TenantContext;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CafePaymentVerificationService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly CashSessionService $cashSessionService,
        private readonly StockService $stockService,
        private readonly CafeModuleService $cafeModule,
        private readonly AuditService $audit
    ) {}

    /**
     * Daftar pesanan QRIS statis untuk cabang aktif beserta jumlah menunggu verifikasi.
     *
     * @return array{data: array<int, array<string, mixed>>, pending_count: int}
     */
    public function listVerifications(?int $branchId = null, string $statusFilter = 'pending_verification'): array
    {
        $resolvedBranchId = $branchId ?? $this->context->branchId();

        $pendingCount = Transaction::where('payment_choice', 'qris_static')
            ->where('payment_verification_status', 'pending_verification')
            ->when($resolvedBranchId, fn ($q) => $q->where('branch_id', $resolvedBranchId))
            ->count();

        $query = Transaction::with([
            'diningTable:id,code,name,area,status',
            'items:id,transaction_id,product_id,product_name,variant_name,quantity,unit_name,unit_price,modifiers,modifiers_total,subtotal,notes',
            'paymentVerifiedBy:id,name',
            'kitchenTickets:id,transaction_id,ticket_number,status',
        ])
            ->where('payment_choice', 'qris_static')
            ->when($resolvedBranchId, fn ($q) => $q->where('branch_id', $resolvedBranchId));

        if ($statusFilter === 'pending_verification') {
            $query->where('payment_verification_status', 'pending_verification')
                ->orderBy('updated_at');
        } elseif ($statusFilter === 'history_today') {
            $query->whereIn('payment_verification_status', ['verified', 'rejected'])
                ->whereDate('updated_at', now()->toDateString())
                ->orderByDesc('payment_verified_at')
                ->orderByDesc('updated_at');
        } elseif (in_array($statusFilter, ['waiting_proof', 'verified', 'rejected'], true)) {
            $query->where('payment_verification_status', $statusFilter)
                ->orderByDesc('updated_at');
        } else {
            $query->whereIn('payment_verification_status', ['pending_verification', 'verified', 'rejected'])
                ->orderByRaw("CASE WHEN payment_verification_status = 'pending_verification' THEN 0 ELSE 1 END")
                ->orderByDesc('updated_at');
        }

        $items = $query->limit(100)->get()->map(fn (Transaction $tx) => $this->formatVerificationRow($tx))->values()->all();

        return [
            'data' => $items,
            'pending_count' => $pendingCount,
        ];
    }

    /**
     * Konfirmasi lunas pembayaran QRIS statis oleh kasir secara atomik (tahan double-submit).
     */
    public function verifyPayment(Transaction $transaction, User $actor): array
    {
        $activeBranchId = $this->context->branchId();
        if ($activeBranchId && (int) $transaction->branch_id !== (int) $activeBranchId) {
            throw ValidationException::withMessages([
                'order' => ['Pesanan ini berasal dari cabang berbeda.'],
            ]);
        }

        return DB::transaction(function () use ($transaction, $actor) {
            /** @var Transaction $locked */
            $locked = Transaction::with(['items.product', 'diningTable', 'customer'])
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->payment_choice !== 'qris_static') {
                throw ValidationException::withMessages([
                    'order' => ['Pesanan ini bukan merupakan pesanan pembayaran QRIS Statis.'],
                ]);
            }

            if ($locked->payment_verification_status !== 'pending_verification') {
                throw ValidationException::withMessages([
                    'order' => $locked->payment_verification_status === 'verified'
                        ? ['Pembayaran pesanan ini sudah dikonfirmasi lunas sebelumnya.']
                        : ['Pesanan ini tidak sedang menunggu verifikasi pembayaran.'],
                ]);
            }

            if ($locked->status === 'completed' || $locked->payments()->where('status', 'paid')->exists()) {
                throw ValidationException::withMessages([
                    'order' => ['Pembayaran untuk transaksi ini sudah tercatat.'],
                ]);
            }

            // Cari metode pembayaran QRIS toko agar terintegrasi mulus dengan laporan & shift kasir
            $qrisMethod = PaymentMethod::where('store_id', $locked->store_id)
                ->where('type', 'qris')
                ->orderByRaw("CASE WHEN code = 'qris_static' THEN 0 ELSE 1 END")
                ->orderBy('sort_order')
                ->first();

            $openSession = $this->cashSessionService->requireOpenSession($actor, $locked->branch_id);
            $now = now();
            $cashSessionId = $openSession->id;
            $reference = $locked->payment_sender_name
                ? "QRIS Self-Order ({$locked->payment_sender_name})"
                : "QRIS Self-Order {$locked->invoice_number}";

            Payment::create([
                'tenant_id' => $locked->tenant_id,
                'transaction_id' => $locked->id,
                'payment_method_id' => $qrisMethod?->id,
                'method_code' => 'qris_static',
                'method_name' => 'QRIS Statis',
                'method_type' => 'qris',
                'amount' => round((float) $locked->grand_total, 2),
                'reference_number' => mb_substr($reference, 0, 100),
                'status' => 'paid',
                'paid_at' => $now,
            ]);

            // Kurangi stok cabang untuk seluruh item fisik (izinkan negatif agar pembayaran terkonfirmasi tidak gagal)
            foreach ($locked->items as $item) {
                $product = $item->product ?? Product::withTrashed()->find($item->product_id);
                if (!$product || !$product->track_stock || $product->type === 'service') {
                    continue;
                }

                $this->stockService->recordMovement(
                    $locked->branch_id,
                    $item->product_id,
                    $item->product_variant_id,
                    'sale',
                    -(float) $item->base_quantity,
                    (float) $item->cost_price,
                    Transaction::class,
                    $locked->id,
                    "Penjualan QRIS Meja {$locked->invoice_number}",
                    true
                );
            }

            $locked->update([
                'cashier_id' => $actor->id,
                'cash_session_id' => $cashSessionId,
                'status' => 'completed',
                'paid_amount' => round((float) $locked->grand_total, 2),
                'change_amount' => 0,
                'completed_at' => $now,
                'payment_verification_status' => 'verified',
                'payment_verified_by' => $actor->id,
                'payment_verified_at' => $now,
                'payment_rejection_reason' => null,
            ]);

            // Perbarui status meja menjadi Terisi jika masih Kosong (jangan tautkan active_transaction_id karena sudah lunas)
            if ($locked->dining_table_id) {
                $table = DiningTable::whereKey($locked->dining_table_id)->lockForUpdate()->first();
                if ($table && $table->status === 'available') {
                    $table->update(['status' => 'occupied']);
                }
            }

            // Teruskan ke Dapur (KDS) — releaseTableOnComplete = false agar meja tetap Terisi
            $ticket = $this->cafeModule->createKitchenTicketForTransaction(
                $locked->fresh(['items', 'diningTable', 'customer']),
                false
            );

            $this->audit->log('cafe.qris_payment_verified', $locked, [
                'payment_verification_status' => 'pending_verification',
            ], [
                'invoice_number' => $locked->invoice_number,
                'payment_verification_status' => 'verified',
                'verified_by' => $actor->id,
                'grand_total' => (float) $locked->grand_total,
                'ticket_number' => $ticket?->ticket_number,
            ]);

            $fresh = $locked->fresh([
                'diningTable:id,code,name,area,status',
                'items',
                'payments',
                'paymentVerifiedBy:id,name',
                'kitchenTickets:id,transaction_id,ticket_number,status',
            ]);

            return $this->formatVerificationRow($fresh);
        });
    }

    /**
     * Tolak pembayaran QRIS statis dengan alasan jelas; pesanan tetap tidak masuk KDS.
     */
    public function rejectPayment(Transaction $transaction, User $actor, string $reason): array
    {
        $activeBranchId = $this->context->branchId();
        if ($activeBranchId && (int) $transaction->branch_id !== (int) $activeBranchId) {
            throw ValidationException::withMessages([
                'order' => ['Pesanan ini berasal dari cabang berbeda.'],
            ]);
        }

        $cleanReason = mb_substr(trim($reason), 0, 255);

        return DB::transaction(function () use ($transaction, $actor, $cleanReason) {
            /** @var Transaction $locked */
            $locked = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_choice !== 'qris_static') {
                throw ValidationException::withMessages([
                    'order' => ['Pesanan ini bukan merupakan pesanan pembayaran QRIS Statis.'],
                ]);
            }

            if ($locked->payment_verification_status !== 'pending_verification') {
                throw ValidationException::withMessages([
                    'order' => ['Hanya pesanan berstatus menunggu verifikasi yang dapat ditolak.'],
                ]);
            }

            $locked->update([
                'payment_verification_status' => 'rejected',
                'payment_rejection_reason' => $cleanReason,
                'payment_verified_by' => $actor->id,
                'payment_verified_at' => now(),
            ]);

            // Pastikan tidak ada tiket dapur aktif
            KitchenTicket::where('transaction_id', $locked->id)
                ->whereIn('status', ['queued', 'preparing', 'ready'])
                ->update(['status' => 'cancelled']);

            $this->audit->log('cafe.qris_payment_rejected', $locked, [
                'payment_verification_status' => 'pending_verification',
            ], [
                'invoice_number' => $locked->invoice_number,
                'payment_verification_status' => 'rejected',
                'reason' => $cleanReason,
                'rejected_by' => $actor->id,
            ]);

            $fresh = $locked->fresh([
                'diningTable:id,code,name,area,status',
                'items',
                'paymentVerifiedBy:id,name',
                'kitchenTickets:id,transaction_id,ticket_number,status',
            ]);

            return $this->formatVerificationRow($fresh);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function formatVerificationRow(Transaction $tx): array
    {
        $latestTicket = $tx->kitchenTickets->sortByDesc('id')->first();

        return [
            'id' => $tx->id,
            'invoice_number' => $tx->invoice_number,
            'status' => $tx->status,
            'payment_choice' => $tx->payment_choice,
            'payment_verification_status' => $tx->payment_verification_status,
            'payment_proof_url' => $tx->payment_proof_url,
            'payment_sender_name' => $tx->payment_sender_name,
            'payment_rejection_reason' => $tx->payment_rejection_reason,
            'payment_verified_at' => $tx->payment_verified_at?->toIso8601String(),
            'verified_by' => $tx->paymentVerifiedBy ? [
                'id' => $tx->paymentVerifiedBy->id,
                'name' => $tx->paymentVerifiedBy->name,
            ] : null,
            'customer_name' => $tx->customer_name,
            'notes' => $tx->notes,
            'subtotal' => round((float) $tx->subtotal, 2),
            'tax_amount' => round((float) $tx->tax_amount, 2),
            'grand_total' => round((float) $tx->grand_total, 2),
            'table' => $tx->diningTable ? [
                'id' => $tx->diningTable->id,
                'code' => $tx->diningTable->code,
                'name' => $tx->diningTable->name,
                'area' => $tx->diningTable->area,
                'status' => $tx->diningTable->status,
            ] : null,
            'ticket_number' => $latestTicket?->ticket_number,
            'kitchen_status' => $latestTicket?->status ?? $tx->kitchen_status,
            'items' => $tx->items->map(fn ($item) => [
                'id' => $item->id,
                'product_name' => $item->product_name,
                'variant_name' => $item->variant_name,
                'quantity' => (float) $item->quantity,
                'unit_name' => $item->unit_name,
                'unit_price' => round((float) $item->unit_price, 2),
                'modifiers' => $item->modifiers ?? [],
                'subtotal' => round((float) $item->subtotal, 2),
                'notes' => $item->notes,
            ])->values()->all(),
            'created_at' => $tx->created_at?->toIso8601String(),
            'updated_at' => $tx->updated_at?->toIso8601String(),
        ];
    }
}
