<?php

namespace App\Domain\Pos;

use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use Illuminate\Validation\ValidationException;

class TaxDiscountCalculator
{
    /**
     * Menghitung seluruh baris item, diskon item, harga grosir, diskon transaksi, pajak, dan grand total.
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @param  array{type?: string, value?: float|int}  $transactionDiscount
     * @param  array{enabled?: bool, rate_percent?: float|int, inclusive?: bool, label?: string}  $taxSettings
     * @return array<string, mixed>
     */
    public function calculate(array $rawItems, array $transactionDiscount, array $taxSettings): array
    {
        if (empty($rawItems)) {
            throw ValidationException::withMessages([
                'items' => ['Minimal harus terdapat 1 item dalam transaksi.'],
            ]);
        }

        $productIds = collect($rawItems)->pluck('product_id')->unique()->values()->all();
        $products = Product::with([
            'baseUnit:id,name,short_name',
            'variants',
            'productUnits.unit:id,name,short_name',
            'priceTiers',
        ])->whereIn('id', $productIds)->get()->keyBy('id');

        $allModifierIds = collect($rawItems)
            ->flatMap(function ($raw) {
                $mods = $raw['modifiers'] ?? [];
                if (!is_array($mods)) {
                    return [];
                }
                return collect($mods)->map(fn ($m) => is_array($m) ? ($m['id'] ?? null) : $m)->filter()->all();
            })
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $availableModifiers = !empty($allModifierIds)
            ? ProductModifier::whereIn('id', $allModifierIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id')
            : collect();

        $computedItems = [];
        $subtotal = 0.0;
        $itemDiscountTotal = 0.0;

        foreach ($rawItems as $index => $raw) {
            /** @var Product|null $product */
            $product = $products->get($raw['product_id']);
            if (!$product) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => ['Produk tidak ditemukan pada tenant ini.'],
                ]);
            }

            if (!$product->is_active) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => ["Produk {$product->name} sedang nonaktif."],
                ]);
            }

            $quantity = round((float) ($raw['quantity'] ?? 0), 4);
            if ($quantity <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => ['Kuantitas harus lebih dari 0.'],
                ]);
            }

            /** @var ProductVariant|null $variant */
            $variant = null;
            $variantId = !empty($raw['product_variant_id']) ? (int) $raw['product_variant_id'] : null;

            if ($product->type === 'variant' && $variantId === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_variant_id" => ["Produk bervariasi ({$product->name}) wajib memilih varian."],
                ]);
            }

            if ($variantId !== null) {
                $variant = $product->variants->firstWhere('id', $variantId);
                if (!$variant || !$variant->is_active) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_variant_id" => ["Varian tidak valid atau nonaktif untuk {$product->name}."],
                    ]);
                }
            }

            // Resolusi satuan, faktor konversi, dan harga jual
            $requestedUnitId = !empty($raw['unit_id']) ? (int) $raw['unit_id'] : null;
            $resolvedUnitId = $product->base_unit_id;
            $unitName = $product->baseUnit?->short_name ?? $product->baseUnit?->name;
            $conversionFactor = 1.0;
            $unitPrice = $variant ? (float) $variant->sell_price : (float) $product->sell_price;
            $isBaseUnit = true;

            if ($requestedUnitId !== null) {
                /** @var ProductUnit|null $matchedProductUnit */
                $matchedProductUnit = $product->productUnits->firstWhere('unit_id', $requestedUnitId);

                if ($matchedProductUnit) {
                    $resolvedUnitId = $matchedProductUnit->unit_id;
                    $unitName = $matchedProductUnit->unit?->short_name ?? $matchedProductUnit->unit?->name;
                    $conversionFactor = round((float) $matchedProductUnit->conversion_factor, 4);
                    $unitPrice = (float) $matchedProductUnit->sell_price;
                    $isBaseUnit = abs($conversionFactor - 1.0) < 0.0001;
                } elseif ($product->base_unit_id !== null && $requestedUnitId === (int) $product->base_unit_id) {
                    $resolvedUnitId = $product->base_unit_id;
                    $unitName = $product->baseUnit?->short_name ?? $product->baseUnit?->name;
                    $conversionFactor = 1.0;
                    $isBaseUnit = true;
                } else {
                    throw ValidationException::withMessages([
                        "items.{$index}.unit_id" => ["Satuan tidak valid untuk produk {$product->name}."],
                    ]);
                }
            }

            // Resolusi harga grosir (product_price_tiers) otomatis untuk satuan dasar
            if ($isBaseUnit && $variant === null && $product->priceTiers->isNotEmpty()) {
                $applicableTier = $product->priceTiers
                    ->filter(fn ($tier) => (float) $tier->min_qty <= $quantity)
                    ->sortByDesc(fn ($tier) => (float) $tier->min_qty)
                    ->first();

                if ($applicableTier) {
                    $unitPrice = (float) $applicableTier->unit_price;
                }
            }

            $unitPrice = round($unitPrice, 2);
            $costPrice = round((float) ($variant ? $variant->cost_price : $product->cost_price), 2);
            $baseQuantity = round($quantity * $conversionFactor, 4);

            // Resolusi modifier / topping (Cafe/Restoran)
            $resolvedModifiers = [];
            $modifiersTotal = 0.0;
            $rawModifiers = $raw['modifiers'] ?? [];
            if (is_array($rawModifiers) && !empty($rawModifiers)) {
                foreach ($rawModifiers as $mIdx => $rawMod) {
                    $modId = (int) (is_array($rawMod) ? ($rawMod['id'] ?? 0) : $rawMod);
                    if ($modId <= 0) {
                        continue;
                    }
                    /** @var ProductModifier|null $modifier */
                    $modifier = $availableModifiers->get($modId);
                    if (!$modifier || ($modifier->product_id !== null && (int) $modifier->product_id !== (int) $product->id)) {
                        throw ValidationException::withMessages([
                            "items.{$index}.modifiers.{$mIdx}" => ["Modifier / topping tidak valid untuk produk {$product->name}."],
                        ]);
                    }
                    $modPrice = round((float) $modifier->price, 2);
                    $modifiersTotal = round($modifiersTotal + $modPrice, 2);
                    $resolvedModifiers[] = [
                        'id' => $modifier->id,
                        'group_name' => $modifier->group_name,
                        'name' => $modifier->name,
                        'price' => $modPrice,
                    ];
                }
            }

            $effectiveUnitPrice = round($unitPrice + $modifiersTotal, 2);
            $lineGross = round($quantity * $effectiveUnitPrice, 2);

            // Diskon per item
            $itemDiscountType = (string) ($raw['discount_type'] ?? 'none');
            $itemDiscountValue = round(max(0.0, (float) ($raw['discount_value'] ?? 0)), 2);
            $itemDiscountAmount = 0.0;

            if ($itemDiscountType === 'fixed') {
                $itemDiscountAmount = round(min($lineGross, $itemDiscountValue), 2);
            } elseif ($itemDiscountType === 'percent') {
                $itemDiscountValue = round(min(100.0, $itemDiscountValue), 2);
                $itemDiscountAmount = round(min($lineGross, $lineGross * ($itemDiscountValue / 100)), 2);
            } else {
                $itemDiscountType = 'none';
                $itemDiscountValue = 0.0;
            }

            $lineSubtotal = round(max(0.0, $lineGross - $itemDiscountAmount), 2);

            $subtotal = round($subtotal + $lineSubtotal, 2);
            $itemDiscountTotal = round($itemDiscountTotal + $itemDiscountAmount, 2);

            $computedItems[] = [
                'product' => $product,
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'unit_id' => $resolvedUnitId,
                'product_name' => $product->name,
                'variant_name' => $variant?->name,
                'sku' => $variant?->sku ?? $product->sku,
                'unit_name' => $unitName,
                'conversion_factor' => $conversionFactor,
                'quantity' => $quantity,
                'base_quantity' => $baseQuantity,
                'cost_price' => $costPrice,
                'unit_price' => $unitPrice,
                'discount_type' => $itemDiscountType,
                'discount_value' => $itemDiscountValue,
                'discount_amount' => $itemDiscountAmount,
                'subtotal' => $lineSubtotal,
                'notes' => isset($raw['notes']) && $raw['notes'] !== '' ? (string) $raw['notes'] : null,
                'modifiers' => !empty($resolvedModifiers) ? $resolvedModifiers : null,
                'modifiers_total' => $modifiersTotal,
                'assigned_user_id' => !empty($raw['assigned_user_id']) ? (int) $raw['assigned_user_id'] : null,
                'scheduled_at' => $raw['scheduled_at'] ?? null,
                'create_service_assignment' => (bool) ($raw['create_service_assignment'] ?? false),
            ];
        }

        // Diskon transaksi atas subtotal setelah diskon item
        $txDiscountType = (string) ($transactionDiscount['type'] ?? 'none');
        $txDiscountValue = round(max(0.0, (float) ($transactionDiscount['value'] ?? 0)), 2);
        $txDiscountAmount = 0.0;

        if ($txDiscountType === 'fixed') {
            $txDiscountAmount = round(min($subtotal, $txDiscountValue), 2);
        } elseif ($txDiscountType === 'percent') {
            $txDiscountValue = round(min(100.0, $txDiscountValue), 2);
            $txDiscountAmount = round(min($subtotal, $subtotal * ($txDiscountValue / 100)), 2);
        } else {
            $txDiscountType = 'none';
            $txDiscountValue = 0.0;
        }

        $taxableBase = round(max(0.0, $subtotal - $txDiscountAmount), 2);

        // Pajak berdasarkan store_settings.tax
        $taxEnabled = (bool) ($taxSettings['enabled'] ?? false);
        $taxRate = $taxEnabled ? round(max(0.0, (float) ($taxSettings['rate_percent'] ?? 0)), 2) : 0.0;
        $taxInclusive = $taxEnabled ? (bool) ($taxSettings['inclusive'] ?? false) : false;
        $taxLabel = $taxEnabled ? (string) ($taxSettings['label'] ?? 'PPN') : null;

        if (!$taxEnabled || $taxRate <= 0) {
            $taxAmount = 0.0;
            $grandTotal = $taxableBase;
        } elseif (!$taxInclusive) {
            $taxAmount = round($taxableBase * ($taxRate / 100), 2);
            $grandTotal = round($taxableBase + $taxAmount, 2);
        } else {
            $taxAmount = round($taxableBase - ($taxableBase / (1 + ($taxRate / 100))), 2);
            $grandTotal = $taxableBase;
        }

        return [
            'items' => $computedItems,
            'subtotal' => $subtotal,
            'item_discount_total' => $itemDiscountTotal,
            'discount_type' => $txDiscountType,
            'discount_value' => $txDiscountValue,
            'discount_amount' => $txDiscountAmount,
            'tax_label' => $taxLabel,
            'tax_rate' => $taxRate,
            'tax_inclusive' => $taxInclusive,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
        ];
    }
}
