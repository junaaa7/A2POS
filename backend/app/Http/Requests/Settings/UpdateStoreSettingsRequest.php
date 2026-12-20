<?php
// app/Http/Requests/Settings/UpdateStoreSettingsRequest.php
namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStoreSettingsRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'store.name' => ['sometimes', 'required', 'string', 'max:150'],
            'store.legal_name' => ['nullable', 'string', 'max:150'],
            'store.tax_number' => ['nullable', 'string', 'max:50'],
            'store.phone' => ['nullable', 'string', 'max:30'],
            'store.email' => ['nullable', 'email', 'max:150'],
            'store.address' => ['nullable', 'string', 'max:500'],
            'store.currency' => ['sometimes', 'string', 'in:IDR,USD,SGD,MYR'],
            'store.timezone' => ['sometimes', 'timezone'],
            'store.self_order_qris_enabled' => ['sometimes', 'boolean'],
            'store.qris_merchant_name' => ['nullable', 'string', 'max:150'],
            'store.qris_instructions' => ['nullable', 'string', 'max:1000'],
            'settings.tax.enabled' => ['sometimes', 'boolean'],
            'settings.tax.rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'settings.tax.inclusive' => ['sometimes', 'boolean'],
            'settings.tax.label' => ['sometimes', 'string', 'max:30'],
            'settings.receipt.paper_size' => ['sometimes', 'in:58mm,80mm'],
            'settings.receipt.header_text' => ['nullable', 'string', 'max:200'],
            'settings.receipt.footer_text' => ['nullable', 'string', 'max:300'],
            'settings.receipt.show_logo' => ['sometimes', 'boolean'],
            'settings.receipt.show_cashier' => ['sometimes', 'boolean'],
            'settings.modules.retail_fashion' => ['sometimes', 'boolean'],
            'settings.modules.cafe_restaurant' => ['sometimes', 'boolean'],
            'settings.modules.grocery_minimarket' => ['sometimes', 'boolean'],
            'settings.modules.service_business' => ['sometimes', 'boolean'],
        ];
    }
}