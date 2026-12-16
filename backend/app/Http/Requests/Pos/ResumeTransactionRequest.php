<?php

namespace App\Http\Requests\Pos;

use App\Domain\Tenant\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResumeTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'order_type' => ['sometimes', Rule::in(['retail', 'dine_in', 'takeaway', 'service'])],
            'dining_table_id' => ['nullable', 'integer', Rule::exists('dining_tables', 'id')->where('tenant_id', $tenantId)],
            'release_table' => ['sometimes', 'boolean'],
            'cash_session_id' => ['nullable', 'integer'],
            'discount_type' => ['sometimes', Rule::in(['none', 'fixed', 'percent'])],
            'discount_value' => ['sometimes', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],

            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => ['required_with:items', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('tenant_id', $tenantId)],
            'items.*.unit_id' => ['nullable', 'integer', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.discount_type' => ['sometimes', Rule::in(['none', 'fixed', 'percent'])],
            'items.*.discount_value' => ['sometimes', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.modifiers' => ['nullable', 'array'],
            'items.*.modifiers.*' => ['integer', Rule::exists('product_modifiers', 'id')->where('tenant_id', $tenantId)],
            'items.*.assigned_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'items.*.scheduled_at' => ['nullable', 'date'],
            'items.*.create_service_assignment' => ['sometimes', 'boolean'],

            'payments' => ['nullable', 'array'],
            'payments.*.payment_method_id' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('tenant_id', $tenantId)],
            'payments.*.method_code' => ['nullable', 'string', 'max:40'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
            'payments.*.reference_number' => ['nullable', 'string', 'max:100'],
        ];
    }
}
