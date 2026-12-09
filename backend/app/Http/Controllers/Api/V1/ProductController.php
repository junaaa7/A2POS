<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Product\ProductService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Product\StoreProductRequest;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $service,
        private readonly TenantContext $context
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->context->branchId();
        $products = Product::with([
            'category:id,name',
            'baseUnit:id,name,short_name',
            'variants',
            'productUnits.unit:id,name,short_name',
            'priceTiers',
            'stocks' => fn ($q) => $q->where('branch_id', $branchId),
        ])
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search') . '%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term));
            })
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 25));

        return response()->json($products);
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->service->create($request->validated(), $request->file('image'));

        return response()->json(['data' => $product], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json([
            'data' => $product->load(['category', 'baseUnit', 'variants', 'productUnits.unit', 'priceTiers', 'stocks']),
        ]);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'base_unit_id' => ['nullable', Rule::exists('units', 'id')->where('tenant_id', $tenantId)],
            'sku' => ['sometimes', 'required', 'string', 'max:64', Rule::unique('products')->where('tenant_id', $tenantId)->ignore($product->id)],
            'barcode' => ['nullable', 'string', 'max:64'],
            'name' => ['sometimes', 'required', 'string', 'max:180'],
            'description' => ['nullable', 'string'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'cost_price' => ['sometimes', 'numeric', 'min:0'],
            'sell_price' => ['sometimes', 'numeric', 'min:0'],
            'min_stock' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'product_units' => ['sometimes', 'array'],
            'price_tiers' => ['sometimes', 'array'],
        ]);

        return response()->json([
            'data' => $this->service->update($product, $validated, $request->file('image')),
        ]);
    }

    public function destroy(Product $product): JsonResponse
    {
        $product->delete();
        return response()->json(['message' => 'Produk dihapus.']);
    }

    public function findByBarcode(string $code): JsonResponse
    {
        $variant = ProductVariant::with('product.baseUnit')->where('barcode', $code)->first();
        if ($variant) {
            return response()->json(['match' => 'variant', 'product' => $variant->product, 'variant' => $variant, 'product_unit' => null]);
        }

        $productUnit = ProductUnit::with(['product.baseUnit', 'unit'])->where('barcode', $code)->first();
        if ($productUnit) {
            return response()->json(['match' => 'unit', 'product' => $productUnit->product, 'variant' => null, 'product_unit' => $productUnit]);
        }

        $product = Product::with(['baseUnit', 'variants', 'productUnits.unit', 'priceTiers'])
            ->where('barcode', $code)
            ->orWhere('sku', $code)
            ->firstOrFail();

        return response()->json(['match' => 'product', 'product' => $product, 'variant' => null, 'product_unit' => null]);
    }
}