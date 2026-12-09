<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\LicenseLog;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SuperAdminDashboardController extends Controller
{
    public function summary(): JsonResponse
    {
        $totalTenants = Tenant::count();
        $activeTenants = Tenant::where('status', 'active')->count();
        $suspendedTenants = Tenant::where('status', 'suspended')->count();
        $expiredTenants = Tenant::where('status', 'expired')->count();

        $licenseByStatus = License::withoutGlobalScopes()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $licenseByPlan = Plan::withCount(['licenses' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name', 'price'])
            ->map(fn (Plan $p) => [
                'plan_id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'price' => (float) $p->price,
                'licenses_count' => $p->licenses_count,
            ]);

        $activeDevices = LicenseActivation::withoutGlobalScopes()
            ->where('is_active', true)
            ->count();

        $platformTxCount = (int) DB::table('transactions')
            ->whereIn('status', ['completed', 'partial_return', 'returned'])
            ->count();

        $platformRevenue = round((float) DB::table('transactions')
            ->whereIn('status', ['completed', 'partial_return', 'returned'])
            ->sum('grand_total'), 2);

        $recentLogs = LicenseLog::withoutGlobalScopes()
            ->with(['license:id,license_key,type,status', 'tenant:id,code,name', 'actor:id,name'])
            ->latest('created_at')
            ->limit(10)
            ->get();

        $expiringLicenses = License::withoutGlobalScopes()
            ->with(['tenant:id,code,name,owner_email', 'plan:id,code,name'])
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays(14))
            ->orderBy('expires_at')
            ->limit(8)
            ->get(['id', 'tenant_id', 'plan_id', 'license_key', 'type', 'status', 'expires_at']);

        return response()->json([
            'kpi' => [
                'total_tenants' => $totalTenants,
                'active_tenants' => $activeTenants,
                'suspended_tenants' => $suspendedTenants,
                'expired_tenants' => $expiredTenants,
                'active_licenses' => (int) ($licenseByStatus['active'] ?? 0),
                'inactive_licenses' => (int) ($licenseByStatus['inactive'] ?? 0),
                'expired_licenses' => (int) ($licenseByStatus['expired'] ?? 0),
                'suspended_licenses' => (int) ($licenseByStatus['suspended'] ?? 0),
                'revoked_licenses' => (int) ($licenseByStatus['revoked'] ?? 0),
                'active_devices' => $activeDevices,
                'platform_transactions' => $platformTxCount,
                'platform_gmv' => $platformRevenue,
            ],
            'licenses_by_plan' => $licenseByPlan,
            'expiring_licenses' => $expiringLicenses,
            'recent_logs' => $recentLogs,
        ]);
    }
}
