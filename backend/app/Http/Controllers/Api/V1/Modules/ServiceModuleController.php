<?php

namespace App\Http\Controllers\Api\V1\Modules;

use App\Domain\Modules\Service\ServiceAssignmentService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ServiceAssignment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServiceModuleController extends Controller
{
    public function __construct(
        private readonly ServiceAssignmentService $service,
        private readonly TenantContext $context
    ) {}

    public function index(Request $request): JsonResponse
    {
        $assignments = $this->service->listAssignments($request->only([
            'status',
            'assigned_user_id',
            'customer_id',
            'date_from',
            'date_to',
            'all_branches',
        ]));

        $staff = User::where('tenant_id', $this->context->tenantId())
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'data' => $assignments,
            'staff' => $staff,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'transaction_id' => ['required', 'integer', Rule::exists('transactions', 'id')->where('tenant_id', $tenantId)],
            'transaction_item_id' => ['required', 'integer', Rule::exists('transaction_items', 'id')->where('tenant_id', $tenantId)],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'assigned_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'service_name' => ['nullable', 'string', 'max:180'],
            'service_price' => ['nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', Rule::in(['pending', 'in_progress', 'completed', 'cancelled'])],
            'scheduled_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json([
            'message' => 'Penugasan layanan jasa berhasil dibuat.',
            'data' => $this->service->createManual($validated),
        ], 201);
    }

    public function update(Request $request, ServiceAssignment $assignment): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'in_progress', 'completed', 'cancelled'])],
            'assigned_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'scheduled_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->service->updateStatus(
            $assignment,
            $validated['status'] ?? null,
            array_key_exists('assigned_user_id', $validated) ? ($validated['assigned_user_id'] ? (int) $validated['assigned_user_id'] : null) : null,
            $validated['notes'] ?? null,
            $validated['scheduled_at'] ?? null,
            array_key_exists('assigned_user_id', $validated),
            array_key_exists('notes', $validated),
            array_key_exists('scheduled_at', $validated)
        );

        return response()->json([
            'message' => 'Penugasan layanan jasa diperbarui.',
            'data' => $updated,
        ]);
    }

    public function customerHistory(Customer $customer): JsonResponse
    {
        return response()->json([
            'customer' => $customer->only(['id', 'code', 'name', 'phone', 'email']),
            'data' => $this->service->customerHistory($customer),
        ]);
    }

    public function staffSummary(Request $request): JsonResponse
    {
        $dateFrom = $request->filled('date_from') ? $request->string('date_from')->toString() : null;
        $dateTo = $request->filled('date_to') ? $request->string('date_to')->toString() : null;

        return response()->json([
            'data' => $this->service->staffSummary($dateFrom, $dateTo),
        ]);
    }
}
