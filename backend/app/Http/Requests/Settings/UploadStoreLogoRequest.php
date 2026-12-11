<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UploadStoreLogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'logo' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'logo.required' => 'Pilih file logo toko terlebih dahulu.',
            'logo.image' => 'File logo harus berupa gambar yang valid.',
            'logo.mimes' => 'Format logo harus PNG, JPG, JPEG, atau WEBP.',
            'logo.max' => 'Ukuran file logo maksimal 2 MB.',
        ];
    }
}
