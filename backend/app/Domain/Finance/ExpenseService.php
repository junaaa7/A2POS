<?php

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly CashSessionService $cashSessionService,
        private readonly AuditService $audit
    ) {}

    public function createCategory(array $data): ExpenseCategory
    {
        $category = ExpenseCategory::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        $this->audit->log('expense_category.created', $category, null, $category->only(['name', 'is_active']));

        return $category;
    }

    public function updateCategory(ExpenseCategory $category, array $data): ExpenseCategory
    {
        $old = $category->only(['name', 'description', 'is_active']);
        $category->update($data);
        $this->audit->log('expense_category.updated', $category, $old, $category->only(['name', 'description', 'is_active']));

        return $category->fresh();
    }

    public function deleteCategory(ExpenseCategory $category): void
    {
        $old = $category->only(['name', 'is_active']);
        $category->delete();
        $this->audit->log('expense_category.deleted', $category, $old, null);
    }

    public function createExpense(array $data, User $user): Expense
    {
        return DB::transaction(function () use ($data, $user) {
            $tenantId = $this->context->tenantId() ?? $user->tenant_id;
            $branchId = $data['branch_id'] ?? $this->context->branchId() ?? $user->branch_id;
            $paymentSource = $data['payment_source'] ?? 'other';
            $amount = round((float) $data['amount'], 2);

            $category = ExpenseCategory::findOrFail($data['expense_category_id']);

            $activeSession = null;
            if ($paymentSource === 'cash_drawer') {
                $activeSession = $this->cashSessionService->findOpenSession($user, $branchId);
                if (!$activeSession) {
                    throw ValidationException::withMessages([
                        'payment_source' => ['Tidak ada shift kasir yang sedang terbuka. Buka shift terlebih dahulu untuk menggunakan Kas Laci Kasir.'],
                    ]);
                }
            }

            $expense = Expense::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'expense_category_id' => $category->id,
                'user_id' => $user->id,
                'cash_session_id' => $activeSession?->id,
                'reference_number' => $this->generateReferenceNumber($tenantId),
                'expense_date' => $data['expense_date'] ?? now()->toDateString(),
                'amount' => $amount,
                'payment_source' => $paymentSource,
                'description' => $data['description'] ?? null,
                'receipt_path' => $data['receipt_path'] ?? null,
            ]);

            if ($activeSession) {
                $this->cashSessionService->addMovement(
                    $activeSession,
                    'cash_out',
                    $amount,
                    $category->name,
                    $expense->description ?: "Pengeluaran {$expense->reference_number}",
                    $user,
                    Expense::class,
                    $expense->id
                );
            }

            $this->audit->log('expense.created', $expense, null, [
                'reference_number' => $expense->reference_number,
                'amount' => $amount,
                'payment_source' => $paymentSource,
                'cash_session_id' => $activeSession?->id,
            ]);

            return $expense->fresh(['category:id,name', 'branch:id,code,name', 'user:id,name', 'cashSession:id,session_number,status']);
        });
    }

    public function updateExpense(Expense $expense, array $data, User $user): Expense
    {
        return DB::transaction(function () use ($expense, $data, $user) {
            /** @var Expense $locked */
            $locked = Expense::with('cashSession')->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $old = $locked->only(['expense_category_id', 'expense_date', 'amount', 'payment_source', 'description']);

            $newSource = $data['payment_source'] ?? $locked->payment_source;
            $newAmount = array_key_exists('amount', $data) ? round((float) $data['amount'], 2) : (float) $locked->amount;

            $financialChanged = $newSource !== $locked->payment_source || abs($newAmount - (float) $locked->amount) > 0.001;
            if ($locked->cashSession && $locked->cashSession->status === 'closed' && $financialChanged) {
                throw ValidationException::withMessages([
                    'amount' => ['Pengeluaran yang terhubung ke shift kasir yang sudah ditutup tidak dapat diubah nominal atau sumber kasnya.'],
                ]);
            }

            $newCashSessionId = $locked->cash_session_id;
            $categoryId = $data['expense_category_id'] ?? $locked->expense_category_id;
            $category = ExpenseCategory::findOrFail($categoryId);

            // Sinkronisasi CashMovement apabila sumber pembayaran melibatkan cash_drawer
            if ($locked->payment_source === 'cash_drawer' && $newSource !== 'cash_drawer') {
                CashMovement::where('reference_type', Expense::class)
                    ->where('reference_id', $locked->id)
                    ->delete();
                $newCashSessionId = null;
            } elseif ($locked->payment_source !== 'cash_drawer' && $newSource === 'cash_drawer') {
                $activeSession = $this->cashSessionService->findOpenSession($user, $locked->branch_id);
                if (!$activeSession) {
                    throw ValidationException::withMessages([
                        'payment_source' => ['Tidak ada shift kasir yang sedang terbuka. Buka shift terlebih dahulu untuk menggunakan Kas Laci Kasir.'],
                    ]);
                }
                $newCashSessionId = $activeSession->id;
                $this->cashSessionService->addMovement(
                    $activeSession,
                    'cash_out',
                    $newAmount,
                    $category->name,
                    $data['description'] ?? $locked->description ?: "Pengeluaran {$locked->reference_number}",
                    $user,
                    Expense::class,
                    $locked->id
                );
            } elseif ($locked->payment_source === 'cash_drawer' && $newSource === 'cash_drawer') {
                CashMovement::where('reference_type', Expense::class)
                    ->where('reference_id', $locked->id)
                    ->update([
                        'amount' => $newAmount,
                        'category' => $category->name,
                        'notes' => $data['description'] ?? $locked->description ?: "Pengeluaran {$locked->reference_number}",
                    ]);
            }

            $locked->update([
                'expense_category_id' => $category->id,
                'expense_date' => $data['expense_date'] ?? $locked->expense_date,
                'amount' => $newAmount,
                'payment_source' => $newSource,
                'cash_session_id' => $newCashSessionId,
                'description' => array_key_exists('description', $data) ? $data['description'] : $locked->description,
            ]);

            $this->audit->log('expense.updated', $locked, $old, $locked->only(['expense_category_id', 'expense_date', 'amount', 'payment_source', 'description']));

            return $locked->fresh(['category:id,name', 'branch:id,code,name', 'user:id,name', 'cashSession:id,session_number,status']);
        });
    }

    public function deleteExpense(Expense $expense): void
    {
        DB::transaction(function () use ($expense) {
            /** @var Expense $locked */
            $locked = Expense::with('cashSession')->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($locked->cashSession && $locked->cashSession->status === 'closed') {
                throw ValidationException::withMessages([
                    'expense' => ['Pengeluaran yang sudah masuk ke shift kasir tertutup tidak dapat dihapus.'],
                ]);
            }

            if ($locked->cash_session_id) {
                CashMovement::where('reference_type', Expense::class)
                    ->where('reference_id', $locked->id)
                    ->delete();
            }

            $old = $locked->only(['reference_number', 'amount', 'payment_source']);
            $locked->delete();

            $this->audit->log('expense.deleted', $locked, $old, null);
        });
    }

    private function generateReferenceNumber(int $tenantId): string
    {
        $prefix = 'EXP-' . now()->format('Ymd') . '-';

        $last = Expense::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('reference_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('reference_number');

        $nextSeq = 1;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $nextSeq = ((int) substr($last, strlen($prefix))) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
