<?php

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashSessionService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditService $audit
    ) {}

    public function findOpenSession(User $user, ?int $branchId = null): ?CashSession
    {
        $resolvedBranchId = $branchId ?? $this->context->branchId() ?? $user->branch_id;
        if (!$resolvedBranchId) {
            return null;
        }

        return CashSession::where('branch_id', $resolvedBranchId)
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();
    }

    public function getActive(User $user, ?int $branchId = null): ?CashSession
    {
        $session = $this->findOpenSession($user, $branchId);
        if (!$session) {
            return null;
        }

        $summary = $this->computeSummary($session);
        $session->load(['user:id,name', 'branch:id,code,name', 'movements' => fn ($q) => $q->with('user:id,name')->latest('created_at')]);

        foreach ($summary as $key => $value) {
            $session->setAttribute($key, number_format($value, 2, '.', ''));
        }

        return $session;
    }

    public function open(float $openingCash, ?string $notes, User $user): CashSession
    {
        return DB::transaction(function () use ($openingCash, $notes, $user) {
            $tenantId = $this->context->tenantId() ?? $user->tenant_id;
            $storeId = $this->context->storeId() ?? $user->store_id;
            $branchId = $this->context->branchId() ?? $user->branch_id;

            if (!$branchId && $storeId) {
                $branchId = Branch::where('store_id', $storeId)
                    ->where('is_active', true)
                    ->orderByDesc('is_main')
                    ->value('id');
            }

            if (!$tenantId || !$storeId || !$branchId) {
                throw ValidationException::withMessages([
                    'branch_id' => ['Konteks toko atau cabang aktif tidak ditemukan.'],
                ]);
            }

            $existing = CashSession::where('branch_id', $branchId)
                ->where('user_id', $user->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'status' => ["Anda masih memiliki shift kasir aktif ({$existing->session_number}) di cabang ini."],
                ]);
            }

            $opening = round(max(0.0, $openingCash), 2);
            $session = CashSession::create([
                'tenant_id' => $tenantId,
                'store_id' => $storeId,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'session_number' => $this->generateSessionNumber($tenantId),
                'status' => 'open',
                'opening_cash' => $opening,
                'cash_sales_total' => 0,
                'cash_in_total' => 0,
                'cash_out_total' => 0,
                'cash_refund_total' => 0,
                'expected_cash' => $opening,
                'opened_at' => now(),
                'notes' => $notes,
            ]);

            $this->audit->log('cash_session.opened', $session, null, [
                'session_number' => $session->session_number,
                'opening_cash' => $opening,
                'branch_id' => $branchId,
            ]);

            return $session->fresh(['user:id,name', 'branch:id,code,name', 'movements']);
        });
    }

    public function addMovement(
        CashSession $session,
        string $type,
        float $amount,
        ?string $category,
        ?string $notes,
        User $user,
        ?string $refType = null,
        ?int $refId = null
    ): CashMovement {
        return DB::transaction(function () use ($session, $type, $amount, $category, $notes, $user, $refType, $refId) {
            /** @var CashSession $locked */
            $locked = CashSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'open') {
                throw ValidationException::withMessages([
                    'status' => ['Tidak dapat mencatat kas karena shift sudah ditutup.'],
                ]);
            }

            if (!in_array($type, ['cash_in', 'cash_out'], true)) {
                throw ValidationException::withMessages([
                    'type' => ['Tipe pergerakan kas harus cash_in atau cash_out.'],
                ]);
            }

            $cleanAmount = round($amount, 2);
            if ($cleanAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal pergerakan kas harus lebih dari 0.'],
                ]);
            }

            $movement = CashMovement::create([
                'tenant_id' => $locked->tenant_id,
                'cash_session_id' => $locked->id,
                'user_id' => $user->id,
                'type' => $type,
                'amount' => $cleanAmount,
                'category' => $category,
                'reference_type' => $refType,
                'reference_id' => $refId,
                'notes' => $notes,
                'created_at' => now(),
            ]);

            $this->audit->log('cash_movement.recorded', $movement, null, [
                'cash_session_id' => $locked->id,
                'type' => $type,
                'amount' => $cleanAmount,
                'category' => $category,
            ]);

            return $movement->load('user:id,name');
        });
    }

    /**
     * @return array{cash_sales_total: float, cash_in_total: float, cash_out_total: float, cash_refund_total: float, expected_cash: float}
     */
    public function computeSummary(CashSession $session): array
    {
        $validStatuses = ['completed', 'partial_return', 'returned'];

        $txIds = Transaction::where('cash_session_id', $session->id)
            ->whereIn('status', $validStatuses)
            ->pluck('id');

        $cashPayments = 0.0;
        $changeTotal = 0.0;

        if ($txIds->isNotEmpty()) {
            $cashPayments = (float) DB::table('payments')
                ->where('tenant_id', $session->tenant_id)
                ->whereIn('transaction_id', $txIds)
                ->where('method_type', 'cash')
                ->where('status', 'paid')
                ->sum('amount');

            $changeTotal = (float) DB::table('transactions')
                ->where('tenant_id', $session->tenant_id)
                ->whereIn('id', $txIds)
                ->sum('change_amount');
        }

        $cashSalesTotal = round(max(0.0, $cashPayments - $changeTotal), 2);

        $cashInTotal = round((float) CashMovement::where('cash_session_id', $session->id)
            ->where('type', 'cash_in')
            ->sum('amount'), 2);

        $cashOutTotal = round((float) CashMovement::where('cash_session_id', $session->id)
            ->where('type', 'cash_out')
            ->sum('amount'), 2);

        $cashRefundTotal = round((float) SalesReturn::where('cash_session_id', $session->id)
            ->where('refund_method', 'cash')
            ->sum('total_refund'), 2);

        $openingCash = round((float) $session->opening_cash, 2);
        $expectedCash = round(
            $openingCash + $cashSalesTotal + $cashInTotal - $cashOutTotal - $cashRefundTotal,
            2
        );

        return [
            'cash_sales_total' => $cashSalesTotal,
            'cash_in_total' => $cashInTotal,
            'cash_out_total' => $cashOutTotal,
            'cash_refund_total' => $cashRefundTotal,
            'expected_cash' => $expectedCash,
        ];
    }

    public function close(CashSession $session, float $actualCash, ?string $notes, User $actor): CashSession
    {
        return DB::transaction(function () use ($session, $actualCash, $notes, $actor) {
            /** @var CashSession $locked */
            $locked = CashSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'open') {
                throw ValidationException::withMessages([
                    'status' => ['Shift kasir ini sudah ditutup sebelumnya.'],
                ]);
            }

            $summary = $this->computeSummary($locked);
            $actual = round(max(0.0, $actualCash), 2);
            $variance = round($actual - $summary['expected_cash'], 2);

            $mergedNotes = $locked->notes;
            if ($notes !== null && trim($notes) !== '') {
                $mergedNotes = $mergedNotes
                    ? trim($mergedNotes) . "\n[Tutup Shift] " . trim($notes)
                    : trim($notes);
            }

            $locked->update([
                'status' => 'closed',
                'cash_sales_total' => $summary['cash_sales_total'],
                'cash_in_total' => $summary['cash_in_total'],
                'cash_out_total' => $summary['cash_out_total'],
                'cash_refund_total' => $summary['cash_refund_total'],
                'expected_cash' => $summary['expected_cash'],
                'actual_cash' => $actual,
                'variance' => $variance,
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'notes' => $mergedNotes,
            ]);

            $this->audit->log('cash_session.closed', $locked, ['status' => 'open'], [
                'session_number' => $locked->session_number,
                'expected_cash' => $summary['expected_cash'],
                'actual_cash' => $actual,
                'variance' => $variance,
                'closed_by' => $actor->id,
            ]);

            return $locked->fresh(['user:id,name', 'closedBy:id,name', 'branch:id,code,name', 'movements.user:id,name']);
        });
    }

    private function generateSessionNumber(int $tenantId): string
    {
        $prefix = 'SHF-' . now()->format('Ymd') . '-';

        $last = CashSession::where('tenant_id', $tenantId)
            ->where('session_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('session_number');

        $nextSeq = 1;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $nextSeq = ((int) substr($last, strlen($prefix))) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
