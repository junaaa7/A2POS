<?php

namespace App\Domain\Modules\Fashion;

use App\Domain\Audit\AuditService;
use App\Domain\Inventory\StockService;
use App\Domain\Tenant\TenantContext;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VariantMatrixService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly AuditService $audit
    ) {}

    /**
     * @param  array<int, string>  $sizes
     * @param  array<int, string>  $colors
     * @return array{product: Product, created_count: int, skipped_count: int, created_variants: array<int, ProductVariant>}
     */
    public function generateMatrix(
        Product $product,
        array $sizes,
        array $colors,
        float $defaultCost,
        float $defaultSell,
        float $defaultMinStock = 0,
        float $initialStock = 0
    ): array {
        $cleanSizes = collect($sizes)
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '')
            ->unique(fn ($v) => mb_strtolower($v))
            ->values()
            ->all();

        $cleanColors = collect($colors)
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '')
            ->unique(fn ($v) => mb_strtolower($v))
            ->values()
            ->all();

        if (empty($cleanSizes) && empty($cleanColors)) {
            throw ValidationException::withMessages([
                'sizes' => ['Minimal isi daftar ukuran atau warna untuk membuat matriks varian.'],
            ]);
        }

        if ($product->type === 'service') {
            throw ValidationException::withMessages([
                'product' => ['Produk bertipe jasa tidak dapat menggunakan matriks varian stok.'],
            ]);
        }

        $combinations = [];
        if (!empty($cleanColors) && !empty($cleanSizes)) {
            foreach ($cleanColors as $color) {
                foreach ($cleanSizes as $size) {
                    $combinations[] = [
                        'name' => "{$color} - {$size}",
                        'sku' => $this->buildVariantSku($product->sku, [$color, $size]),
                        'attributes' => ['color' => $color, 'size' => $size],
                    ];
                }
            }
        } elseif (!empty($cleanColors)) {
            foreach ($cleanColors as $color) {
                $combinations[] = [
                    'name' => $color,
                    'sku' => $this->buildVariantSku($product->sku, [$color]),
                    'attributes' => ['color' => $color],
                ];
            }
        } else {
            foreach ($cleanSizes as $size) {
                $combinations[] = [
                    'name' => $size,
                    'sku' => $this->buildVariantSku($product->sku, [$size]),
                    'attributes' => ['size' => $size],
                ];
            }
        }

        return DB::transaction(function () use (
            $product,
            $combinations,
            $defaultCost,
            $defaultSell,
            $defaultMinStock,
            $initialStock
        ) {
            $tenantId = $this->context->tenantId() ?? $product->tenant_id;
            $branchId = $this->context->branchId();

            if ($product->type !== 'variant') {
                $product->update([
                    'type' => 'variant',
                    'track_stock' => true,
                ]);
            }

            $created = [];
            $skipped = 0;

            foreach ($combinations as $combo) {
                $exists = ProductVariant::withTrashed()
                    ->where('tenant_id', $tenantId)
                    ->where('sku', $combo['sku'])
                    ->exists();

                if ($exists) {
                    $skipped++;
                    continue;
                }

                $variant = ProductVariant::create([
                    'tenant_id' => $tenantId,
                    'product_id' => $product->id,
                    'sku' => $combo['sku'],
                    'name' => $combo['name'],
                    'attributes' => $combo['attributes'],
                    'cost_price' => round(max(0.0, $defaultCost), 2),
                    'sell_price' => round(max(0.0, $defaultSell), 2),
                    'min_stock' => round(max(0.0, $defaultMinStock), 4),
                    'is_active' => true,
                ]);

                if ($initialStock > 0 && $branchId) {
                    $this->stockService->recordMovement(
                        $branchId,
                        $product->id,
                        $variant->id,
                        'in',
                        $initialStock,
                        (float) $variant->cost_price,
                        'variant_matrix',
                        $product->id,
                        'Stok awal matriks varian'
                    );
                }

                $created[] = $variant;
            }

            $this->audit->log('fashion.variant_matrix_generated', $product, null, [
                'product_id' => $product->id,
                'created_count' => count($created),
                'skipped_count' => $skipped,
            ]);

            return [
                'product' => $product->fresh([
                    'category:id,name',
                    'baseUnit:id,name,short_name',
                    'variants',
                    'productUnits.unit:id,name,short_name',
                    'priceTiers',
                    'stocks' => fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q,
                ]),
                'created_count' => count($created),
                'skipped_count' => $skipped,
                'created_variants' => $created,
            ];
        });
    }

    /**
     * @param  array<int, string>  $parts
     */
    private function buildVariantSku(string $baseSku, array $parts): string
    {
        $codes = array_map(function (string $part) {
            $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $part));
            if ($clean === '') {
                $clean = strtoupper(substr(md5($part), 0, 4));
            }

            return substr($clean, 0, 10);
        }, $parts);

        return substr($baseSku, 0, 38) . '-' . implode('-', $codes);
    }
}
