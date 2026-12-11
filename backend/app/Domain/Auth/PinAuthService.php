<?php

namespace App\Domain\Auth;

use App\Domain\Audit\AuditService;
use App\Domain\License\LicenseService;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PinAuthService
{
    public const MAX_FAILED_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES = 5;
    public const ATTEMPT_TTL_MINUTES = 10;

    public function __construct(
        private readonly AuditService $audit,
        private readonly LicenseService $licenseService
    ) {}

    /**
     * Daftar staf aktif untuk terminal kasir (HANYA data non-sensitif).
     * Mencakup seluruh staf cabang aktif serta Owner/Admin milik tenant yang sama.
     */
    public function branchStaffRoster(User $actor, ?int $branchId = null): Collection
    {
        if (!$actor->tenant_id) {
            return collect();
        }

        $targetBranchId = $branchId ?: $actor->branch_id;

        $users = User::with(['roles:id,name'])
            ->where('tenant_id', $actor->tenant_id)
            ->where('is_active', true)
            ->whereHas('roles', fn ($rq) => $rq->whereIn('name', ['admin', 'cashier']))
            ->whereDoesntHave('roles', fn ($rq) => $rq->whereIn('name', ['owner', 'super_admin']))
            ->where(function ($query) use ($targetBranchId) {
                if ($targetBranchId) {
                    $query->where('branch_id', $targetBranchId)
                        ->orWhereHas('roles', fn ($rq) => $rq->where('name', 'admin'));
                }
            })
            ->orderBy('name')
            ->get();

        return $users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'roles' => $u->roles->pluck('name')->values()->all(),
            'branch_id' => $u->branch_id,
            'has_pin' => !empty($u->pin_hash),
        ])->values();
    }

    /**
     * Otentikasi cepat menggunakan kode toko + user_id + PIN (4-6 digit)
     * dengan proteksi brute-force Cache lockout (5x gagal -> kunci 5 menit, HTTP 429).
     */
    public function authenticateByPin(
        string $tenantCode,
        int $userId,
        string $pin,
        ?int $branchId = null,
        ?string $deviceName = null,
        ?string $ipAddress = null,
        ?string $deviceFingerprint = null,
        ?string $platform = null,
        ?string $appVersion = null
    ): array {
        $tenant = Tenant::where('code', trim($tenantCode))->first();

        if (!$tenant) {
            throw ValidationException::withMessages([
                'tenant_code' => ['Kode toko tidak ditemukan.'],
            ]);
        }

        if ($tenant->status === 'suspended') {
            throw ValidationException::withMessages([
                'tenant_code' => ['Akun toko sedang ditangguhkan.'],
            ]);
        }

        $lockKey = $this->lockCacheKey($tenant->id, $userId);
        $attemptsKey = $this->attemptsCacheKey($tenant->id, $userId);

        $lockedUntilTs = Cache::get($lockKey);
        if (is_numeric($lockedUntilTs) && (int) $lockedUntilTs > now()->timestamp) {
            $remainingSeconds = max(1, (int) $lockedUntilTs - now()->timestamp);
            $remainingMinutes = (int) ceil($remainingSeconds / 60);

            throw new HttpResponseException(response()->json([
                'code' => 'PIN_LOCKED',
                'message' => "Terlalu banyak percobaan PIN salah. Coba lagi dalam {$remainingMinutes} menit.",
                'retry_after_seconds' => $remainingSeconds,
            ], 429));
        }

        $user = User::with(['roles', 'tenant', 'store', 'branch'])
            ->where('id', $userId)
            ->where('tenant_id', $tenant->id)
            ->first();

        if (!$user) {
            throw ValidationException::withMessages([
                'user_id' => ['Akun staf tidak ditemukan pada toko ini.'],
            ]);
        }

        if (!$user->is_active) {
            throw ValidationException::withMessages([
                'user_id' => ['Akun staf ini tidak aktif.'],
            ]);
        }

        // Validasi role keras: HANYA role admin & cashier yang boleh Quick PIN Login (owner/super_admin wajib Email & Sandi)
        $hasAllowedRole = $user->hasAnyRole(['admin', 'cashier']);
        $hasBlockedRole = $user->hasAnyRole(['owner', 'super_admin']);

        if (!$hasAllowedRole || $hasBlockedRole) {
            AuditLog::create([
                'tenant_id' => $tenant->id,
                'actor_id' => $user->id,
                'action' => 'auth.pin_login_rejected_role',
                'auditable_type' => $user->getMorphClass(),
                'auditable_id' => $user->id,
                'new_values' => [
                    'roles' => $user->roles->pluck('name')->values()->all(),
                ],
                'ip_address' => $ipAddress,
                'user_agent' => substr((string) request()?->userAgent(), 0, 500),
            ]);

            throw new HttpResponseException(response()->json([
                'code' => 'PIN_LOGIN_ROLE_FORBIDDEN',
                'message' => 'Login PIN hanya diperbolehkan untuk role Admin dan Kasir. Pemilik toko silakan masuk melalui Email & Kata Sandi.',
            ], 403));
        }

        // Otorisasi perangkat: perangkat asing dilarang login via PIN (403 DEVICE_NOT_AUTHORIZED)
        $deviceAuth = $this->licenseService->authorizeDeviceForLogin(
            user: $user,
            deviceFingerprint: $deviceFingerprint,
            deviceName: $deviceName,
            platform: $platform,
            appVersion: $appVersion
        );

        if (empty($user->pin_hash)) {
            throw ValidationException::withMessages([
                'pin' => ['PIN untuk staf ini belum diatur. Hubungi Owner atau Admin toko.'],
            ]);
        }

        if (!Hash::check($pin, $user->pin_hash)) {
            $attempts = (int) Cache::get($attemptsKey, 0) + 1;
            $lockedNow = false;

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $lockedUntil = now()->addMinutes(self::LOCKOUT_MINUTES);
                Cache::put($lockKey, $lockedUntil->timestamp, $lockedUntil);
                Cache::forget($attemptsKey);
                $lockedNow = true;
            } else {
                Cache::put($attemptsKey, $attempts, now()->addMinutes(self::ATTEMPT_TTL_MINUTES));
            }

            AuditLog::create([
                'tenant_id' => $tenant->id,
                'actor_id' => $user->id,
                'action' => 'auth.pin_login_failed',
                'auditable_type' => $user->getMorphClass(),
                'auditable_id' => $user->id,
                'new_values' => [
                    'attempts' => $attempts,
                    'locked' => $lockedNow,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => substr((string) request()?->userAgent(), 0, 500),
            ]);

            $remainingTries = max(0, self::MAX_FAILED_ATTEMPTS - $attempts);
            $msg = $lockedNow
                ? 'PIN salah. Akun PIN dikunci sementara selama ' . self::LOCKOUT_MINUTES . ' menit.'
                : "PIN salah. Sisa {$remainingTries} kali percobaan.";

            throw ValidationException::withMessages([
                'pin' => [$msg],
            ]);
        }

        // PIN valid: bersihkan counter & lock
        Cache::forget($attemptsKey);
        Cache::forget($lockKey);

        // Jika branch_id terminal dikirim dan valid di tenant ini, gunakan konteks cabang tersebut untuk audit
        $resolvedBranchId = $user->branch_id;
        if ($branchId && Branch::withoutGlobalScopes()->where('id', $branchId)->where('tenant_id', $tenant->id)->exists()) {
            $resolvedBranchId = $branchId;
        }

        $user->update(['last_login_at' => now()]);
        $tokenName = $deviceName ? substr(trim($deviceName), 0, 100) : 'pos-pin-terminal';
        $token = $user->createToken($tokenName)->plainTextToken;

        AuditLog::create([
            'tenant_id' => $tenant->id,
            'actor_id' => $user->id,
            'action' => 'auth.pin_login_success',
            'auditable_type' => $user->getMorphClass(),
            'auditable_id' => $user->id,
            'new_values' => [
                'branch_id' => $resolvedBranchId,
                'device_name' => $tokenName,
            ],
            'ip_address' => $ipAddress,
            'user_agent' => substr((string) request()?->userAgent(), 0, 500),
        ]);

        return [
            'token' => $token,
            'user' => $user->fresh(['roles', 'tenant', 'store', 'branch']),
            'signed_token' => $deviceAuth['signed_token'],
            'license_payload' => $deviceAuth['payload'],
        ];
    }

    /**
     * Perbarui PIN pribadi milik user yang sedang login.
     */
    public function updateOwnPin(
        User $actor,
        string $newPin,
        ?string $currentPassword = null,
        ?string $currentPin = null
    ): void {
        $verified = false;

        if ($currentPassword !== null && $currentPassword !== '') {
            if (!Hash::check($currentPassword, $actor->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Kata sandi saat ini tidak sesuai.'],
                ]);
            }
            $verified = true;
        } elseif ($currentPin !== null && $currentPin !== '') {
            if (empty($actor->pin_hash) || !Hash::check($currentPin, $actor->pin_hash)) {
                throw ValidationException::withMessages([
                    'current_pin' => ['PIN saat ini tidak sesuai.'],
                ]);
            }
            $verified = true;
        }

        if (!$verified) {
            throw ValidationException::withMessages([
                'current_password' => ['Masukkan kata sandi atau PIN saat ini untuk mengubah PIN.'],
            ]);
        }

        $actor->update(['pin_hash' => Hash::make($newPin)]);

        $this->audit->log('auth.pin_updated', $actor, null, ['has_pin' => true]);
    }

    private function lockCacheKey(int $tenantId, int $userId): string
    {
        return "a2pos_pin_lock:{$tenantId}:{$userId}";
    }

    private function attemptsCacheKey(int $tenantId, int $userId): string
    {
        return "a2pos_pin_attempts:{$tenantId}:{$userId}";
    }
}
