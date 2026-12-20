<?php

namespace App\Domain\Tenant;

use App\Domain\Audit\AuditService;
use App\Models\Store;
use App\Models\StoreSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
            'store' => array_merge(
                $store->only([
                    'id', 'name', 'legal_name', 'tax_number', 'phone', 'email', 'address',
                    'currency', 'timezone', 'logo_path',
                    'self_order_qris_enabled', 'qris_image_path', 'qris_merchant_name', 'qris_instructions',
                ]),
                [
                    'logo_url' => $store->logo_url,
                    'qris_image_url' => $store->qris_image_url,
                ]
            ),
            'settings' => $defaults,
        ];
    }

    public function uploadLogo(Store $store, UploadedFile $file): array
    {
        return DB::transaction(function () use ($store, $file) {
            $oldPath = $store->logo_path;
            $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
            $directory = "store-logos/tenant-{$store->tenant_id}";
            $filename = (string) Str::uuid() . '.' . $extension;

            $storedPath = $file->storeAs($directory, $filename, 'public');

            $store->update(['logo_path' => $storedPath]);

            if (
                $oldPath
                && $oldPath !== $storedPath
                && !str_starts_with($oldPath, 'http://')
                && !str_starts_with($oldPath, 'https://')
                && Storage::disk('public')->exists($oldPath)
            ) {
                Storage::disk('public')->delete($oldPath);
            }

            $this->audit->log('store.logo_updated', $store, ['logo_path' => $oldPath], [
                'logo_path' => $storedPath,
            ]);

            return $this->getStructuredSettings($store->fresh());
        });
    }

    public function deleteLogo(Store $store): array
    {
        return DB::transaction(function () use ($store) {
            $oldPath = $store->logo_path;

            if (
                $oldPath
                && !str_starts_with($oldPath, 'http://')
                && !str_starts_with($oldPath, 'https://')
                && Storage::disk('public')->exists($oldPath)
            ) {
                Storage::disk('public')->delete($oldPath);
            }

            $store->update(['logo_path' => null]);

            $this->audit->log('store.logo_deleted', $store, ['logo_path' => $oldPath], [
                'logo_path' => null,
            ]);

            return $this->getStructuredSettings($store->fresh());
        });
    }

    public function uploadQrisImage(Store $store, UploadedFile $file): array
    {
        return DB::transaction(function () use ($store, $file) {
            $oldPath = $store->qris_image_path;
            $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
            $directory = "store-qris/tenant-{$store->tenant_id}";
            $filename = (string) Str::uuid() . '.' . $extension;

            $storedPath = $file->storeAs($directory, $filename, 'public');

            $store->update(['qris_image_path' => $storedPath]);

            if (
                $oldPath
                && $oldPath !== $storedPath
                && !str_starts_with($oldPath, 'http://')
                && !str_starts_with($oldPath, 'https://')
                && Storage::disk('public')->exists($oldPath)
            ) {
                Storage::disk('public')->delete($oldPath);
            }

            $this->audit->log('store.qris_updated', $store, ['qris_image_path' => $oldPath], [
                'qris_image_path' => $storedPath,
            ]);

            return $this->getStructuredSettings($store->fresh());
        });
    }

    public function deleteQrisImage(Store $store): array
    {
        return DB::transaction(function () use ($store) {
            $oldPath = $store->qris_image_path;

            if (
                $oldPath
                && !str_starts_with($oldPath, 'http://')
                && !str_starts_with($oldPath, 'https://')
                && Storage::disk('public')->exists($oldPath)
            ) {
                Storage::disk('public')->delete($oldPath);
            }

            $store->update([
                'qris_image_path' => null,
                'self_order_qris_enabled' => false,
            ]);

            $this->audit->log('store.qris_deleted', $store, ['qris_image_path' => $oldPath], [
                'qris_image_path' => null,
            ]);

            return $this->getStructuredSettings($store->fresh());
        });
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