<?php

namespace App\Domain\Inventory;

use App\Domain\Tenant\TenantContext;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockService
{
    public function __construct(private readonly TenantContext $context) {}

    public function recordMovement(
        int $branchId,
        int $productId,
        ?int $variantId,
        string $type,
        float $changeQty,
        float $unitCost = 0,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $notes = null,
        bool $allowNegative = false
    ): StockMovement {
        return DB::transaction(function () use (
            $branchId, $productId, $variantId, $type, $changeQty,
            $unitCost, $referenceType, $referenceId, $notes, $allowNegative
        ) {
            $product = Product::findOrFail($productId);
            if (!$product->track_stock || $product->type === 'service') {
                throw ValidationException::withMessages([
                    'product_id' => ['Produk jasa / non-stok tidak dapat dilakukan mutasi stok.'],
                ]);
            }

            $stock = Stock::where('branch_id', $branchId)
                ->where('product_id', $productId)
                ->when(
                    $variantId !== null,
                    fn ($q) => $q->where('product_variant_id', $variantId),
                    fn ($q) => $q->whereNull('product_variant_id')
                )
                ->lockForUpdate()
                ->first();

            if (!$stock) {
                $stock = Stock::create([
                    'tenant_id' => $this->context->tenantId(),
                    'branch_id' => $branchId,
                    'product_id' => $productId,
                    'product_variant_id' => $variantId,
                    'quantity' => 0,
                ]);
                $stock = Stock::whereKey($stock->id)->lockForUpdate()->first();
            }

            $before = (float) $stock->quantity;
            $after = round($before + $changeQty, 4);

            if (!$allowNegative && $after < 0) {
                throw ValidationException::withMessages([
                    'quantity' => ["Stok tidak mencukupi. Tersedia: {$before}, dibutuhkan: " . abs($changeQty)],
                ]);
            }

            $stock->update(['quantity' => $after]);

            return StockMovement::create([
                'tenant_id' => $this->context->tenantId(),
                'branch_id' => $branchId,
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'user_id' => Auth::id(),
                'type' => $type,
                'before_qty' => $before,
                'change_qty' => $changeQty,
                'after_qty' => $after,
                'unit_cost' => $unitCost,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'notes' => $notes,
            ]);
        });
    }

    public function transfer(
        int $fromBranchId,
        int $toBranchId,
        int $productId,
        ?int $variantId,
        float $quantity,
        ?string $notes = null
    ): array {
        if ($fromBranchId === $toBranchId) {
            throw ValidationException::withMessages(['to_branch_id' => ['Cabang tujuan harus berbeda dari cabang asal.']]);
        }

        return DB::transaction(function () use ($fromBranchId, $toBranchId, $productId, $variantId, $quantity, $notes) {
            $out = $this->recordMovement(
                $fromBranchId, $productId, $variantId, 'transfer_out',
                -abs($quantity), 0, 'transfer', $toBranchId, $notes
            );
            $in = $this->recordMovement(
                $toBranchId, $productId, $variantId, 'transfer_in',
                abs($quantity), 0, 'transfer', $fromBranchId, $notes
            );

            return ['out' => $out, 'in' => $in];
        });
    }
}