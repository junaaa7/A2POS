<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\StockOpnameService;
use App\Domain\Inventory\StockService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockOpname;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly StockOpnameService $opnameService
    ) {}

    public function stocks(Request $request): JsonResponse
    {
        $branchId = $request->integer('branch_id', $this->context->branchId());
        $stocks = Stock::with(['product:id,name,sku,min_stock,cost_price,base_unit_id', 'product.baseUnit:id,short_name', 'variant:id,name,sku,min_stock'])
            ->where('branch_id', $branchId)
            ->orderBy('quantity')
            ->get();

        return response()->json(['data' => $stocks]);
    }

    public function movements(Request $request): JsonResponse
    {
        $branchId = $request->integer('branch_id', $this->context->branchId());
        $movements = StockMovement::with(['product:id,name,sku', 'variant:id,name', 'user:id,name'])
            ->where('branch_id', $branchId)
            ->latest('created_at')
            ->paginate(30);

        return response()->json($movements);
    }

    public function recordMovement(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'action' => ['required', Rule::in(['in', 'out', 'adjustment', 'transfer'])],
            'product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'product_variant_id' => ['nullable', Rule::exists('product_variants', 'id')->where('tenant_id', $tenantId)],
            'quantity' => ['required', 'numeric', 'not_in:0'],
            'to_branch_id' => ['required_if:action,transfer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $branchId = $this->context->branchId();
        if ($validated['action'] === 'transfer') {
            $result = $this->stockService->transfer(
                $branchId,
                (int) $validated['to_branch_id'],
                (int) $validated['product_id'],
                $validated['product_variant_id'] ?? null,
                abs((float) $validated['quantity']),
                $validated['notes'] ?? null
            );
            return response()->json(['data' => $result], 201);
        }

        $change = match ($validated['action']) {
            'in' => abs((float) $validated['quantity']),
            'out' => -abs((float) $validated['quantity']),
            'adjustment' => (float) $validated['quantity'],
        };

        $movement = $this->stockService->recordMovement(
            $branchId,
            (int) $validated['product_id'],
            $validated['product_variant_id'] ?? null,
            $validated['action'],
            $change,
            0,
            'manual',
            null,
            $validated['notes'] ?? null
        );

        return response()->json(['data' => $movement], 201);
    }

    public function opnames(): JsonResponse
    {
        return response()->json([
            'data' => StockOpname::with(['branch:id,name', 'items.product:id,name,sku'])->latest()->get(),
        ]);
    }

    public function storeOpname(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
            'finalize' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.product_variant_id' => ['nullable', Rule::exists('product_variants', 'id')->where('tenant_id', $tenantId)],
            'items.*.physical_qty' => ['required', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['data' => $this->opnameService->createAndOptionallyFinalize($validated)], 201);
    }

    public function finalizeOpname(StockOpname $opname): JsonResponse
    {
        return response()->json(['data' => $this->opnameService->finalize($opname)]);
    }
}