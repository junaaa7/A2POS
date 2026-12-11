<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class PinLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tenant_code' => ['required', 'string', 'max:64'],
            'user_id' => ['required', 'integer'],
            'pin' => ['required', 'digits_between:4,6'],
            'branch_id' => ['nullable', 'integer'],
            'device_fingerprint' => ['nullable', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:150'],
        ];
    }
}
