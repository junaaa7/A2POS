<?php

namespace App\Domain\Inventory;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\Stock;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly AuditService $audit
    ) {}

    public function createAndOptionallyFinalize(array $data): StockOpname
    {
        return DB::transaction(function () use ($data) {
            $branchId = $data['branch_id'] ?? $this->context->branchId();
            $opname = StockOpname::create([
                'branch_id' => $branchId,
                'created_by' => Auth::id(),
                'opname_number' => 'OPN-' . now()->format('YmdHis') . '-' . random_int(100, 999),
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $variantId = $item['product_variant_id'] ?? null;
                $current = Stock::where('branch_id', $branchId)
                    ->where('product_id', $item['product_id'])
                    ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
                    ->value('quantity') ?? 0;

                $physical = (float) $item['physical_qty'];
                StockOpnameItem::create([
                    'stock_opname_id' => $opname->id,
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $variantId,
                    'system_qty' => $current,
                    'physical_qty' => $physical,
                    'difference_qty' => round($physical - (float) $current, 4),
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            if (!empty($data['finalize'])) {
                return $this->finalize($opname);
            }

            return $opname->load('items.product', 'items.variant');
        });
    }

    public function finalize(StockOpname $opname): StockOpname
    {
        if ($opname->status !== 'draft') {
            throw ValidationException::withMessages(['status' => ['Stock opname sudah diproses sebelumnya.']]);
        }

        return DB::transaction(function () use ($opname) {
            $opname->load('items');
            foreach ($opname->items as $item) {
                $diff = (float) $item->difference_qty;
                if ($diff != 0.0) {
                    $this->stockService->recordMovement(
                        $opname->branch_id,
                        $item->product_id,
                        $item->product_variant_id,
                        'opname',
                        $diff,
                        0,
                        StockOpname::class,
                        $opname->id,
                        "Stock opname {$opname->opname_number}"
                    );
                }
            }

            $opname->update([
                'status' => 'completed',
                'completed_by' => Auth::id(),
                'completed_at' => now(),
            ]);

            $this->audit->log('stock_opname.completed', $opname, null, ['opname_number' => $opname->opname_number]);

            return $opname->fresh(['items.product', 'items.variant']);
        });
    }
}