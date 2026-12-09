<?php

namespace App\Domain\Tenant;

use App\Domain\Audit\AuditService;
use App\Models\Store;
use App\Models\StoreSetting;
use Illuminate\Support\Facades\DB;

class StoreSettingService
{
    public function __construct(private readonly AuditService $audit) {}

    public function getStructuredSettings(Store $store): array
    {
        $rows = StoreSetting::where('store_id', $store->id)->get();

        $defaults = [
            'tax' => [
                'enabled' => false,
                'rate_percent' => 11,
                'inclusive' => false,
                'label' => 'PPN',
            ],
            'receipt' => [
                'paper_size' => '58mm',
                'header_text' => $store->name,
                'footer_text' => 'Terima kasih atas kunjungan Anda!',
                'show_logo' => true,
                'show_cashier' => true,
            ],
            'modules' => [
                'retail_fashion' => false,
                'cafe_restaurant' => false,
                'grocery_minimarket' => false,
                'service_business' => false,
            ],
        ];

        foreach ($rows as $row) {
            $defaults[$row->group][$row->key] = $row->value;
        }

        return [
            'store' => $store->only(['id', 'name', 'legal_name', 'tax_number', 'phone', 'email', 'address', 'currency', 'timezone', 'logo_path']),
            'settings' => $defaults,
        ];
    }

    public function update(Store $store, array $storeData, array $settingsPayload): array
    {
        return DB::transaction(function () use ($store, $storeData, $settingsPayload) {
            $oldStore = $store->only(array_keys($storeData));
            if (!empty($storeData)) {
                $store->update($storeData);
            }

            foreach ($settingsPayload as $group => $items) {
                foreach ($items as $key => $value) {
                    StoreSetting::updateOrCreate(
                        [
                            'tenant_id' => $store->tenant_id,
                            'store_id' => $store->id,
                            'group' => $group,
                            'key' => $key,
                        ],
                        ['value' => $value]
                    );
                }
            }

            $this->audit->log('store_settings.updated', $store, $oldStore, [
                'store' => $storeData,
                'settings' => $settingsPayload,
            ]);

            return $this->getStructuredSettings($store->fresh());
        });
    }

    public function isModuleEnabled(int $storeId, string $module): bool
    {
        $value = StoreSetting::where('store_id', $storeId)
            ->where('group', 'modules')
            ->where('key', $module)
            ->value('value');

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function applyBusinessPreset(Store $store, string $preset): array
    {
        $presets = [
            'retail' => [
                'retail_fashion' => true,
                'cafe_restaurant' => false,
                'grocery_minimarket' => false,
                'service_business' => false,
            ],
            'fashion' => [
                'retail_fashion' => true,
                'cafe_restaurant' => false,
                'grocery_minimarket' => false,
                'service_business' => false,
            ],
            'cafe_restaurant' => [
                'retail_fashion' => false,
                'cafe_restaurant' => true,
                'grocery_minimarket' => false,
                'service_business' => false,
            ],
            'grocery' => [
                'retail_fashion' => false,
                'cafe_restaurant' => false,
                'grocery_minimarket' => true,
                'service_business' => false,
            ],
            'service' => [
                'retail_fashion' => false,
                'cafe_restaurant' => false,
                'grocery_minimarket' => false,
                'service_business' => true,
            ],
            'general' => [
                'retail_fashion' => false,
                'cafe_restaurant' => false,
                'grocery_minimarket' => false,
                'service_business' => false,
            ],
        ];

        $modules = $presets[$preset] ?? $presets['general'];

        return $this->update($store, [], ['modules' => $modules]);
    }
}