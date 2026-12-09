<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditService $audit
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Branch::where('store_id', $this->context->storeId())->orderByDesc('is_main')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => [
                'required', 'string', 'max:32',
                Rule::unique('branches')->where('tenant_id', $this->context->tenantId()),
            ],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);

        $branch = Branch::create([
            ...$validated,
            'store_id' => $this->context->storeId(),
        ]);

        $this->audit->log('branch.created', $branch, null, $branch->toArray());

        return response()->json(['data' => $branch], 201);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $old = $branch->only(array_keys($validated));
        $branch->update($validated);
        $this->audit->log('branch.updated', $branch, $old, $validated);

        return response()->json(['data' => $branch]);
    }
}