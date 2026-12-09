<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pos\ReturnService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\StoreReturnRequest;
use App\Models\SalesReturn;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReturnController extends Controller
{
    public function __construct(
        private readonly ReturnService $service,
        private readonly TenantContext $context
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->context->branchId();
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $returns = SalesReturn::with([
            'transaction:id,invoice_number,status,grand_total',
            'items.product:id,name,sku',
            'items.variant:id,name,sku',
            'items.transactionItem:id,product_name,variant_name,unit_name,quantity,unit_price',
            'processedBy:id,name',
            'approvedBy:id,name',
            'branch:id,code,name',
        ])
            ->when($branchId && !$request->boolean('all_branches'), fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('returned_at', '>=', $request->string('date_from')->toString()))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('returned_at', '<=', $request->string('date_to')->toString()))
            ->when($request->filled('refund_method'), fn ($q) => $q->where('refund_method', $request->string('refund_method')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search')->toString() . '%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('return_number', 'like', $term)
                        ->orWhere('reason', 'like', $term)
                        ->orWhereHas('transaction', fn ($t) => $t->where('invoice_number', 'like', $term));
                });
            })
            ->orderByDesc('returned_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($returns);
    }

    public function store(StoreReturnRequest $request, Transaction $transaction): JsonResponse
    {
        $salesReturn = $this->service->create($transaction, $request->validated(), $request->user());

        return response()->json(['data' => $salesReturn], 201);
    }
}
