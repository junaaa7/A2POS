<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\PurchaseOrderService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly PurchaseOrderService $service,
        private readonly TenantContext $context
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => PurchaseOrder::with(['supplier:id,name', 'branch:id,name', 'items.product:id,name,sku'])->latest()->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'order_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.product_variant_id' => ['nullable', Rule::exists('product_variants', 'id')->where('tenant_id', $tenantId)],
            'items.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'items.*.conversion_factor' => ['nullable', 'numeric', 'gt:0'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);

        return response()->json(['data' => $this->service->create($validated)], 201);
    }

    public function confirm(PurchaseOrder $purchaseOrder): JsonResponse
    {
        return response()->json(['data' => $this->service->confirm($purchaseOrder)]);
    }
}