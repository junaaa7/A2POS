<?php

namespace App\Http\Requests\Finance;

use App\Domain\Tenant\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'expense_category_id' => ['sometimes', 'required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tenantId)],
            'expense_date' => ['sometimes', 'required', 'date'],
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'payment_source' => ['sometimes', 'required', Rule::in(['cash_drawer', 'bank', 'other'])],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }
}
