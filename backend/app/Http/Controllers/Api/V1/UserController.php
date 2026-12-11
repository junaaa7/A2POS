<?php
// app/Http/Controllers/Api/V1/UserController.php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditService $audit
    ) {}

    public function index(): JsonResponse
    {
        $users = User::with(['roles:id,name,label', 'branch:id,name'])
            ->where('tenant_id', $this->context->tenantId())
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $users]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'string', 'min:8'],
            'pin' => ['nullable', 'digits_between:4,6'],
            'role' => ['required', Rule::in(['owner', 'admin', 'cashier'])],
            'branch_id' => [
                'required',
                Rule::exists('branches', 'id')->where('tenant_id', $this->context->tenantId()),
            ],
        ]);

        $user = DB::transaction(function () use ($validated) {
            $role = Role::where('name', $validated['role'])->firstOrFail();
            $branch = Branch::findOrFail($validated['branch_id']);

            $user = User::create([
                'tenant_id' => $this->context->tenantId(),
                'store_id' => $branch->store_id,
                'branch_id' => $branch->id,
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'password' => $validated['password'],
                'pin_hash' => isset($validated['pin']) ? Hash::make($validated['pin']) : null,
                'is_active' => true,
            ]);

            $user->roles()->sync([$role->id]);
            $this->audit->log('user.created', $user, null, $user->only(['name', 'email', 'branch_id']));

            return $user->load(['roles:id,name,label', 'branch:id,name']);
        });

        return response()->json(['data' => $user], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        // Isolasi eksplisit: User tidak memakai BelongsToTenant global scope agar Auth::login tetap jalan
        $user = User::where('tenant_id', $this->context->tenantId())->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'pin' => ['nullable', 'digits_between:4,6'],
            'clear_pin' => ['sometimes', 'boolean'],
            'role' => ['sometimes', Rule::in(['owner', 'admin', 'cashier'])],
            'branch_id' => [
                'sometimes',
                Rule::exists('branches', 'id')->where('tenant_id', $this->context->tenantId()),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($user, $validated) {
            $old = $user->only(['name', 'phone', 'branch_id', 'is_active']);
            $updateData = collect($validated)->except(['role', 'pin', 'clear_pin'])->toArray();

            if (!empty($validated['clear_pin'])) {
                $updateData['pin_hash'] = null;
            } elseif (isset($validated['pin']) && $validated['pin'] !== '') {
                $updateData['pin_hash'] = Hash::make($validated['pin']);
            }

            $user->update($updateData);

            if (isset($validated['role'])) {
                $role = Role::where('name', $validated['role'])->firstOrFail();
                $user->roles()->sync([$role->id]);
            }

            $auditNew = collect($validated)->except(['pin'])->toArray();
            if (!empty($validated['clear_pin'])) {
                $auditNew['pin_cleared'] = true;
            } elseif (isset($validated['pin']) && $validated['pin'] !== '') {
                $auditNew['pin_updated'] = true;
            }

            $this->audit->log('user.updated', $user, $old, $auditNew);
        });

        return response()->json(['data' => $user->fresh(['roles:id,name,label', 'branch:id,name'])]);
    }
}