<?php
// app/Http/Controllers/Api/V1/AuthController.php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditService;
use App\Domain\Auth\PinAuthService;
use App\Domain\Auth\RegistrationOtpService;
use App\Domain\License\LicenseService;
use App\Domain\Tenant\RegisterTenantService;
use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePinRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\PinLoginRequest;
use App\Http\Requests\Auth\RegisterTenantRequest;
use App\Http\Requests\Auth\ResendRegistrationOtpRequest;
use App\Http\Requests\Auth\VerifyRegistrationOtpRequest;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly StoreSettingService $settings,
        private readonly LicenseService $licenseService,
        private readonly RegisterTenantService $registerService,
        private readonly RegistrationOtpService $registrationOtpService,
        private readonly PinAuthService $pinAuth,
        private readonly TenantContext $tenantContext
    ) {}

    public function register(RegisterTenantRequest $request): JsonResponse
    {
        $result = $this->registerService->register($request->validated());

        return $this->buildRegisteredResponse($result, $request, 'Pendaftaran akun & toko berhasil.');
    }

    public function requestRegisterOtp(RegisterTenantRequest $request): JsonResponse
    {
        $data = $this->registrationOtpService->requestOtp($request->validated());

        return response()->json([
            'message' => 'Kode verifikasi OTP telah dikirim ke email Anda.',
            ...$data,
        ], 200);
    }

    public function resendRegisterOtp(ResendRegistrationOtpRequest $request): JsonResponse
    {
        $data = $this->registrationOtpService->resendOtp($request->string('email')->toString());

        return response()->json([
            'message' => 'Kode verifikasi OTP baru telah dikirim ke email Anda.',
            ...$data,
        ], 200);
    }

    public function verifyRegisterOtp(VerifyRegistrationOtpRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->registrationOtpService->verifyOtp(
            emailInput: $validated['email'],
            otp: $validated['otp'],
            deviceName: $validated['device_name'] ?? null
        );

        return $this->buildRegisteredResponse(
            $result,
            $request,
            'Verifikasi email berhasil. Akun & toko Anda siap digunakan.'
        );
    }

    /**
     * @param  array{user: User, token: string, tenant: \App\Models\Tenant}  $result
     */
    private function buildRegisteredResponse(array $result, Request $request, string $message): JsonResponse
    {
        $fingerprint = $this->licenseService->resolveDeviceFingerprint($request);
        $deviceName = $request->string('device_name', 'web-browser')->toString();
        $deviceAuth = $fingerprint
            ? $this->licenseService->authorizeDeviceForLogin(
                user: $result['user'],
                deviceFingerprint: $fingerprint,
                deviceName: $deviceName,
                platform: $request->header('X-Device-Platform', 'web-pwa'),
                appVersion: $request->header('X-App-Version', '1.0.0')
            )
            : ['signed_token' => null, 'payload' => null];

        return response()->json([
            'message' => $message,
            'token' => $result['token'],
            'user' => $this->formatUserPayload($result['user']),
            'license_token' => $deviceAuth['signed_token'],
            'signed_token' => $deviceAuth['signed_token'],
            'license_payload' => $deviceAuth['payload'],
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::with(['roles', 'tenant', 'store', 'branch'])
            ->where('email', $request->string('email'))
            ->first();

        if (!$user || !Hash::check($request->string('password'), $user->password)) {
            return response()->json(['message' => 'Email atau kata sandi salah.'], 401);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'Akun Anda tidak aktif.'], 403);
        }

        if ($user->tenant && $user->tenant->status === 'suspended') {
            return response()->json(['message' => 'Akun toko sedang ditangguhkan.'], 403);
        }

        $fingerprint = $this->licenseService->resolveDeviceFingerprint($request);
        $deviceName = $request->string('device_name', 'web-browser')->toString();

        $deviceAuth = $this->licenseService->authorizeDeviceForLogin(
            user: $user,
            deviceFingerprint: $fingerprint,
            deviceName: $deviceName,
            platform: $request->header('X-Device-Platform', 'web-pwa'),
            appVersion: $request->header('X-App-Version', '1.0.0')
        );

        $user->update(['last_login_at' => now()]);
        $token = $user->createToken($deviceName)->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->formatUserPayload($user),
            'license_token' => $deviceAuth['signed_token'],
            'signed_token' => $deviceAuth['signed_token'],
            'license_payload' => $deviceAuth['payload'],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['roles', 'tenant', 'store', 'branch']);

        return response()->json([
            'user' => $this->formatUserPayload($user),
        ]);
    }

    public function verifyPin(Request $request): JsonResponse
    {
        $validated = $request->validate(['pin' => ['required', 'string', 'min:4', 'max:8']]);
        $user = $request->user();

        if (!$user->pin_hash || !Hash::check($validated['pin'], $user->pin_hash)) {
            return response()->json(['verified' => false, 'message' => 'PIN tidak valid.'], 422);
        }

        return response()->json([
            'verified' => true,
        ]);
    }

    public function branchStaff(Request $request): JsonResponse
    {
        $actor = $request->user()->loadMissing(['tenant', 'store', 'branch']);
        $branchId = $this->tenantContext->branchId() ?? $actor->branch_id;
        $branch = $branchId
            ? Branch::withoutGlobalScopes()->where('tenant_id', $actor->tenant_id)->find($branchId)
            : $actor->branch;

        return response()->json([
            'data' => $this->pinAuth->branchStaffRoster($actor, $branch?->id ?? $actor->branch_id),
            'terminal' => [
                'tenant_code' => $actor->tenant?->code,
                'store_name' => $actor->store?->name ?? $actor->tenant?->name,
                'store_logo_url' => $actor->store?->logo_url,
                'branch_id' => $branch?->id ?? $actor->branch_id,
                'branch_name' => $branch?->name ?? $actor->branch?->name,
            ],
        ]);
    }

    public function pinLogin(PinLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->pinAuth->authenticateByPin(
            tenantCode: $validated['tenant_code'],
            userId: (int) $validated['user_id'],
            pin: $validated['pin'],
            branchId: isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            deviceName: $validated['device_name'] ?? null,
            ipAddress: $request->ip(),
            deviceFingerprint: $this->licenseService->resolveDeviceFingerprint($request),
            platform: $request->header('X-Device-Platform', 'web-pwa'),
            appVersion: $request->header('X-App-Version', '1.0.0')
        );

        return response()->json([
            'token' => $result['token'],
            'user' => $this->formatUserPayload($result['user']),
            'license_token' => $result['signed_token'] ?? null,
            'signed_token' => $result['signed_token'] ?? null,
            'license_payload' => $result['license_payload'] ?? null,
        ]);
    }

    public function changePin(ChangePinRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $this->pinAuth->updateOwnPin(
            actor: $request->user(),
            newPin: $validated['new_pin'],
            currentPassword: $validated['current_password'] ?? null,
            currentPin: $validated['current_pin'] ?? null
        );

        return response()->json([
            'message' => 'PIN berhasil diperbarui.',
            'has_pin' => true,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        $this->audit->log('auth.logout', $request->user());

        return response()->json(['message' => 'Berhasil keluar.']);
    }

    private function formatUserPayload(User $user): array
    {
        $storeConfig = $user->store ? $this->settings->getStructuredSettings($user->store) : null;
        $primaryLicense = $user->tenant_id
            ? $this->licenseService->findPrimaryLicenseForTenant($user->tenant_id)
            : null;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'has_pin' => !empty($user->pin_hash),
            'roles' => $user->roles->pluck('name')->values(),
            'permissions' => $user->effectivePermissions(),
            'tenant' => $user->tenant?->only(['id', 'uuid', 'code', 'name', 'business_type', 'status']),
            'store' => $storeConfig['store'] ?? null,
            'branch' => $user->branch?->only(['id', 'code', 'name', 'is_main']),
            'settings' => $storeConfig['settings'] ?? null,
            'license' => $this->licenseService->formatLicenseSummary($primaryLicense),
            'license_enforced' => (bool) config('a2pos.license.enforce', true),
            'latest_app_version' => $this->licenseService->getLatestAppVersion(),
        ];
    }
}