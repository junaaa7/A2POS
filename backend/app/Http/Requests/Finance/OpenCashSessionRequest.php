<?php

namespace App\Http\Requests\Finance;

use Illuminate\Foundation\Http\FormRequest;

class OpenCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'opening_cash' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'opening_cash.required' => 'Modal awal laci kasir wajib diisi.',
            'opening_cash.numeric' => 'Modal awal laci kasir harus berupa angka yang valid.',
            'opening_cash.gt' => 'Modal awal laci kasir harus lebih dari Rp 0.',
        ];
    }
}
