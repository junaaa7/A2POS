<?php

namespace App\Domain\Product;

use App\Domain\Audit\AuditService;
use App\Domain\Inventory\StockService;
use App\Domain\Tenant\TenantContext;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly AuditService $audit
    ) {}

    public function create(array $data, ?UploadedFile $image = null): Product
    {
        return DB::transaction(function () use ($data, $image) {
            $imagePath = $image ? $image->store("tenants/{$this->context->tenantId()}/products", 'public') : null;
            $isService = ($data['type'] ?? 'standard') === 'service';

            $product = Product::create([
                'category_id' => $data['category_id'] ?? null,
                'base_unit_id' => $data['base_unit_id'] ?? null,
                'type' => $data['type'] ?? 'standard',
                'sku' => $data['sku'],
                'barcode' => $data['barcode'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'image_path' => $imagePath,
                'cost_price' => $data['cost_price'] ?? 0,
                'sell_price' => $data['sell_price'] ?? 0,
                'track_stock' => $isService ? false : ($data['track_stock'] ?? true),
                'min_stock' => $isService ? 0 : ($data['min_stock'] ?? 0),
                'is_active' => $data['is_active'] ?? true,
            ]);

            if ($product->type === 'variant' && !empty($data['variants'])) {
                foreach ($data['variants'] as $v) {
                    $variant = ProductVariant::create([
                        'product_id' => $product->id,
                        'sku' => $v['sku'],
                        'barcode' => $v['barcode'] ?? null,
                        'name' => $v['name'],
                        'attributes' => $v['attributes'] ?? null,
                        'cost_price' => $v['cost_price'] ?? $product->cost_price,
                        'sell_price' => $v['sell_price'] ?? $product->sell_price,
                        'min_stock' => $v['min_stock'] ?? $product->min_stock,
                    ]);

                    if (!empty($v['initial_stock']) && $v['initial_stock'] > 0 && $this->context->branchId()) {
                        $this->stockService->recordMovement(
                            $this->context->branchId(), $product->id, $variant->id,
                            'in', (float) $v['initial_stock'], (float) $variant->cost_price,
                            'initial_stock', $product->id, 'Stok awal varian'
                        );
                    }
                }
            } elseif ($product->track_stock && !empty($data['initial_stock']) && $data['initial_stock'] > 0 && $this->context->branchId()) {
                $this->stockService->recordMovement(
                    $this->context->branchId(), $product->id, null,
                    'in', (float) $data['initial_stock'], (float) $product->cost_price,
                    'initial_stock', $product->id, 'Stok awal produk'
                );
            }

            $this->syncUnitsAndTiers($product, $data['product_units'] ?? [], $data['price_tiers'] ?? []);
            $this->audit->log('product.created', $product, null, $product->only(['sku', 'name', 'type', 'sell_price']));

            return $product->load(['category', 'baseUnit', 'variants', 'productUnits.unit', 'priceTiers', 'stocks']);
        });
    }

    public function update(Product $product, array $data, ?UploadedFile $image = null): Product
    {
        return DB::transaction(function () use ($product, $data, $image) {
            $old = $product->only(['name', 'sku', 'cost_price', 'sell_price', 'is_active']);

            if ($image) {
                if ($product->image_path) {
                    Storage::disk('public')->delete($product->image_path);
                }
                $data['image_path'] = $image->store("tenants/{$this->context->tenantId()}/products", 'public');
            }

            if (($data['type'] ?? $product->type) === 'service') {
                $data['track_stock'] = false;
            }

            $product->update(collect($data)->except(['variants', 'product_units', 'price_tiers', 'initial_stock', 'image'])->all());

            if (array_key_exists('product_units', $data) || array_key_exists('price_tiers', $data)) {
                $this->syncUnitsAndTiers(
                    $product,
                    $data['product_units'] ?? null,
                    $data['price_tiers'] ?? null
                );
            }

            $this->audit->log('product.updated', $product, $old, $product->only(['name', 'sku', 'cost_price', 'sell_price', 'is_active']));

            return $product->fresh(['category', 'baseUnit', 'variants', 'productUnits.unit', 'priceTiers', 'stocks']);
        });
    }

    private function syncUnitsAndTiers(Product $product, ?array $units, ?array $tiers): void
    {
        if ($units !== null) {
            ProductUnit::where('product_id', $product->id)->delete();
            foreach ($units as $u) {
                ProductUnit::create([
                    'product_id' => $product->id,
                    'unit_id' => $u['unit_id'],
                    'conversion_factor' => $u['conversion_factor'],
                    'barcode' => $u['barcode'] ?? null,
                    'sell_price' => $u['sell_price'],
                ]);
            }
        }

        if ($tiers !== null) {
            ProductPriceTier::where('product_id', $product->id)->delete();
            foreach ($tiers as $t) {
                ProductPriceTier::create([
                    'product_id' => $product->id,
                    'min_qty' => $t['min_qty'],
                    'unit_price' => $t['unit_price'],
                ]);
            }
        }
    }
}