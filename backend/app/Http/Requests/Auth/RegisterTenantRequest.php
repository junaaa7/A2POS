<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'owner_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email', 'unique:tenants,owner_email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]{1,13}$/'],
            'store_name' => ['required', 'string', 'max:150'],
            'business_type' => ['required', 'string', Rule::in(['retail', 'fashion', 'cafe_restaurant', 'grocery', 'service', 'general'])],
            'address' => ['nullable', 'string', 'max:500'],
            'device_fingerprint' => ['nullable', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Nomor HP / WhatsApp hanya boleh berisi angka dan maksimal 13 digit.',
        ];
    }
}
