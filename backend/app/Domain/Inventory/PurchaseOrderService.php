<?php

namespace App\Domain\Inventory;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Stock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly AuditService $audit
    ) {}

    public function create(array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($data) {
            $po = PurchaseOrder::create([
                'branch_id' => $data['branch_id'] ?? $this->context->branchId(),
                'supplier_id' => $data['supplier_id'],
                'created_by' => Auth::id(),
                'po_number' => 'PO-' . now()->format('YmdHis') . '-' . random_int(100, 999),
                'order_date' => $data['order_date'] ?? now()->toDateString(),
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
            ]);

            $total = 0;
            foreach ($data['items'] as $item) {
                $subtotal = round((float) $item['quantity'] * (float) $item['unit_cost'], 2);
                $total += $subtotal;

                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'unit_id' => $item['unit_id'] ?? null,
                    'conversion_factor' => $item['conversion_factor'] ?? 1,
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'subtotal' => $subtotal,
                ]);
            }

            $po->update(['total_amount' => $total]);
            $this->audit->log('purchase_order.created', $po, null, ['po_number' => $po->po_number, 'total_amount' => $total]);

            return $po->load(['supplier', 'items.product', 'items.variant', 'items.unit']);
        });
    }

    public function confirm(PurchaseOrder $po): PurchaseOrder
    {
        if ($po->status !== 'draft') {
            throw ValidationException::withMessages(['status' => ['Hanya PO berstatus draft yang dapat dikonfirmasi.']]);
        }

        return DB::transaction(function () use ($po) {
            $po->load('items.product');

            foreach ($po->items as $item) {
                $baseQty = round((float) $item->quantity * (float) $item->conversion_factor, 4);
                $baseUnitCost = (float) $item->conversion_factor > 0
                    ? round((float) $item->unit_cost / (float) $item->conversion_factor, 2)
                    : (float) $item->unit_cost;

                // Hitung moving average cost sebelum stok bertambah
                $existingQty = (float) Stock::where('product_id', $item->product_id)
                    ->when($item->product_variant_id, fn ($q) => $q->where('product_variant_id', $item->product_variant_id), fn ($q) => $q->whereNull('product_variant_id'))
                    ->sum('quantity');

                if ($item->product_variant_id) {
                    $variant = ProductVariant::findOrFail($item->product_variant_id);
                    $newCost = $this->movingAverage($existingQty, (float) $variant->cost_price, $baseQty, $baseUnitCost);
                    $variant->update(['cost_price' => $newCost]);
                } else {
                    $product = Product::findOrFail($item->product_id);
                    $newCost = $this->movingAverage($existingQty, (float) $product->cost_price, $baseQty, $baseUnitCost);
                    $product->update(['cost_price' => $newCost]);
                }

                $this->stockService->recordMovement(
                    $po->branch_id,
                    $item->product_id,
                    $item->product_variant_id,
                    'purchase',
                    $baseQty,
                    $baseUnitCost,
                    PurchaseOrder::class,
                    $po->id,
                    "Penerimaan {$po->po_number}"
                );
            }

            $po->update([
                'status' => 'confirmed',
                'confirmed_by' => Auth::id(),
                'confirmed_at' => now(),
            ]);

            $this->audit->log('purchase_order.confirmed', $po, null, ['po_number' => $po->po_number]);

            return $po->fresh(['supplier', 'items.product', 'items.variant', 'items.unit']);
        });
    }

    private function movingAverage(float $oldQty, float $oldCost, float $inQty, float $inCost): float
    {
        $effectiveOldQty = max(0, $oldQty);
        $totalQty = $effectiveOldQty + $inQty;
        if ($totalQty <= 0) {
            return $inCost;
        }
        return round((($effectiveOldQty * $oldCost) + ($inQty * $inCost)) / $totalQty, 2);
    }
}