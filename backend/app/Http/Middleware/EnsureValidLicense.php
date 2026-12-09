<?php

namespace App\Http\Middleware;

use App\Domain\Tenant\TenantContext;
use App\Models\License;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidLicense
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!config('a2pos.license.enforce', true)) {
            return $next($request);
        }

        $user = $request->user();
        if (!$user || $user->hasRole('super_admin')) {
            return $next($request);
        }

        // Seluruh akses baca (GET/HEAD/OPTIONS) tetap diizinkan agar data customer tidak pernah terkunci
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        // Whitelist endpoint yang tetap boleh berjalan meski lisensi kedaluwarsa
        if (
            $request->is('api/v1/auth/*')
            || $request->is('api/v1/licenses/*')
            || $request->is('api/v1/reports/*/export')
            || $request->is('api/v1/exports/*')
        ) {
            return $next($request);
        }

        $tenantId = $this->context->tenantId() ?? $user->tenant_id;
        if (!$tenantId) {
            return $next($request);
        }

        $hasActiveLicense = License::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();

        if ($hasActiveLicense) {
            return $next($request);
        }

        $latest = License::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();

        if ($latest && in_array($latest->status, ['suspended', 'revoked'], true)) {
            $code = 'LICENSE_' . strtoupper($latest->status);

            return response()->json([
                'code' => $code,
                'message' => $latest->status === 'suspended'
                    ? 'Lisensi toko sedang ditangguhkan. Anda tetap dapat melihat data dan mengunduh backup.'
                    : 'Lisensi toko telah dicabut. Anda tetap dapat melihat data dan mengunduh backup.',
                'allow_backup' => true,
            ], 403);
        }

        return response()->json([
            'code' => 'LICENSE_EXPIRED',
            'message' => 'Lisensi toko telah berakhir atau belum diaktivasi. Anda tetap dapat melihat data dan mengunduh backup.',
            'allow_backup' => true,
        ], 402);
    }
}
