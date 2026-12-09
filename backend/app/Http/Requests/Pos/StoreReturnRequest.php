<?php

namespace App\Http\Requests\Pos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'refund_method' => ['required', Rule::in(['cash', 'transfer', 'qris', 'card', 'store_credit'])],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'supervisor_pin' => ['nullable', 'string', 'min:4', 'max:8'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.transaction_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_refund' => ['nullable', 'numeric', 'min:0'],
            'items.*.restock' => ['sometimes', 'boolean'],
            'items.*.condition' => ['sometimes', Rule::in(['good', 'damaged', 'expired'])],
        ];
    }
}
