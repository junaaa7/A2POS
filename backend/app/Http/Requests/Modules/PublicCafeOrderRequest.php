<?php

namespace App\Http\Requests\Modules;

use Illuminate\Foundation\Http\FormRequest;

class PublicCafeOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment_choice' => ['sometimes', 'nullable', 'string', 'in:qris_static'],

            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', 'min:1'],
            'items.*.product_variant_id' => ['nullable', 'integer', 'min:1'],
            'items.*.qty' => ['required_without:items.*.quantity', 'numeric', 'gt:0', 'max:99'],
            'items.*.quantity' => ['required_without:items.*.qty', 'numeric', 'gt:0', 'max:99'],
            'items.*.item_notes' => ['nullable', 'string', 'max:255'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.modifiers' => ['nullable', 'array', 'max:20'],
            'items.*.modifiers.*' => ['integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_choice.in' => 'Pemesanan meja hanya mendukung pembayaran via QRIS.',
            'items.required' => 'Keranjang pesanan tidak boleh kosong.',
            'items.min' => 'Pilih minimal 1 menu sebelum mengirim pesanan.',
            'items.*.qty.gt' => 'Jumlah item harus lebih dari 0.',
            'items.*.quantity.gt' => 'Jumlah item harus lebih dari 0.',
        ];
    }
}
