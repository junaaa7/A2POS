<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\License\LicenseService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LicenseController extends Controller
{
    public function __construct(private readonly LicenseService $service) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $license = $this->service->findPrimaryLicenseForTenant($user->tenant_id);

        return response()->json([
            'enforced' => (bool) config('a2pos.license.enforce', true),
            'license' => $this->service->formatLicenseSummary($license),
            'latest_version' => $this->service->getLatestAppVersion(),
        ]);
    }

    public function activate(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user->hasPermission('settings.update') && !$user->hasAnyRole(['owner', 'admin'])) {
            return response()->json([
                'message' => 'Hanya Owner atau Admin toko yang dapat mengaktivasi lisensi.',
            ], 403);
        }

        $validated = $request->validate([
            'license_key' => ['required', 'string', 'min:8', 'max:64'],
            'device_fingerprint' => ['required', 'string', 'min:8', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:150'],
            'platform' => ['nullable', 'string', 'max:80'],
            'app_version' => ['nullable', 'string', 'max:30'],
        ]);

        $result = $this->service->activate(
            $validated['license_key'],
            $validated['device_fingerprint'],
            [
                'device_name' => $validated['device_name'] ?? substr((string) $request->userAgent(), 0, 120),
                'platform' => $validated['platform'] ?? $request->header('X-Device-Platform', 'web-pwa'),
                'app_version' => $validated['app_version'] ?? $request->header('X-App-Version', '1.0.0'),
            ],
            $user
        );

        $status = (int) ($result['http_status'] ?? 200);
        unset($result['http_status']);

        return response()->json($result, $status);
    }

    public function validateLicense(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_fingerprint' => ['required', 'string', 'min:8', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:150'],
            'platform' => ['nullable', 'string', 'max:80'],
            'app_version' => ['nullable', 'string', 'max:30'],
        ]);

        $result = $this->service->validate(
            $validated['device_fingerprint'],
            [
                'device_name' => $validated['device_name'] ?? substr((string) $request->userAgent(), 0, 120),
                'platform' => $validated['platform'] ?? $request->header('X-Device-Platform', 'web-pwa'),
                'app_version' => $validated['app_version'] ?? $request->header('X-App-Version', '1.0.0'),
            ],
            $request->user()
        );

        return response()->json($result);
    }
}
