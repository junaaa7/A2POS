<?php

namespace App\Http\Requests\Inventory;

use App\Domain\Tenant\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'scope_type' => ['sometimes', 'string', Rule::in(['all', 'category'])],
            'category_id' => [
                'nullable',
                'required_if:scope_type,category',
                'integer',
                Rule::exists('categories', 'id')->where('tenant_id', $tenantId),
            ],
            'is_blind_count' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],

            // Kompatibilitas backward (mode legacy Phase 2 jika items dikirim langsung)
            'finalize' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => ['required_with:items', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('tenant_id', $tenantId)],
            'items.*.physical_qty' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'category_id.required_if' => 'Pilih kategori produk terlebih dahulu jika cakupan Per Kategori.',
        ];
    }
}
