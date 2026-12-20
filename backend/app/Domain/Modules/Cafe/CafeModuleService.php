<?php

namespace App\Domain\Modules\Cafe;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\ProductModifier;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CafeModuleService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditService $audit
    ) {}

    public function listTables(?int $branchId = null, bool $activeOnly = false): Collection
    {
        $resolvedBranchId = $branchId ?? $this->context->branchId();

        $tables = DiningTable::with([
            'activeTransaction:id,invoice_number,grand_total,status,created_at,customer_id,customer_name',
            'activeTransaction.customer:id,name',
        ])
            ->when($resolvedBranchId, fn ($q) => $q->where('branch_id', $resolvedBranchId))
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('area')
            ->orderBy('code')
            ->get();

        // Hitung pesanan QRIS menunggu verifikasi per meja dalam 1 query agregasi
        $tableIds = $tables->pluck('id')->all();
        $pendingByTable = !empty($tableIds)
            ? Transaction::where('payment_choice', 'qris_static')
                ->where('payment_verification_status', 'pending_verification')
                ->whereIn('dining_table_id', $tableIds)
                ->selectRaw('dining_table_id, COUNT(*) as cnt')
                ->groupBy('dining_table_id')
                ->pluck('cnt', 'dining_table_id')
            : collect();

        $tables->each(function (DiningTable $table) use ($pendingByTable) {
            $table->setAttribute('pending_qris_count', (int) ($pendingByTable[$table->id] ?? 0));
        });

        return $tables;
    }

    public function createTable(array $data): DiningTable
    {
        return DB::transaction(function () use ($data) {
            $tenantId = $this->context->tenantId();
            $branchId = $data['branch_id'] ?? $this->context->branchId();

            if (!$branchId) {
                throw ValidationException::withMessages([
                    'branch_id' => ['Cabang aktif diperlukan untuk membuat meja.'],
                ]);
            }

            $exists = DiningTable::withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('code', $data['code'])
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'code' => ['Kode meja sudah digunakan pada cabang ini.'],
                ]);
            }

            $table = DiningTable::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'code' => strtoupper(trim((string) $data['code'])),
                'qr_token' => DiningTable::generateUniqueQrToken(),
                'name' => trim((string) $data['name']),
                'area' => isset($data['area']) && trim((string) $data['area']) !== '' ? trim((string) $data['area']) : null,
                'capacity' => (int) ($data['capacity'] ?? 4),
                'status' => $data['status'] ?? 'available',
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            $this->audit->log('cafe.table_created', $table, null, $table->only(['code', 'name', 'area', 'capacity']));

            return $table;
        });
    }

    public function updateTable(DiningTable $table, array $data): DiningTable
    {
        return DB::transaction(function () use ($table, $data) {
            $old = $table->only(['code', 'name', 'area', 'capacity', 'status', 'is_active']);

            if (isset($data['code'])) {
                $code = strtoupper(trim((string) $data['code']));
                $exists = DiningTable::withTrashed()
                    ->where('tenant_id', $table->tenant_id)
                    ->where('branch_id', $table->branch_id)
                    ->where('code', $code)
                    ->where('id', '!=', $table->id)
                    ->exists();
                if ($exists) {
                    throw ValidationException::withMessages([
                        'code' => ['Kode meja sudah digunakan pada cabang ini.'],
                    ]);
                }
                $data['code'] = $code;
            }

            $table->update(collect($data)->only(['code', 'name', 'area', 'capacity', 'status', 'is_active'])->all());
            $this->audit->log('cafe.table_updated', $table, $old, $table->only(['code', 'name', 'area', 'capacity', 'status', 'is_active']));

            return $table->fresh(['activeTransaction:id,invoice_number,grand_total,status,created_at,customer_id']);
        });
    }

    public function updateTableStatus(DiningTable $table, string $status): DiningTable
    {
        return DB::transaction(function () use ($table, $status) {
            $locked = DiningTable::whereKey($table->id)->lockForUpdate()->firstOrFail();
            $oldStatus = $locked->status;

            $updates = ['status' => $status];
            if (in_array($status, ['available', 'cleaning'], true)) {
                $updates['active_transaction_id'] = null;
            }

            $locked->update($updates);

            $this->audit->log('cafe.table_status_updated', $locked, ['status' => $oldStatus], ['status' => $status]);

            return $locked->fresh(['activeTransaction:id,invoice_number,grand_total,status,created_at,customer_id']);
        });
    }

    public function deleteTable(DiningTable $table): void
    {
        if ($table->status === 'occupied' && $table->active_transaction_id !== null) {
            throw ValidationException::withMessages([
                'table' => ['Meja sedang terisi transaksi aktif dan tidak dapat dihapus.'],
            ]);
        }

        $old = $table->only(['code', 'name']);
        $table->delete();
        $this->audit->log('cafe.table_deleted', $table, $old, null);
    }

    public function getTableQrDetail(DiningTable $table): DiningTable
    {
        if (empty($table->qr_token)) {
            $table->update(['qr_token' => DiningTable::generateUniqueQrToken()]);
        }

        return $table->fresh([
            'branch:id,store_id,code,name',
            'branch.store:id,name,logo_path,currency',
            'activeTransaction:id,invoice_number,grand_total,status,created_at,customer_id,customer_name',
            'activeTransaction.customer:id,name',
        ]);
    }

    public function regenerateTableQr(DiningTable $table): DiningTable
    {
        return DB::transaction(function () use ($table) {
            /** @var DiningTable $locked */
            $locked = DiningTable::whereKey($table->id)->lockForUpdate()->firstOrFail();
            $oldSuffix = is_string($locked->qr_token) ? substr($locked->qr_token, -6) : null;
            $newToken = DiningTable::generateUniqueQrToken();

            $locked->update(['qr_token' => $newToken]);

            $this->audit->log('cafe.table_qr_regenerated', $locked, [
                'code' => $locked->code,
                'old_token_suffix' => $oldSuffix,
            ], [
                'code' => $locked->code,
                'new_token_suffix' => substr($newToken, -6),
            ]);

            return $locked->fresh([
                'branch:id,store_id,code,name',
                'branch.store:id,name,logo_path,currency',
                'activeTransaction:id,invoice_number,grand_total,status,created_at,customer_id,customer_name',
                'activeTransaction.customer:id,name',
            ]);
        });
    }

    public function listModifiers(?int $productId = null, bool $activeOnly = false): Collection
    {
        return ProductModifier::with('product:id,name,sku')
            ->when($productId !== null, function ($q) use ($productId) {
                $q->where(fn ($sub) => $sub->whereNull('product_id')->orWhere('product_id', $productId));
            })
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('group_name')
            ->orderBy('name')
            ->get();
    }

    public function createModifier(array $data): ProductModifier
    {
        $modifier = ProductModifier::create([
            'tenant_id' => $this->context->tenantId(),
            'product_id' => $data['product_id'] ?? null,
            'group_name' => trim((string) $data['group_name']),
            'name' => trim((string) $data['name']),
            'price' => round(max(0.0, (float) ($data['price'] ?? 0)), 2),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        $this->audit->log('cafe.modifier_created', $modifier, null, $modifier->only(['group_name', 'name', 'price', 'product_id']));

        return $modifier->load('product:id,name,sku');
    }

    public function updateModifier(ProductModifier $modifier, array $data): ProductModifier
    {
        $old = $modifier->only(['group_name', 'name', 'price', 'product_id', 'is_active']);
        $modifier->update(collect($data)->only(['product_id', 'group_name', 'name', 'price', 'is_active'])->all());
        $this->audit->log('cafe.modifier_updated', $modifier, $old, $modifier->only(['group_name', 'name', 'price', 'product_id', 'is_active']));

        return $modifier->fresh('product:id,name,sku');
    }

    public function deleteModifier(ProductModifier $modifier): void
    {
        $old = $modifier->only(['group_name', 'name', 'price']);
        $modifier->delete();
        $this->audit->log('cafe.modifier_deleted', $modifier, $old, null);
    }

    public function createKitchenTicketForTransaction(Transaction $transaction, bool $releaseTableOnComplete = true): ?KitchenTicket
    {
        if (!in_array($transaction->order_type, ['dine_in', 'takeaway'], true)) {
            return null;
        }

        return DB::transaction(function () use ($transaction, $releaseTableOnComplete) {
            $transaction->loadMissing(['items', 'diningTable', 'customer']);
            $resolvedCustomerName = $this->resolveTransactionCustomerName($transaction);

            // Sinkronisasi status meja untuk pesanan dine-in
            if ($transaction->order_type === 'dine_in' && $transaction->dining_table_id) {
                $table = DiningTable::whereKey($transaction->dining_table_id)->lockForUpdate()->first();
                if ($table) {
                    if ($transaction->status === 'held') {
                        $table->update([
                            'status' => 'occupied',
                            'active_transaction_id' => $transaction->id,
                        ]);
                    } elseif ($transaction->status === 'completed' && $releaseTableOnComplete) {
                        if ($table->active_transaction_id === null || (int) $table->active_transaction_id === (int) $transaction->id) {
                            $table->update([
                                'status' => 'available',
                                'active_transaction_id' => null,
                            ]);
                        }
                    }
                }
            }

            // Hindari duplikasi tiket dapur saat resume transaksi held
            $existing = KitchenTicket::where('transaction_id', $transaction->id)
                ->where('status', '!=', 'cancelled')
                ->first();

            $itemsSnapshot = $transaction->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'variant_name' => $item->variant_name,
                'quantity' => (float) $item->quantity,
                'unit_name' => $item->unit_name,
                'modifiers' => $item->modifiers ?? [],
                'notes' => $item->notes,
            ])->values()->all();

            if ($existing) {
                $existing->update([
                    'dining_table_id' => $transaction->dining_table_id,
                    'customer_name' => $resolvedCustomerName,
                    'order_type' => $transaction->order_type === 'takeaway' ? 'takeaway' : 'dine_in',
                    'items_snapshot' => $itemsSnapshot,
                    'notes' => $transaction->notes,
                ]);

                return $this->hydrateTicketCustomerName(
                    $existing->fresh([
                        'diningTable:id,code,name,area',
                        'transaction:id,invoice_number,status,customer_id,customer_name',
                        'transaction.customer:id,name,phone',
                    ])
                );
            }

            $ticketNumber = $this->generateTicketNumber($transaction->tenant_id);

            $ticket = KitchenTicket::create([
                'tenant_id' => $transaction->tenant_id,
                'branch_id' => $transaction->branch_id,
                'transaction_id' => $transaction->id,
                'dining_table_id' => $transaction->dining_table_id,
                'customer_name' => $resolvedCustomerName,
                'ticket_number' => $ticketNumber,
                'order_type' => $transaction->order_type === 'takeaway' ? 'takeaway' : 'dine_in',
                'status' => 'queued',
                'items_snapshot' => $itemsSnapshot,
                'notes' => $transaction->notes,
            ]);

            $transaction->update(['kitchen_status' => 'queued']);

            $this->audit->log('cafe.kitchen_ticket_created', $ticket, null, [
                'ticket_number' => $ticket->ticket_number,
                'transaction_id' => $transaction->id,
                'order_type' => $ticket->order_type,
                'dining_table_id' => $ticket->dining_table_id,
                'customer_name' => $ticket->customer_name,
            ]);

            return $this->hydrateTicketCustomerName(
                $ticket->load([
                    'diningTable:id,code,name,area',
                    'transaction:id,invoice_number,status,customer_id,customer_name',
                    'transaction.customer:id,name,phone',
                ])
            );
        });
    }

    /**
     * Membuat tiket dapur tambahan (antrean baru di KDS) khusus untuk pesanan tambahan
     * yang digabungkan ke open bill meja yang sedang berjalan.
     *
     * @param  array<int, \App\Models\TransactionItem>  $addedItems
     */
    public function createAdditionalKitchenTicketForItems(
        Transaction $transaction,
        array $addedItems,
        ?string $orderNotes = null,
        ?string $customerName = null
    ): KitchenTicket {
        return DB::transaction(function () use ($transaction, $addedItems, $orderNotes, $customerName) {
            $transaction->loadMissing(['diningTable', 'customer']);
            $resolvedCustomerName = (is_string($customerName) && trim($customerName) !== '')
                ? trim($customerName)
                : $this->resolveTransactionCustomerName($transaction);

            $itemsSnapshot = collect($addedItems)->map(fn ($item) => [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'variant_name' => $item->variant_name,
                'quantity' => (float) $item->quantity,
                'unit_name' => $item->unit_name,
                'modifiers' => $item->modifiers ?? [],
                'notes' => $item->notes,
            ])->values()->all();

            $ticketNumber = $this->generateTicketNumber($transaction->tenant_id);

            $ticket = KitchenTicket::create([
                'tenant_id' => $transaction->tenant_id,
                'branch_id' => $transaction->branch_id,
                'transaction_id' => $transaction->id,
                'dining_table_id' => $transaction->dining_table_id,
                'customer_name' => $resolvedCustomerName,
                'ticket_number' => $ticketNumber,
                'order_type' => $transaction->order_type === 'takeaway' ? 'takeaway' : 'dine_in',
                'status' => 'queued',
                'items_snapshot' => $itemsSnapshot,
                'notes' => (is_string($orderNotes) && trim($orderNotes) !== '') ? trim($orderNotes) : null,
            ]);

            $transaction->update(['kitchen_status' => 'queued']);

            $this->audit->log('cafe.kitchen_ticket_created', $ticket, null, [
                'ticket_number' => $ticket->ticket_number,
                'transaction_id' => $transaction->id,
                'order_type' => $ticket->order_type,
                'dining_table_id' => $ticket->dining_table_id,
                'customer_name' => $ticket->customer_name,
                'additional_order' => true,
            ]);

            return $this->hydrateTicketCustomerName(
                $ticket->load([
                    'diningTable:id,code,name,area',
                    'transaction:id,invoice_number,status,customer_id,customer_name',
                    'transaction.customer:id,name,phone',
                ])
            );
        });
    }

    public function releaseTableForTransaction(Transaction $transaction): void
    {
        if (!$transaction->dining_table_id) {
            return;
        }

        $table = DiningTable::whereKey($transaction->dining_table_id)->lockForUpdate()->first();
        if ($table && (int) $table->active_transaction_id === (int) $transaction->id) {
            $table->update([
                'status' => 'available',
                'active_transaction_id' => null,
            ]);
        }

        KitchenTicket::where('transaction_id', $transaction->id)
            ->whereIn('status', ['queued', 'preparing', 'ready'])
            ->update(['status' => 'cancelled']);
    }

    public function listKitchenTickets(?int $branchId = null, ?string $status = null, bool $includeClosed = false): Collection
    {
        $resolvedBranchId = $branchId ?? $this->context->branchId();

        return KitchenTicket::with([
            'diningTable:id,code,name,area,status',
            'transaction:id,invoice_number,status,customer_id,customer_name,grand_total,payment_choice,payment_verification_status',
            'transaction.customer:id,name,phone',
        ])
            // Eksplisit kecualikan pesanan QRIS Statis yang pembayarannya belum diverifikasi kasir
            ->whereHas('transaction', function ($tq) {
                $tq->where(function ($sub) {
                    $sub->where('payment_choice', '!=', 'qris_static')
                        ->orWhereNull('payment_choice')
                        ->orWhere('payment_verification_status', 'verified');
                });
            })
            ->when($resolvedBranchId, fn ($q) => $q->where('branch_id', $resolvedBranchId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when(!$status && !$includeClosed, fn ($q) => $q->whereIn('status', ['queued', 'preparing', 'ready']))
            ->orderBy('created_at')
            ->get()
            ->each(fn (KitchenTicket $ticket) => $this->hydrateTicketCustomerName($ticket));
    }

    public function updateTicketStatus(KitchenTicket $ticket, string $newStatus): KitchenTicket
    {
        return DB::transaction(function () use ($ticket, $newStatus) {
            /** @var KitchenTicket $locked */
            $locked = KitchenTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $current = $locked->status;

            if ($current === $newStatus) {
                return $this->hydrateTicketCustomerName(
                    $locked->load([
                        'diningTable:id,code,name,area',
                        'transaction:id,invoice_number,status,customer_id,customer_name',
                        'transaction.customer:id,name,phone',
                    ])
                );
            }

            $allowed = [
                'queued' => ['preparing', 'ready', 'cancelled'],
                'preparing' => ['ready', 'served', 'cancelled'],
                'ready' => ['served', 'cancelled'],
                'served' => [],
                'cancelled' => [],
            ];

            if (!in_array($newStatus, $allowed[$current] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Transisi status tiket dapur dari '{$current}' ke '{$newStatus}' tidak valid."],
                ]);
            }

            $updates = ['status' => $newStatus];
            if ($newStatus === 'preparing' && !$locked->prepared_at) {
                $updates['prepared_at'] = now();
            }
            if ($newStatus === 'ready') {
                $updates['prepared_at'] = $locked->prepared_at ?? now();
                $updates['ready_at'] = now();
            }
            if ($newStatus === 'served') {
                $updates['prepared_at'] = $locked->prepared_at ?? now();
                $updates['ready_at'] = $locked->ready_at ?? now();
                $updates['served_at'] = now();
            }

            $locked->update($updates);
            $locked->transaction()->update(['kitchen_status' => $newStatus]);

            $this->audit->log('cafe.kitchen_ticket_status_updated', $locked, ['status' => $current], ['status' => $newStatus]);

            return $this->hydrateTicketCustomerName(
                $locked->fresh([
                    'diningTable:id,code,name,area',
                    'transaction:id,invoice_number,status,customer_id,customer_name',
                    'transaction.customer:id,name,phone',
                ])
            );
        });
    }

    private function resolveTransactionCustomerName(Transaction $transaction): ?string
    {
        if (is_string($transaction->customer_name) && trim($transaction->customer_name) !== '') {
            return trim($transaction->customer_name);
        }

        $linked = $transaction->customer?->name;

        return (is_string($linked) && trim($linked) !== '') ? trim($linked) : null;
    }

    private function hydrateTicketCustomerName(KitchenTicket $ticket): KitchenTicket
    {
        $resolved = (is_string($ticket->customer_name) && trim($ticket->customer_name) !== '')
            ? trim($ticket->customer_name)
            : ($ticket->transaction?->customer_name ?: $ticket->transaction?->customer?->name ?: null);

        $ticket->setAttribute('customer_name', (is_string($resolved) && trim($resolved) !== '') ? trim($resolved) : null);

        return $ticket;
    }

    private function generateTicketNumber(int $tenantId): string
    {
        $prefix = 'KOT-' . now()->format('Ymd') . '-';

        $last = KitchenTicket::where('tenant_id', $tenantId)
            ->where('ticket_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('ticket_number');

        $nextSeq = 1;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $nextSeq = ((int) substr($last, strlen($prefix))) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
