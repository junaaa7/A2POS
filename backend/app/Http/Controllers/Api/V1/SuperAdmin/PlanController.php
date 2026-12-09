<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Audit\AuditService;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(): JsonResponse
    {
        $plans = Plan::withCount(['licenses' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $plans]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'unique:plans,code'],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'numeric', 'min:0'],
            'duration_days' => ['nullable', 'integer', 'min:1'],
            'max_devices' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_branches' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_users' => ['required', 'integer', 'min:1', 'max:1000'],
            'offline_grace_days' => ['required', 'integer', 'min:1', 'max:365'],
            'features' => ['nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $plan = Plan::create($validated);
        $this->audit->log('plan.created', $plan, null, $plan->only(['code', 'name', 'price', 'max_devices']));

        return response()->json(['data' => $plan], 201);
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('plans', 'code')->ignore($plan->id)],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'duration_days' => ['nullable', 'integer', 'min:1'],
            'max_devices' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'max_branches' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'max_users' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'offline_grace_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'features' => ['nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $old = $plan->only(['name', 'price', 'duration_days', 'max_devices', 'is_active']);
        $plan->update($validated);
        $this->audit->log('plan.updated', $plan, $old, $plan->only(['name', 'price', 'duration_days', 'max_devices', 'is_active']));

        return response()->json(['data' => $plan->fresh()]);
    }
}
