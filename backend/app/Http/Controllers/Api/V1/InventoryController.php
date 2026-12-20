<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\StockOpnameService;
use App\Domain\Inventory\StockService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\RejectStockOpnameRequest;
use App\Http\Requests\Inventory\StoreStockOpnameRequest;
use App\Http\Requests\Inventory\UpdateStockOpnameItemsRequest;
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

    public function opnames(Request $request): JsonResponse
    {
        return response()->json(
            $this->opnameService->listForBranch(
                $request->only(['status', 'search', 'date_from', 'date_to', 'per_page']),
                $request->user()
            )
        );
    }

    public function showOpname(Request $request, StockOpname $opname): JsonResponse
    {
        return response()->json([
            'data' => $this->opnameService->getDetail($opname, $request->user()),
        ]);
    }

    public function storeOpname(StoreStockOpnameRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->opnameService->createSession($request->validated(), $request->user()),
        ], 201);
    }

    public function updateOpnameItems(UpdateStockOpnameItemsRequest $request, StockOpname $opname): JsonResponse
    {
        return response()->json([
            'message' => 'Draft stock opname berhasil disimpan.',
            'data' => $this->opnameService->saveDraftItems($opname, $request->validated(), $request->user()),
        ]);
    }

    public function submitOpname(Request $request, StockOpname $opname): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return response()->json([
            'message' => 'Stock opname berhasil diajukan ke Owner untuk persetujuan.',
            'data' => $this->opnameService->submit($opname, $request->user(), $validated['notes'] ?? null),
        ]);
    }

    public function approveOpname(Request $request, StockOpname $opname): JsonResponse
    {
        $validated = $request->validate([
            'item_notes' => ['sometimes', 'array'],
            'item_notes.*.id' => ['required_with:item_notes', 'integer', 'min:1'],
            'item_notes.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'message' => 'Stock opname berhasil disetujui dan stok cabang telah diperbarui.',
            'data' => $this->opnameService->approve(
                $opname,
                $request->user(),
                $validated['item_notes'] ?? []
            ),
        ]);
    }

    public function rejectOpname(RejectStockOpnameRequest $request, StockOpname $opname): JsonResponse
    {
        return response()->json([
            'message' => 'Stock opname ditolak dan dikembalikan ke status draft.',
            'data' => $this->opnameService->reject(
                $opname,
                $request->user(),
                $request->string('rejection_reason')->toString()
            ),
        ]);
    }

    public function cancelOpname(Request $request, StockOpname $opname): JsonResponse
    {
        return response()->json([
            'message' => 'Sesi stock opname berhasil dibatalkan.',
            'data' => $this->opnameService->cancel($opname, $request->user()),
        ]);
    }

    public function finalizeOpname(Request $request, StockOpname $opname): JsonResponse
    {
        return response()->json([
            'data' => $this->opnameService->finalize($opname, $request->user()),
        ]);
    }
}