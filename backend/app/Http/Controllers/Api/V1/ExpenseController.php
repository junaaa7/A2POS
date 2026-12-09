<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\ExpenseService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\StoreExpenseRequest;
use App\Http\Requests\Finance\UpdateExpenseRequest;
use App\Models\Expense;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $service,
        private readonly TenantContext $context
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->context->branchId();
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $baseQuery = Expense::with([
            'category:id,name',
            'branch:id,code,name',
            'user:id,name',
            'cashSession:id,session_number,status',
        ])
            ->when($branchId && !$request->boolean('all_branches'), fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('expense_date', '>=', $request->string('date_from')->toString()))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('expense_date', '<=', $request->string('date_to')->toString()))
            ->when($request->filled('expense_category_id'), fn ($q) => $q->where('expense_category_id', $request->integer('expense_category_id')))
            ->when($request->filled('payment_source'), fn ($q) => $q->where('payment_source', $request->string('payment_source')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search')->toString() . '%';
                $q->where(fn ($sub) => $sub->where('reference_number', 'like', $term)
                    ->orWhere('description', 'like', $term));
            });

        $totalAmount = round((float) (clone $baseQuery)->sum('amount'), 2);
        $paginated = $baseQuery->orderByDesc('expense_date')->orderByDesc('id')->paginate($perPage);

        $payload = $paginated->toArray();
        $payload['total_amount'] = $totalAmount;

        return response()->json($payload);
    }

    public function store(StoreExpenseRequest $request): JsonResponse
    {
        $expense = $this->service->createExpense($request->validated(), $request->user());

        return response()->json(['data' => $expense], 201);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense): JsonResponse
    {
        $updated = $this->service->updateExpense($expense, $request->validated(), $request->user());

        return response()->json(['data' => $updated]);
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $this->service->deleteExpense($expense);

        return response()->json(['message' => 'Pengeluaran berhasil dihapus.']);
    }
}
