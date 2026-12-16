<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Audit\AuditService;
use App\Domain\License\LicenseService;
use App\Domain\Tenant\BusinessCategoryPresetService;
use App\Domain\Tenant\TenantPurgeService;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantManagementController extends Controller
{
    public function __construct(
        private readonly LicenseService $licenseService,
        private readonly BusinessCategoryPresetService $categoryPresets,
        private readonly TenantPurgeService $purgeService,
        private readonly AuditService $audit
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $tenants = Tenant::withCount(['branches', 'users'])
            ->with(['licenses' => fn ($q) => $q->withoutGlobalScopes()->with('plan:id,code,name')->orderByDesc('id')])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search')->toString() . '%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $term)
                    ->orWhere('code', 'like', $term)
                    ->orWhere('owner_email', 'like', $term));
            })
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $tenants->getCollection()->transform(function (Tenant $t) {
            $latest = $t->licenses->first();
            $t->setAttribute('latest_license', $latest ? [
                'id' => $latest->id,
                'license_key' => $latest->license_key,
                'type' => $latest->type,
                'status' => $latest->status,
                'plan_name' => $latest->plan?->name,
                'expires_at' => $latest->expires_at?->toIso8601String(),
            ] : null);
            $t->unsetRelation('licenses');
            return $t;
        });

        return response()->json($tenants);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:32', 'unique:tenants,code'],
            'business_type' => ['required', Rule::in(['retail', 'fashion', 'cafe_restaurant', 'grocery', 'service', 'general'])],
            'phone' => ['nullable', 'string', 'regex:/^[0-9]{1,13}$/'],
            'address' => ['nullable', 'string', 'max:500'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'unique:tenants,owner_email', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:8'],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'auto_activate_license' => ['sometimes', 'boolean'],
        ], [
            'phone.regex' => 'Nomor HP / WhatsApp hanya boleh berisi angka dan maksimal 13 digit.',
        ]);

        $result = DB::transaction(function () use ($validated, $request) {
            $code = !empty($validated['code'])
                ? strtoupper(trim($validated['code']))
                : 'T-' . strtoupper(Str::random(6));

            $tenant = Tenant::create([
                'code' => $code,
                'name' => $validated['name'],
                'owner_email' => $validated['owner_email'],
                'phone' => $validated['phone'] ?? null,
                'business_type' => $validated['business_type'],
                'status' => 'active',
            ]);

            $store = Store::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'name' => $validated['name'],
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['owner_email'],
                'address' => $validated['address'] ?? null,
                'currency' => 'IDR',
                'timezone' => 'Asia/Jakarta',
            ]);

            $branch = Branch::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'code' => 'CAB-PUSAT',
                'name' => 'Cabang Pusat',
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'is_main' => true,
            ]);

            $methods = [
                ['code' => 'cash', 'name' => 'Tunai', 'type' => 'cash', 'requires_online' => false, 'sort_order' => 1],
                ['code' => 'qris_dynamic', 'name' => 'QRIS Online', 'type' => 'qris', 'requires_online' => true, 'sort_order' => 2],
                ['code' => 'bank_transfer', 'name' => 'Transfer Bank', 'type' => 'transfer', 'requires_online' => false, 'sort_order' => 3],
                ['code' => 'debit_card', 'name' => 'Kartu Debit/Kredit', 'type' => 'card', 'requires_online' => false, 'sort_order' => 4],
            ];
            foreach ($methods as $m) {
                PaymentMethod::withoutGlobalScopes()->create(array_merge($m, [
                    'tenant_id' => $tenant->id,
                    'store_id' => $store->id,
                ]));
            }

            $this->categoryPresets->seedDefaultCategories($tenant->id, $tenant->business_type);

            $owner = User::create([
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'branch_id' => $branch->id,
                'name' => $validated['owner_name'],
                'email' => $validated['owner_email'],
                'phone' => $validated['phone'] ?? null,
                'password' => $validated['owner_password'],
                'is_active' => true,
            ]);

            $ownerRole = Role::where('name', 'owner')->firstOrFail();
            $owner->roles()->sync([$ownerRole->id]);

            $license = null;
            if (!empty($validated['plan_id'])) {
                $plan = Plan::findOrFail($validated['plan_id']);
                $license = $this->licenseService->generate(
                    $tenant,
                    $plan,
                    ['auto_activate' => (bool) ($validated['auto_activate_license'] ?? false)],
                    $request->user()
                );
            }

            $this->audit->log('tenant.created', $tenant, null, [
                'code' => $tenant->code,
                'name' => $tenant->name,
                'owner_email' => $tenant->owner_email,
            ]);

            return [
                'tenant' => $tenant->loadCount(['branches', 'users']),
                'store' => $store,
                'branch' => $branch,
                'owner' => $owner->only(['id', 'name', 'email']),
                'license' => $license,
            ];
        });

        return response()->json(['data' => $result], 201);
    }

    public function updateStatus(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended', 'expired'])],
        ]);

        $old = $tenant->status;
        $tenant->update(['status' => $validated['status']]);

        $this->audit->log('tenant.status_updated', $tenant, ['status' => $old], ['status' => $validated['status']]);

        return response()->json(['data' => $tenant->fresh()]);
    }

    public function destroy(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'confirm_code' => ['required', 'string'],
        ], [
            'confirm_code.required' => "Kode toko konfirmasi wajib diisi. Ketik persis kode toko ({$tenant->code}) untuk melanjutkan.",
        ]);

        // Lapis 1: Wajib ditangguhkan (suspended) terlebih dahulu
        if ($tenant->status !== 'suspended') {
            return response()->json([
                'message' => 'Customer harus ditangguhkan (Suspended) terlebih dahulu sebelum dapat dihapus permanen.',
            ], 422);
        }

        // Lapis 2: Wajib mengetik persis kode toko (case-sensitive)
        if (trim((string) $validated['confirm_code']) !== $tenant->code) {
            return response()->json([
                'message' => "Kode toko konfirmasi tidak cocok. Ketik persis kode toko ({$tenant->code}) untuk melanjutkan.",
                'errors' => [
                    'confirm_code' => ["Kode toko konfirmasi tidak cocok. Ketik persis kode toko ({$tenant->code})."],
                ],
            ], 422);
        }

        $name = $tenant->name;
        $code = $tenant->code;
        $summary = $this->purgeService->purge($tenant, $request->user());

        return response()->json([
            'message' => "Customer {$name} ({$code}) beserta seluruh data dan filenya berhasil dihapus permanen.",
            'deleted' => $summary,
        ]);
    }
}
