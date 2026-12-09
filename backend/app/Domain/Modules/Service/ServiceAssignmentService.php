<?php

namespace App\Domain\Modules\Service;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\Customer;
use App\Models\ServiceAssignment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceAssignmentService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditService $audit
    ) {}

    /**
     * @param  array<int, array{item: TransactionItem, product_type: string, assigned_user_id?: int|null, scheduled_at?: string|null, notes?: string|null, create_service_assignment?: bool}>  $itemRecords
     * @return array<int, ServiceAssignment>
     */
    public function createAssignmentsForTransaction(Transaction $transaction, array $itemRecords): array
    {
        $created = [];

        foreach ($itemRecords as $entry) {
            if (($entry['product_type'] ?? '') !== 'service') {
                continue;
            }

            $assignedUserId = !empty($entry['assigned_user_id']) ? (int) $entry['assigned_user_id'] : null;
            $explicitCreate = (bool) ($entry['create_service_assignment'] ?? false);
            $isServiceOrder = $transaction->order_type === 'service';

            if ($assignedUserId === null && !$explicitCreate && !$isServiceOrder) {
                continue;
            }

            if ($assignedUserId !== null) {
                $this->assertStaffInTenant($assignedUserId, $transaction->tenant_id);
            }

            /** @var TransactionItem $txItem */
            $txItem = $entry['item'];

            $existing = ServiceAssignment::where('transaction_item_id', $txItem->id)->first();
            if ($existing) {
                $existing->update([
                    'assigned_user_id' => $assignedUserId ?? $existing->assigned_user_id,
                    'customer_id' => $transaction->customer_id,
                    'service_price' => $txItem->subtotal,
                    'scheduled_at' => !empty($entry['scheduled_at']) ? Carbon::parse((string) $entry['scheduled_at']) : $existing->scheduled_at,
                    'notes' => $entry['notes'] ?? $existing->notes,
                ]);
                $created[] = $existing;
                continue;
            }

            $assignment = ServiceAssignment::create([
                'tenant_id' => $transaction->tenant_id,
                'branch_id' => $transaction->branch_id,
                'transaction_id' => $transaction->id,
                'transaction_item_id' => $txItem->id,
                'customer_id' => $transaction->customer_id,
                'product_id' => $txItem->product_id,
                'assigned_user_id' => $assignedUserId,
                'service_name' => $txItem->product_name,
                'service_price' => $txItem->subtotal,
                'status' => 'pending',
                'scheduled_at' => !empty($entry['scheduled_at']) ? Carbon::parse((string) $entry['scheduled_at']) : null,
                'notes' => isset($entry['notes']) && $entry['notes'] !== '' ? (string) $entry['notes'] : $txItem->notes,
            ]);

            $this->audit->log('service.assignment_created', $assignment, null, [
                'transaction_id' => $transaction->id,
                'service_name' => $assignment->service_name,
                'assigned_user_id' => $assignment->assigned_user_id,
            ]);

            $created[] = $assignment;
        }

        return $created;
    }

    public function createManual(array $data): ServiceAssignment
    {
        return DB::transaction(function () use ($data) {
            $tenantId = $this->context->tenantId();
            /** @var Transaction $tx */
            $tx = Transaction::findOrFail($data['transaction_id']);
            /** @var TransactionItem $txItem */
            $txItem = TransactionItem::where('transaction_id', $tx->id)->findOrFail($data['transaction_item_id']);

            $assignedUserId = !empty($data['assigned_user_id']) ? (int) $data['assigned_user_id'] : null;
            if ($assignedUserId !== null) {
                $this->assertStaffInTenant($assignedUserId, $tenantId);
            }

            $assignment = ServiceAssignment::create([
                'tenant_id' => $tenantId,
                'branch_id' => $tx->branch_id,
                'transaction_id' => $tx->id,
                'transaction_item_id' => $txItem->id,
                'customer_id' => $data['customer_id'] ?? $tx->customer_id,
                'product_id' => $txItem->product_id,
                'assigned_user_id' => $assignedUserId,
                'service_name' => $data['service_name'] ?? $txItem->product_name,
                'service_price' => $data['service_price'] ?? $txItem->subtotal,
                'status' => $data['status'] ?? 'pending',
                'scheduled_at' => !empty($data['scheduled_at']) ? Carbon::parse((string) $data['scheduled_at']) : null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->audit->log('service.assignment_created', $assignment, null, $assignment->only(['transaction_id', 'service_name', 'assigned_user_id', 'status']));

            return $assignment->load(['assignedUser:id,name', 'customer:id,name,phone', 'transaction:id,invoice_number,status', 'product:id,name,sku']);
        });
    }

    public function updateStatus(
        ServiceAssignment $assignment,
        ?string $status,
        ?int $assignedUserId,
        ?string $notes,
        ?string $scheduledAt = null,
        bool $hasAssignedUserKey = false,
        bool $hasNotesKey = false,
        bool $hasScheduledKey = false
    ): ServiceAssignment {
        return DB::transaction(function () use (
            $assignment,
            $status,
            $assignedUserId,
            $notes,
            $scheduledAt,
            $hasAssignedUserKey,
            $hasNotesKey,
            $hasScheduledKey
        ) {
            /** @var ServiceAssignment $locked */
            $locked = ServiceAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $old = $locked->only(['status', 'assigned_user_id', 'notes']);

            $updates = [];
            if ($hasAssignedUserKey) {
                if ($assignedUserId !== null) {
                    $this->assertStaffInTenant($assignedUserId, $locked->tenant_id);
                }
                $updates['assigned_user_id'] = $assignedUserId;
            }
            if ($hasNotesKey) {
                $updates['notes'] = $notes;
            }
            if ($hasScheduledKey) {
                $updates['scheduled_at'] = $scheduledAt ? Carbon::parse($scheduledAt) : null;
            }
            if ($status !== null) {
                $updates['status'] = $status;
                if ($status === 'in_progress' && !$locked->started_at) {
                    $updates['started_at'] = now();
                }
                if ($status === 'completed') {
                    $updates['started_at'] = $locked->started_at ?? now();
                    $updates['completed_at'] = now();
                }
            }

            $locked->update($updates);
            $this->audit->log('service.assignment_updated', $locked, $old, $locked->only(['status', 'assigned_user_id', 'notes']));

            return $locked->fresh([
                'assignedUser:id,name',
                'customer:id,name,phone',
                'transaction:id,invoice_number,status,created_at',
                'product:id,name,sku',
            ]);
        });
    }

    public function listAssignments(array $filters = []): Collection
    {
        $branchId = $this->context->branchId();

        return ServiceAssignment::with([
            'assignedUser:id,name',
            'customer:id,name,phone',
            'transaction:id,invoice_number,status,created_at',
            'product:id,name,sku',
        ])
            ->when($branchId && empty($filters['all_branches']), fn ($q) => $q->where('branch_id', $branchId))
            ->when(!empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(!empty($filters['assigned_user_id']), fn ($q) => $q->where('assigned_user_id', (int) $filters['assigned_user_id']))
            ->when(!empty($filters['customer_id']), fn ($q) => $q->where('customer_id', (int) $filters['customer_id']))
            ->when(!empty($filters['date_from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['date_from']))
            ->when(!empty($filters['date_to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['date_to']))
            ->orderByRaw("CASE status WHEN 'in_progress' THEN 1 WHEN 'pending' THEN 2 WHEN 'completed' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get();
    }

    public function customerHistory(Customer $customer): Collection
    {
        return ServiceAssignment::with([
            'assignedUser:id,name',
            'product:id,name,sku',
            'transaction:id,invoice_number,status,grand_total,created_at',
        ])
            ->where('customer_id', $customer->id)
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function staffSummary(?string $dateFrom, ?string $dateTo): array
    {
        $branchId = $this->context->branchId();

        $rows = ServiceAssignment::with('assignedUser:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
            ->get();

        return $rows
            ->groupBy(fn (ServiceAssignment $a) => $a->assigned_user_id ?? 0)
            ->map(function ($group, $staffId) {
                $first = $group->first();
                $completed = $group->where('status', 'completed');

                return [
                    'staff_id' => $staffId ?: null,
                    'staff_name' => $first?->assignedUser?->name ?? 'Belum Ditugaskan',
                    'total_jobs' => $group->count(),
                    'pending_jobs' => $group->where('status', 'pending')->count(),
                    'in_progress_jobs' => $group->where('status', 'in_progress')->count(),
                    'completed_jobs' => $completed->count(),
                    'cancelled_jobs' => $group->where('status', 'cancelled')->count(),
                    'total_service_value' => round((float) $group->where('status', '!=', 'cancelled')->sum('service_price'), 2),
                    'completed_service_value' => round((float) $completed->sum('service_price'), 2),
                ];
            })
            ->sortByDesc('completed_service_value')
            ->values()
            ->all();
    }

    private function assertStaffInTenant(int $userId, int $tenantId): void
    {
        $exists = User::where('tenant_id', $tenantId)
            ->where('id', $userId)
            ->where('is_active', true)
            ->exists();

        if (!$exists) {
            throw ValidationException::withMessages([
                'assigned_user_id' => ['Karyawan/staf tidak ditemukan atau tidak aktif pada tenant ini.'],
            ]);
        }
    }
}
