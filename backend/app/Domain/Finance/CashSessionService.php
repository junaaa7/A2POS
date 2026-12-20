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
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashSessionService
{
    public const ERROR_CODE_REQUIRED = 'CASH_SESSION_REQUIRED';
    public const MESSAGE_REQUIRED = 'Shift kasir belum dibuka. Silakan buka shift dan masukkan modal awal laci terlebih dahulu.';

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

    /**
     * Memastikan kasir yang sedang bertugas memiliki shift kasir aktif di cabang terkait.
     * Menolak dengan HTTP 422 + error_code CASH_SESSION_REQUIRED jika belum dibuka.
     */
    public function requireOpenSession(User $user, ?int $branchId = null): CashSession
    {
        $session = $this->findOpenSession($user, $branchId);
        if (!$session) {
            throw new HttpResponseException(response()->json([
                'message' => self::MESSAGE_REQUIRED,
                'error_code' => self::ERROR_CODE_REQUIRED,
                'errors' => [
                    'cash_session' => [self::MESSAGE_REQUIRED],
                ],
            ], 422));
        }

        return $session;
    }

    public function getActive(User $user, ?int $branchId = null): ?CashSession
    {
        $session = $this->findOpenSession($user, $branchId);
        if (!$session) {
            return null;
        }

        $summary = $this->computeSummary($session);
        $session->load(['user:id,name', 'branch:id,code,name', 'movements' => fn ($q) => $q->with('user:id,name')->latest('created_at')]);

        return $this->applySummaryToSession($session, $summary, true);
    }

    /**
     * Detail lengkap shift kasir untuk kebutuhan Z-Report (aktif maupun tertutup).
     *
     * @return array{session: CashSession, movements: Collection, summary: array<string, mixed>}
     */
    public function getDetail(CashSession $session): array
    {
        $session->load([
            'user:id,name',
            'closedBy:id,name',
            'branch:id,code,name',
            'movements' => fn ($q) => $q->with('user:id,name')->latest('created_at'),
        ]);

        $summary = $this->computeSummary($session);
        $this->applySummaryToSession($session, $summary, $session->status === 'open');

        return [
            'session' => $session,
            'movements' => $session->movements,
            'summary' => $summary,
        ];
    }

    public function open(float $openingCash, ?string $notes, User $user): CashSession
    {
        if ($openingCash <= 0) {
            throw ValidationException::withMessages([
                'opening_cash' => ['Modal awal laci kasir harus lebih dari Rp 0.'],
            ]);
        }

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

            $fresh = $session->fresh(['user:id,name', 'branch:id,code,name', 'movements']);
            $summary = $this->computeSummary($fresh);

            return $this->applySummaryToSession($fresh, $summary, true);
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
     * @return array{
     *     cash_sales_total: float,
     *     cash_in_total: float,
     *     cash_out_total: float,
     *     cash_refund_total: float,
     *     expected_cash: float,
     *     payment_breakdown: array<int, array{
     *         method_code: string,
     *         method_name: string,
     *         method_type: string,
     *         transaction_count: int,
     *         gross_amount: float,
     *         change_amount: float,
     *         net_amount: float
     *     }>,
     *     non_cash_breakdown: array{
     *         qris_total: float,
     *         transfer_total: float,
     *         card_total: float,
     *         other_non_cash_total: float,
     *         qris_count: int,
     *         transfer_count: int,
     *         card_count: int,
     *         other_non_cash_count: int
     *     },
     *     non_cash_sales_total: float,
     *     non_cash_refund_total: float,
     *     total_sales_gross: float,
     *     total_sales_net: float,
     *     transaction_count: int
     * }
     */
    public function computeSummary(CashSession $session): array
    {
        $validStatuses = ['completed', 'partial_return', 'returned'];

        $transactions = Transaction::where('cash_session_id', $session->id)
            ->whereIn('status', $validStatuses)
            ->get(['id', 'change_amount']);

        $transactionCount = $transactions->count();
        $txIds = $transactions->pluck('id');
        $txChangeMap = $transactions->mapWithKeys(fn ($tx) => [(int) $tx->id => (float) $tx->change_amount])->all();

        $cashPayments = 0.0;
        $changeTotal = round((float) $transactions->sum('change_amount'), 2);

        /** @var array<string, array{method_code: string, method_name: string, method_type: string, tx_ids: array<int, bool>, gross_amount: float, change_amount: float}> $breakdownMap */
        $breakdownMap = [];
        $allocatedChangeTxIds = [];

        $nonCashTypeTotals = [
            'qris' => 0.0,
            'transfer' => 0.0,
            'card' => 0.0,
            'other' => 0.0,
        ];
        $nonCashTypeTxIds = [
            'qris' => [],
            'transfer' => [],
            'card' => [],
            'other' => [],
        ];

        if ($txIds->isNotEmpty()) {
            $payments = DB::table('payments')
                ->where('tenant_id', $session->tenant_id)
                ->whereIn('transaction_id', $txIds)
                ->where('status', 'paid')
                ->select(['transaction_id', 'method_code', 'method_name', 'method_type', 'amount'])
                ->get();

            foreach ($payments as $payment) {
                $txId = (int) $payment->transaction_id;
                $methodType = in_array($payment->method_type, ['cash', 'qris', 'transfer', 'card', 'other'], true)
                    ? (string) $payment->method_type
                    : 'other';
                $methodCode = (string) ($payment->method_code ?: $methodType);
                $methodName = (string) ($payment->method_name ?: ucfirst($methodType));
                $amount = (float) $payment->amount;

                $groupKey = $methodType . '|' . $methodCode;
                if (!isset($breakdownMap[$groupKey])) {
                    $breakdownMap[$groupKey] = [
                        'method_code' => $methodCode,
                        'method_name' => $methodName,
                        'method_type' => $methodType,
                        'tx_ids' => [],
                        'gross_amount' => 0.0,
                        'change_amount' => 0.0,
                    ];
                }

                $breakdownMap[$groupKey]['tx_ids'][$txId] = true;
                $breakdownMap[$groupKey]['gross_amount'] += $amount;

                if ($methodType === 'cash') {
                    $cashPayments += $amount;
                    if (!isset($allocatedChangeTxIds[$txId])) {
                        $breakdownMap[$groupKey]['change_amount'] += $txChangeMap[$txId] ?? 0.0;
                        $allocatedChangeTxIds[$txId] = true;
                    }
                } else {
                    $nonCashTypeTotals[$methodType] += $amount;
                    $nonCashTypeTxIds[$methodType][$txId] = true;
                }
            }
        }

        $typeSortOrder = [
            'cash' => 1,
            'qris' => 2,
            'transfer' => 3,
            'card' => 4,
            'other' => 5,
        ];

        $paymentBreakdown = array_values(array_map(function (array $entry): array {
            $gross = round($entry['gross_amount'], 2);
            $change = $entry['method_type'] === 'cash' ? round($entry['change_amount'], 2) : 0.0;
            $net = round(max(0.0, $gross - $change), 2);

            return [
                'method_code' => $entry['method_code'],
                'method_name' => $entry['method_name'],
                'method_type' => $entry['method_type'],
                'transaction_count' => count($entry['tx_ids']),
                'gross_amount' => $gross,
                'change_amount' => $change,
                'net_amount' => $net,
            ];
        }, $breakdownMap));

        usort($paymentBreakdown, function (array $a, array $b) use ($typeSortOrder): int {
            $orderA = $typeSortOrder[$a['method_type']] ?? 99;
            $orderB = $typeSortOrder[$b['method_type']] ?? 99;
            if ($orderA !== $orderB) {
                return $orderA <=> $orderB;
            }
            return strcmp($a['method_name'], $b['method_name']);
        });

        // Formula tunai laci dijaga identik (non-tunai TIDAK PERNAH masuk ke expected_cash)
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

        $nonCashRefundTotal = round((float) SalesReturn::where('cash_session_id', $session->id)
            ->where('refund_method', '!=', 'cash')
            ->sum('total_refund'), 2);

        $openingCash = round((float) $session->opening_cash, 2);
        $expectedCash = round(
            $openingCash + $cashSalesTotal + $cashInTotal - $cashOutTotal - $cashRefundTotal,
            2
        );

        $qrisTotal = round($nonCashTypeTotals['qris'], 2);
        $transferTotal = round($nonCashTypeTotals['transfer'], 2);
        $cardTotal = round($nonCashTypeTotals['card'], 2);
        $otherNonCashTotal = round($nonCashTypeTotals['other'], 2);

        $nonCashSalesTotal = round($qrisTotal + $transferTotal + $cardTotal + $otherNonCashTotal, 2);
        $totalSalesGross = round($cashSalesTotal + $nonCashSalesTotal, 2);
        $totalSalesNet = round($totalSalesGross - ($cashRefundTotal + $nonCashRefundTotal), 2);

        return [
            'cash_sales_total' => $cashSalesTotal,
            'cash_in_total' => $cashInTotal,
            'cash_out_total' => $cashOutTotal,
            'cash_refund_total' => $cashRefundTotal,
            'expected_cash' => $expectedCash,
            'payment_breakdown' => $paymentBreakdown,
            'non_cash_breakdown' => [
                'qris_total' => $qrisTotal,
                'transfer_total' => $transferTotal,
                'card_total' => $cardTotal,
                'other_non_cash_total' => $otherNonCashTotal,
                'qris_count' => count($nonCashTypeTxIds['qris']),
                'transfer_count' => count($nonCashTypeTxIds['transfer']),
                'card_count' => count($nonCashTypeTxIds['card']),
                'other_non_cash_count' => count($nonCashTypeTxIds['other']),
            ],
            'non_cash_sales_total' => $nonCashSalesTotal,
            'non_cash_refund_total' => $nonCashRefundTotal,
            'total_sales_gross' => $totalSalesGross,
            'total_sales_net' => $totalSalesNet,
            'transaction_count' => $transactionCount,
        ];
    }

    /**
     * Menambahkan metrik non-tunai & omzet gabungan pada daftar shift secara batch (tanpa N+1 query).
     *
     * @param Collection<int, CashSession> $sessions
     */
    public function attachListingMetrics(Collection $sessions): void
    {
        if ($sessions->isEmpty()) {
            return;
        }

        $sessionIds = $sessions->pluck('id')->all();
        $tenantId = (int) $sessions->first()->tenant_id;
        $validStatuses = ['completed', 'partial_return', 'returned'];

        $txAgg = DB::table('transactions')
            ->where('tenant_id', $tenantId)
            ->whereIn('cash_session_id', $sessionIds)
            ->whereIn('status', $validStatuses)
            ->groupBy('cash_session_id')
            ->selectRaw('cash_session_id, COUNT(*) as tx_count, COALESCE(SUM(change_amount), 0) as total_change')
            ->get()
            ->keyBy('cash_session_id');

        $payAggRows = DB::table('payments')
            ->join('transactions', 'transactions.id', '=', 'payments.transaction_id')
            ->where('payments.tenant_id', $tenantId)
            ->where('transactions.tenant_id', $tenantId)
            ->whereIn('transactions.cash_session_id', $sessionIds)
            ->whereIn('transactions.status', $validStatuses)
            ->where('payments.status', 'paid')
            ->groupBy('transactions.cash_session_id', 'payments.method_type')
            ->selectRaw('transactions.cash_session_id, payments.method_type, COALESCE(SUM(payments.amount), 0) as total_amount')
            ->get();

        $payBySession = [];
        foreach ($payAggRows as $row) {
            $sid = (int) $row->cash_session_id;
            $type = in_array($row->method_type, ['cash', 'qris', 'transfer', 'card', 'other'], true)
                ? (string) $row->method_type
                : 'other';
            $payBySession[$sid][$type] = ($payBySession[$sid][$type] ?? 0.0) + (float) $row->total_amount;
        }

        $retAggRows = DB::table('returns')
            ->where('tenant_id', $tenantId)
            ->whereIn('cash_session_id', $sessionIds)
            ->groupBy('cash_session_id', 'refund_method')
            ->selectRaw('cash_session_id, refund_method, COALESCE(SUM(total_refund), 0) as total_refund')
            ->get();

        $cashRefundBySession = [];
        $nonCashRefundBySession = [];
        foreach ($retAggRows as $row) {
            $sid = (int) $row->cash_session_id;
            if ($row->refund_method === 'cash') {
                $cashRefundBySession[$sid] = ($cashRefundBySession[$sid] ?? 0.0) + (float) $row->total_refund;
            } else {
                $nonCashRefundBySession[$sid] = ($nonCashRefundBySession[$sid] ?? 0.0) + (float) $row->total_refund;
            }
        }

        $openSessionIds = $sessions->where('status', 'open')->pluck('id')->all();
        $movBySession = [];
        if (!empty($openSessionIds)) {
            $movRows = DB::table('cash_movements')
                ->where('tenant_id', $tenantId)
                ->whereIn('cash_session_id', $openSessionIds)
                ->groupBy('cash_session_id', 'type')
                ->selectRaw('cash_session_id, type, COALESCE(SUM(amount), 0) as total_amount')
                ->get();

            foreach ($movRows as $row) {
                $sid = (int) $row->cash_session_id;
                $movBySession[$sid][$row->type] = (float) $row->total_amount;
            }
        }

        foreach ($sessions as $session) {
            $sid = (int) $session->id;
            $txRow = $txAgg->get($sid);
            $txCount = $txRow ? (int) $txRow->tx_count : 0;
            $changeTotal = $txRow ? round((float) $txRow->total_change, 2) : 0.0;

            $cashGross = $payBySession[$sid]['cash'] ?? 0.0;
            $qrisTotal = round($payBySession[$sid]['qris'] ?? 0.0, 2);
            $transferTotal = round($payBySession[$sid]['transfer'] ?? 0.0, 2);
            $cardTotal = round($payBySession[$sid]['card'] ?? 0.0, 2);
            $otherTotal = round($payBySession[$sid]['other'] ?? 0.0, 2);

            $liveCashSales = round(max(0.0, $cashGross - $changeTotal), 2);
            $cashSales = $session->status === 'open' ? $liveCashSales : round((float) $session->cash_sales_total, 2);
            $cashRefund = $session->status === 'open'
                ? round($cashRefundBySession[$sid] ?? 0.0, 2)
                : round((float) $session->cash_refund_total, 2);

            $nonCashSalesTotal = round($qrisTotal + $transferTotal + $cardTotal + $otherTotal, 2);
            $nonCashRefundTotal = round($nonCashRefundBySession[$sid] ?? 0.0, 2);
            $totalSalesGross = round($cashSales + $nonCashSalesTotal, 2);
            $totalSalesNet = round($totalSalesGross - ($cashRefund + $nonCashRefundTotal), 2);

            if ($session->status === 'open') {
                $cashIn = round($movBySession[$sid]['cash_in'] ?? 0.0, 2);
                $cashOut = round($movBySession[$sid]['cash_out'] ?? 0.0, 2);
                $expected = round(
                    round((float) $session->opening_cash, 2) + $cashSales + $cashIn - $cashOut - $cashRefund,
                    2
                );

                $session->setAttribute('cash_sales_total', number_format($cashSales, 2, '.', ''));
                $session->setAttribute('cash_in_total', number_format($cashIn, 2, '.', ''));
                $session->setAttribute('cash_out_total', number_format($cashOut, 2, '.', ''));
                $session->setAttribute('cash_refund_total', number_format($cashRefund, 2, '.', ''));
                $session->setAttribute('expected_cash', number_format($expected, 2, '.', ''));
            }

            $session->setAttribute('non_cash_sales_total', $nonCashSalesTotal);
            $session->setAttribute('non_cash_refund_total', $nonCashRefundTotal);
            $session->setAttribute('total_sales_gross', $totalSalesGross);
            $session->setAttribute('total_sales_net', $totalSalesNet);
            $session->setAttribute('transaction_count', $txCount);
            $session->setAttribute('non_cash_breakdown', [
                'qris_total' => $qrisTotal,
                'transfer_total' => $transferTotal,
                'card_total' => $cardTotal,
                'other_non_cash_total' => $otherTotal,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function applySummaryToSession(CashSession $session, array $summary, bool $overwriteCashColumns): CashSession
    {
        if ($overwriteCashColumns) {
            foreach (['cash_sales_total', 'cash_in_total', 'cash_out_total', 'cash_refund_total', 'expected_cash'] as $cashKey) {
                $session->setAttribute($cashKey, number_format((float) $summary[$cashKey], 2, '.', ''));
            }
        }

        $session->setAttribute('payment_breakdown', $summary['payment_breakdown']);
        $session->setAttribute('non_cash_breakdown', $summary['non_cash_breakdown']);
        $session->setAttribute('non_cash_sales_total', $summary['non_cash_sales_total']);
        $session->setAttribute('non_cash_refund_total', $summary['non_cash_refund_total']);
        $session->setAttribute('total_sales_gross', $summary['total_sales_gross']);
        $session->setAttribute('total_sales_net', $summary['total_sales_net']);
        $session->setAttribute('transaction_count', $summary['transaction_count']);
        $session->setAttribute('summary', $summary);

        return $session;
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
                'non_cash_sales_total' => $summary['non_cash_sales_total'],
                'total_sales_net' => $summary['total_sales_net'],
                'closed_by' => $actor->id,
            ]);

            $fresh = $locked->fresh(['user:id,name', 'closedBy:id,name', 'branch:id,code,name', 'movements.user:id,name']);

            return $this->applySummaryToSession($fresh, $summary, false);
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
