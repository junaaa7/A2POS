<?php

namespace App\Domain\Sync;

use App\Domain\Tenant\TenantContext;
use App\Models\SyncDevice;
use App\Models\User;
use Illuminate\Http\Request;

class SyncDeviceService
{
    public function __construct(private readonly TenantContext $context) {}

    public function registerOrTouch(Request $request, User $user): SyncDevice
    {
        $tenantId = $this->context->tenantId() ?? $user->tenant_id;
        $storeId = $this->context->storeId() ?? $user->store_id;
        $branchId = $this->context->branchId() ?? $user->branch_id;

        $deviceUuid = trim((string) (
            $request->header('X-Device-ID')
            ?: $request->input('device_uuid')
            ?: "web-user-{$user->id}"
        ));
        $deviceUuid = substr($deviceUuid, 0, 64);

        $deviceName = $request->header('X-Device-Name')
            ?: $request->input('device_name')
            ?: substr((string) $request->userAgent(), 0, 120);

        $platform = $request->header('X-Device-Platform')
            ?: $request->input('platform')
            ?: 'web-pwa';

        $appVersion = $request->header('X-App-Version')
            ?: $request->input('app_version')
            ?: '1.0.0';

        return SyncDevice::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'device_uuid' => $deviceUuid,
            ],
            [
                'store_id' => $storeId,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'device_name' => substr((string) $deviceName, 0, 150),
                'platform' => substr((string) $platform, 0, 80),
                'app_version' => substr((string) $appVersion, 0, 30),
                'last_seen_at' => now(),
                'is_active' => true,
            ]
        );
    }
}
