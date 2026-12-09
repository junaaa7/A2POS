<?php

namespace App\Http\Middleware;

use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleEnabled
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StoreSettingService $storeSettings
    ) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $storeId = $this->context->storeId() ?? $request->user()?->store_id;

        if (!$storeId || !$this->storeSettings->isModuleEnabled((int) $storeId, $module)) {
            return response()->json([
                'code' => 'MODULE_DISABLED',
                'module' => $module,
                'message' => 'Modul bisnis ini belum diaktifkan di Pengaturan Toko.',
            ], 403);
        }

        return $next($request);
    }
}
