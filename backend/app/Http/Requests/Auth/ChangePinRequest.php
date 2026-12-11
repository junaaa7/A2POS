<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ChangePinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'new_pin' => ['required', 'digits_between:4,6'],
            'current_password' => ['nullable', 'string'],
            'current_pin' => ['nullable', 'digits_between:4,6'],
        ];
    }
}
