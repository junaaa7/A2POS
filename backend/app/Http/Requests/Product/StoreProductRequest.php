<?php

namespace App\Http\Requests\Product;

use App\Domain\Tenant\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'base_unit_id' => ['nullable', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'type' => ['required', Rule::in(['standard', 'variant', 'service'])],
            'sku' => ['required', 'string', 'max:64', Rule::unique('products', 'sku')->where('tenant_id', $tenantId)],
            'barcode' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'sell_price' => ['required', 'numeric', 'min:0'],
            'track_stock' => ['sometimes', 'boolean'],
            'min_stock' => ['nullable', 'numeric', 'min:0'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],

            'variants' => ['required_if:type,variant', 'array'],
            'variants.*.sku' => ['required_with:variants', 'string', 'max:64', 'distinct'],
            'variants.*.name' => ['required_with:variants', 'string', 'max:120'],
            'variants.*.barcode' => ['nullable', 'string', 'max:64'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.sell_price' => ['required_with:variants', 'numeric', 'min:0'],
            'variants.*.min_stock' => ['nullable', 'numeric', 'min:0'],
            'variants.*.initial_stock' => ['nullable', 'numeric', 'min:0'],

            'product_units' => ['nullable', 'array'],
            'product_units.*.unit_id' => ['required_with:product_units', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'product_units.*.conversion_factor' => ['required_with:product_units', 'numeric', 'gt:0'],
            'product_units.*.sell_price' => ['required_with:product_units', 'numeric', 'min:0'],
            'product_units.*.barcode' => ['nullable', 'string', 'max:64'],

            'price_tiers' => ['nullable', 'array'],
            'price_tiers.*.min_qty' => ['required_with:price_tiers', 'numeric', 'gt:0'],
            'price_tiers.*.unit_price' => ['required_with:price_tiers', 'numeric', 'min:0'],
        ];
    }
}