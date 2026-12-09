<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\ExpenseService;
use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseCategoryController extends Controller
{
    public function __construct(private readonly ExpenseService $service) {}

    public function index(): JsonResponse
    {
        $categories = ExpenseCategory::withCount('expenses')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $categories]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->service->createCategory($validated)], 201);
    }

    public function update(Request $request, ExpenseCategory $expenseCategory): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->service->updateCategory($expenseCategory, $validated)]);
    }

    public function destroy(ExpenseCategory $expenseCategory): JsonResponse
    {
        $this->service->deleteCategory($expenseCategory);

        return response()->json(['message' => 'Kategori pengeluaran dihapus.']);
    }
}
