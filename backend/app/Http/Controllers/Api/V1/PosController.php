<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductModifier;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StoreSettingService $storeSettings
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $storeId = $this->context->storeId();
        $branchId = $this->context->branchId();

        $categories = Category::where('is_active', true)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'parent_id', 'name', 'icon']);

        // Eager load category agar produk aktif tanpa kategori (category_id = null) tetap tampil
        $products = Product::with([
            'category:id,name',
            'baseUnit:id,name,short_name',
            'variants' => fn ($q) => $q->where('is_active', true)->orderBy('name'),
            'productUnits.unit:id,name,short_name',
            'priceTiers',
            'stocks' => fn ($q) => $q->when($branchId, fn ($sq) => $sq->where('branch_id', $branchId)),
        ])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('is_active', true)
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search') . '%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term));
            })
            ->orderBy('name')
            ->get();

        $customers = Customer::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'code', 'name', 'phone', 'email', 'total_transactions', 'total_spent']);

        $paymentMethods = PaymentMethod::where('store_id', $storeId)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'tenant_id', 'store_id', 'code', 'name', 'type', 'requires_online', 'sort_order']);

        $store = $storeId ? Store::find($storeId) : null;
        $branch = $branchId ? Branch::find($branchId) : null;
        $storeConfig = $store ? $this->storeSettings->getStructuredSettings($store) : null;
        $modules = $storeConfig['settings']['modules'] ?? [];

        $response = [
            'server_time' => now()->toIso8601String(),
            'categories' => $categories,
            'products' => $products,
            'customers' => $customers,
            'payment_methods' => $paymentMethods,
            'store' => $storeConfig['store'] ?? null,
            'branch' => $branch?->only(['id', 'code', 'name', 'phone', 'address', 'is_main']),
            'settings' => $storeConfig['settings'] ?? null,
        ];

        if (!empty($modules['cafe_restaurant'])) {
            $response['dining_tables'] = DiningTable::with('activeTransaction:id,invoice_number,grand_total,status')
                ->where('is_active', true)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('area')
                ->orderBy('code')
                ->get(['id', 'branch_id', 'code', 'name', 'area', 'capacity', 'status', 'active_transaction_id']);

            $response['modifiers'] = ProductModifier::where('is_active', true)
                ->orderBy('group_name')
                ->orderBy('name')
                ->get(['id', 'product_id', 'group_name', 'name', 'price']);
        }

        if (!empty($modules['service_business'])) {
            $response['service_staff'] = User::where('tenant_id', $this->context->tenantId())
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        return response()->json($response);
    }

    public function paymentMethods(): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $storeId = $this->context->storeId();

        $methods = PaymentMethod::where('store_id', $storeId)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'tenant_id', 'store_id', 'code', 'name', 'type', 'requires_online', 'sort_order']);

        return response()->json(['data' => $methods]);
    }
}
