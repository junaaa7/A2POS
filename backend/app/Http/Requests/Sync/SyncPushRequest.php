<?php

namespace App\Http\Requests\Sync;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'device_uuid' => ['nullable', 'string', 'max:64'],
            'device_name' => ['nullable', 'string', 'max:150'],
            'platform' => ['nullable', 'string', 'max:80'],
            'app_version' => ['nullable', 'string', 'max:30'],

            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.client_uuid' => ['required', 'string', 'max:36'],
            'items.*.idempotency_key' => ['nullable', 'string', 'max:100'],
            'items.*.entity_type' => ['required', Rule::in(['transaction', 'customer'])],
            'items.*.created_offline_at' => ['nullable', 'date'],
            'items.*.payload' => ['required', 'array'],
        ];
    }
}
