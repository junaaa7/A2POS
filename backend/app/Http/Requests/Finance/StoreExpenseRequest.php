<?php

namespace App\Http\Requests\Finance;

use App\Domain\Tenant\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenantId)],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'expense_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_source' => ['required', Rule::in(['cash_drawer', 'bank', 'other'])],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }
}
