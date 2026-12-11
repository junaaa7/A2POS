<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\License\LicenseService;
use App\Http\Controllers\Controller;
use App\Models\License;
use App\Models\LicenseLog;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LicenseManagementController extends Controller
{
    public function __construct(private readonly LicenseService $service) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $licenses = License::withoutGlobalScopes()
            ->with(['tenant:id,code,name,owner_email,status', 'plan:id,code,name,price,duration_days,max_devices,offline_grace_days'])
            ->withCount(['activations as active_devices_count' => fn ($q) => $q->withoutGlobalScopes()->where('is_active', true)])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->toString()))
            ->when($request->filled('tenant_id'), fn ($q) => $q->where('tenant_id', $request->integer('tenant_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search')->toString() . '%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('license_key', 'like', $term)
                        ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', $term)->orWhere('code', 'like', $term));
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($licenses);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'max_devices' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'offline_grace_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'duration_days' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'auto_activate' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $tenant = Tenant::findOrFail($validated['tenant_id']);
        $plan = Plan::findOrFail($validated['plan_id']);

        $license = $this->service->generate($tenant, $plan, $validated, $request->user());

        return response()->json(['data' => $license], 201);
    }

    public function show(int $id): JsonResponse
    {
        $license = License::withoutGlobalScopes()
            ->with([
                'tenant:id,code,name,owner_email,status',
                'plan',
                'activations' => fn ($q) => $q->withoutGlobalScopes()->orderByDesc('is_active')->orderByDesc('activated_at'),
            ])
            ->findOrFail($id);

        return response()->json(['data' => $license]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $license = License::withoutGlobalScopes()->findOrFail($id);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended', 'revoked'])],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $updated = $this->service->updateStatus($license, $validated['status'], $validated['reason'] ?? null, $request->user());

        return response()->json(['data' => $updated]);
    }

    public function renew(Request $request, int $id): JsonResponse
    {
        $license = License::withoutGlobalScopes()->findOrFail($id);
        $validated = $request->validate([
            'extend_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'expires_at' => ['nullable', 'date'],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'is_lifetime' => ['sometimes', 'boolean'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $isLifetimeFlag = (bool) ($validated['is_lifetime'] ?? false);

        $renewed = $this->service->renew(
            $license,
            $isLifetimeFlag ? null : ($validated['extend_days'] ?? null),
            $isLifetimeFlag ? null : ($validated['expires_at'] ?? null),
            $validated['plan_id'] ?? null,
            $request->user(),
            isset($validated['amount_paid']) ? (float) $validated['amount_paid'] : null,
            $validated['notes'] ?? null
        );

        return response()->json(['data' => $renewed]);
    }

    public function resetDevices(Request $request, int $id): JsonResponse
    {
        $license = License::withoutGlobalScopes()->findOrFail($id);
        $validated = $request->validate([
            'activation_id' => ['nullable', 'integer'],
        ]);

        $deactivatedCount = $this->service->resetDevices(
            $license,
            $validated['activation_id'] ?? null,
            $request->user()
        );

        return response()->json([
            'message' => "Berhasil mereset {$deactivatedCount} perangkat.",
            'deactivated_count' => $deactivatedCount,
        ]);
    }

    public function logs(int $id): JsonResponse
    {
        License::withoutGlobalScopes()->findOrFail($id);

        $logs = LicenseLog::withoutGlobalScopes()
            ->with('actor:id,name')
            ->where('license_id', $id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return response()->json(['data' => $logs]);
    }
}
