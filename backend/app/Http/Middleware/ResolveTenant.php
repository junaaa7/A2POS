<?php

namespace App\Http\Middleware;

use App\Domain\Tenant\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'Akun pengguna dinonaktifkan.'], 403);
        }

        // Super Admin tidak terikat tenant pada route platform
        if ($user->hasRole('super_admin')) {
            return $next($request);
        }

        if (!$user->tenant_id || !$user->tenant) {
            return response()->json(['message' => 'Konteks tenant tidak valid.'], 403);
        }

        if ($user->tenant->status === 'suspended') {
            return response()->json(['message' => 'Akun toko sedang ditangguhkan.'], 403);
        }

        // Set konteks tenant dasar terlebih dahulu sebelum query cabang
        $branchId = $user->branch_id;
        $this->context->set($user->tenant_id, $user->store_id, $branchId);

        // Validasi header branch jika user memiliki akses multi-cabang (Owner/Admin)
        if ($request->hasHeader('X-Branch-ID') && $user->hasAnyRole(['owner', 'admin'])) {
            $requestedBranch = (int) $request->header('X-Branch-ID');
            $branchExists = $user->tenant->branches()->where('id', $requestedBranch)->exists();
            if ($branchExists) {
                $this->context->set($user->tenant_id, $user->store_id, $requestedBranch);
            }
        }

        return $next($request);
    }
}