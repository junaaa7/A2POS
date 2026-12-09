<?php

namespace App\Http\Controllers\Api\V1\Modules;

use App\Domain\Modules\Fashion\VariantMatrixService;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FashionModuleController extends Controller
{
    public function __construct(
        private readonly VariantMatrixService $variantMatrixService
    ) {}

    public function generateVariantMatrix(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'sizes' => ['nullable', 'array'],
            'sizes.*' => ['string', 'max:40'],
            'colors' => ['nullable', 'array'],
            'colors.*' => ['string', 'max:50'],
            'default_cost' => ['nullable', 'numeric', 'min:0'],
            'default_sell' => ['nullable', 'numeric', 'min:0'],
            'default_min_stock' => ['nullable', 'numeric', 'min:0'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
        ]);

        $result = $this->variantMatrixService->generateMatrix(
            $product,
            $validated['sizes'] ?? [],
            $validated['colors'] ?? [],
            (float) ($validated['default_cost'] ?? $product->cost_price),
            (float) ($validated['default_sell'] ?? $product->sell_price),
            (float) ($validated['default_min_stock'] ?? $product->min_stock),
            (float) ($validated['initial_stock'] ?? 0)
        );

        return response()->json([
            'message' => "Matriks varian selesai: {$result['created_count']} dibuat, {$result['skipped_count']} dilewati.",
            'data' => $result['product'],
            'created_count' => $result['created_count'],
            'skipped_count' => $result['skipped_count'],
        ], 201);
    }
}
