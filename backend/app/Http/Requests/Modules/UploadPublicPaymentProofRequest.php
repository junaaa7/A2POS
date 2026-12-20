<?php

namespace App\Http\Requests\Modules;

use Illuminate\Foundation\Http\FormRequest;

class UploadPublicPaymentProofRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'proof_image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'sender_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'proof_image.required' => 'Unggah foto/screenshot bukti pembayaran terlebih dahulu.',
            'proof_image.image' => 'Bukti pembayaran harus berupa file gambar yang valid.',
            'proof_image.mimes' => 'Format bukti pembayaran harus JPG, JPEG, PNG, atau WEBP.',
            'proof_image.max' => 'Ukuran file bukti pembayaran maksimal 4 MB.',
            'sender_name.max' => 'Nama pengirim maksimal 100 karakter.',
        ];
    }
}
