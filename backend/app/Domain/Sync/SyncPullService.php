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
        $serverTime = now();
        $storeId = $this->context->storeId() ?? $device->store_id;
        $branchId = $this->context->branchId() ?? $device->branch_id;
        $sinceCarbon = ($since !== null && trim($since) !== '') ? Carbon::parse($since) : null;
        $isDelta = $sinceCarbon !== null;

        $categoriesQuery = Category::where('is_active', true)->orderBy('name');
        $unitsQuery = Unit::where('is_active', true)->orderBy('name');
        $customersQuery = Customer::orderBy('name');
        $paymentMethodsQuery = PaymentMethod::where('store_id', $storeId)
            ->where('is_active', true)
            ->orderBy('sort_order');

        $productsQuery = Product::with([
            'category:id,name',
            'baseUnit:id,name,short_name',
            'variants' => fn ($q) => $q->where('is_active', true)->orderBy('name'),
            'productUnits.unit:id,name,short_name',
            'priceTiers',
            'stocks' => fn ($q) => $q->where('branch_id', $branchId),
        ])
            ->where('is_active', true)
            ->orderBy('name');

        if ($isDelta) {
            $categoriesQuery->where('updated_at', '>=', $sinceCarbon);
            $unitsQuery->where('updated_at', '>=', $sinceCarbon);
            $customersQuery->where('updated_at', '>=', $sinceCarbon);
            $paymentMethodsQuery->where('updated_at', '>=', $sinceCarbon);
            $productsQuery->where(function ($q) use ($sinceCarbon, $branchId) {
                $q->where('updated_at', '>=', $sinceCarbon)
                    ->orWhereHas('stocks', fn ($s) => $s->where('branch_id', $branchId)->where('updated_at', '>=', $sinceCarbon))
                    ->orWhereHas('variants', fn ($v) => $v->where('updated_at', '>=', $sinceCarbon));
            });
        }

        $deletedIds = [
            'products' => $isDelta
                ? Product::onlyTrashed()->where('deleted_at', '>=', $sinceCarbon)->pluck('id')->values()->all()
                : [],
            'categories' => $isDelta
                ? Category::onlyTrashed()->where('deleted_at', '>=', $sinceCarbon)->pluck('id')->values()->all()
                : [],
            'customers' => $isDelta
                ? Customer::onlyTrashed()->where('deleted_at', '>=', $sinceCarbon)->pluck('id')->values()->all()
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
