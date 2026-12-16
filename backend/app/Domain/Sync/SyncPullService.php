<?php

namespace App\Domain\Sync;

use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncDevice;
use App\Models\Unit;
use Illuminate\Support\Carbon;

class SyncPullService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StoreSettingService $storeSettings
    ) {}

    public function pull(?string $since, SyncDevice $device): array
    {
        $appTimezone = (string) config('app.timezone', 'UTC');
        $serverTime = now()->setTimezone($appTimezone);
        $tenantId = $this->context->tenantId() ?? $device->tenant_id;
        $storeId = $this->context->storeId() ?? $device->store_id;
        $branchId = $this->context->branchId() ?? $device->branch_id;

        $sinceDate = null;
        if ($since !== null && trim($since) !== '') {
            try {
                // Pulihkan tanda '+' pada offset timezone bila ter-decode menjadi spasi di query string
                $normalizedSince = (string) preg_replace('/ (\d{2}:\d{2})$/', '+$1', trim($since));
                $sinceDate = Carbon::parse($normalizedSince)
                    ->setTimezone($appTimezone)
                    ->subSeconds(5);
            } catch (\Throwable) {
                $sinceDate = null;
            }
        }
        $isDelta = $sinceDate !== null;

        $categoriesQuery = Category::where('is_active', true)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('name');
        $unitsQuery = Unit::where('is_active', true)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('name');
        $customersQuery = Customer::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('name');
        $paymentMethodsQuery = PaymentMethod::where('store_id', $storeId)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('is_active', true)
            ->orderBy('sort_order');

        // Eager load category (bukan whereHas/INNER JOIN) agar produk tanpa kategori (category_id = null) tetap tampil
        $productsQuery = Product::with([
            'category:id,name',
            'baseUnit:id,name,short_name',
            'variants' => fn ($q) => $q->where('is_active', true)->orderBy('name'),
            'productUnits.unit:id,name,short_name',
            'priceTiers',
            'stocks' => fn ($q) => $q->when($branchId, fn ($sq) => $sq->where('branch_id', $branchId)),
        ])
            ->when($tenantId, fn ($q) => $q->where('products.tenant_id', $tenantId))
            ->where('products.is_active', true)
            ->orderBy('products.name');

        if ($isDelta) {
            $categoriesQuery->where(fn ($q) => $q->where('created_at', '>=', $sinceDate)->orWhere('updated_at', '>=', $sinceDate));
            $unitsQuery->where(fn ($q) => $q->where('created_at', '>=', $sinceDate)->orWhere('updated_at', '>=', $sinceDate));
            $customersQuery->where(fn ($q) => $q->where('created_at', '>=', $sinceDate)->orWhere('updated_at', '>=', $sinceDate));
            $paymentMethodsQuery->where(fn ($q) => $q->where('created_at', '>=', $sinceDate)->orWhere('updated_at', '>=', $sinceDate));
            $productsQuery->where(function ($q) use ($sinceDate, $branchId) {
                $q->where('products.created_at', '>=', $sinceDate)
                    ->orWhere('products.updated_at', '>=', $sinceDate)
                    ->orWhereHas('stocks', fn ($s) => $s
                        ->when($branchId, fn ($sq) => $sq->where('branch_id', $branchId))
                        ->where('updated_at', '>=', $sinceDate))
                    ->orWhereHas('variants', fn ($v) => $v->where('updated_at', '>=', $sinceDate));
            });
        }

        $deletedProductIds = $isDelta
            ? Product::onlyTrashed()
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('deleted_at', '>=', $sinceDate)
                ->pluck('id')
                ->merge(
                    Product::query()
                        ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                        ->where('is_active', false)
                        ->where('updated_at', '>=', $sinceDate)
                        ->pluck('id')
                )
                ->unique()
                ->values()
                ->all()
            : [];

        $deletedCategoryIds = $isDelta
            ? Category::onlyTrashed()
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('deleted_at', '>=', $sinceDate)
                ->pluck('id')
                ->merge(
                    Category::query()
                        ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                        ->where('is_active', false)
                        ->where('updated_at', '>=', $sinceDate)
                        ->pluck('id')
                )
                ->unique()
                ->values()
                ->all()
            : [];

        $deletedIds = [
            'products' => $deletedProductIds,
            'categories' => $deletedCategoryIds,
            'customers' => $isDelta
                ? Customer::onlyTrashed()
                    ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                    ->where('deleted_at', '>=', $sinceDate)
                    ->pluck('id')
                    ->values()
                    ->all()
                : [],
        ];

        $store = $storeId ? Store::find($storeId) : null;
        $branch = $branchId ? Branch::find($branchId) : null;
        $storeConfig = $store ? $this->storeSettings->getStructuredSettings($store) : null;

        $device->update([
            'last_pulled_at' => $serverTime,
            'last_seen_at' => $serverTime,
        ]);

        return [
            'sync_type' => $isDelta ? 'delta' : 'full',
            'server_time' => $serverTime->toIso8601String(),
            'device_uuid' => $device->device_uuid,
            'categories' => $categoriesQuery->get(['id', 'tenant_id', 'parent_id', 'name', 'icon', 'is_active', 'updated_at']),
            'units' => $unitsQuery->get(['id', 'tenant_id', 'name', 'short_name', 'is_active', 'updated_at']),
            'products' => $productsQuery->get(),
            'customers' => $customersQuery->get(['id', 'tenant_id', 'code', 'name', 'phone', 'email', 'address', 'total_transactions', 'total_spent', 'updated_at']),
            'payment_methods' => $paymentMethodsQuery->get(['id', 'tenant_id', 'store_id', 'code', 'name', 'type', 'requires_online', 'is_active', 'sort_order', 'updated_at']),
            'store' => $storeConfig['store'] ?? null,
            'branch' => $branch?->only(['id', 'code', 'name', 'phone', 'address', 'is_main']),
            'store_settings' => $storeConfig['settings'] ?? null,
            'deleted_ids' => $deletedIds,
        ];
    }
}
