<?php

namespace App\Domain\Auth;

use App\Domain\Tenant\RegisterTenantService;
use App\Mail\RegistrationOtpMail;
use App\Models\RegistrationOtp;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegistrationOtpService
{
    public const OTP_TTL_SECONDS = 300;
    public const OTP_TTL_MINUTES = 5;
    public const RESEND_COOLDOWN_SECONDS = 60;
    public const MAX_ATTEMPTS = 5;
    public const MAX_RESENDS_PER_HOUR = 5;

    public function __construct(
        private readonly RegisterTenantService $registerTenantService
    ) {}

    /**
     * Memvalidasi & menyimpan sesi registrasi sementara dengan password ter-hash,
     * membuat kode OTP 6 digit ter-hash, lalu mengirimkannya via email SMTP.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function requestOtp(array $validated): array
    {
        $email = strtolower(trim((string) $validated['email']));
        $this->assertEmailAvailable($email);

        $existing = RegistrationOtp::where('email', $email)
            ->whereNull('verified_at')
            ->latest('id')
            ->first();

        if ($existing && $existing->resend_available_at->isFuture()) {
            $retryAfter = max(1, (int) ceil(now()->diffInSeconds($existing->resend_available_at, false)));
            $this->throwTooManyRequests(
                "Tunggu {$retryAfter} detik sebelum meminta kode OTP baru.",
                $retryAfter,
                'OTP_COOLDOWN'
            );
        }

        if ($existing && $existing->created_at?->gt(now()->subHour()) && $existing->resend_count >= self::MAX_RESENDS_PER_HOUR) {
            $retryAfter = max(60, (int) ceil(now()->diffInSeconds($existing->created_at->copy()->addHour(), false)));
            $this->throwTooManyRequests(
                'Batas maksimal permintaan OTP untuk email ini tercapai. Silakan coba lagi nanti.',
                $retryAfter,
                'OTP_RESEND_LIMIT'
            );
        }

        $otpCode = $this->generateOtpCode();
        $now = now();

        $safePayload = [
            'owner_name' => trim((string) $validated['owner_name']),
            'email' => $email,
            'password' => Hash::make((string) $validated['password']),
            'phone' => isset($validated['phone']) && trim((string) $validated['phone']) !== ''
                ? trim((string) $validated['phone'])
                : null,
            'store_name' => trim((string) $validated['store_name']),
            'business_type' => (string) $validated['business_type'],
            'address' => isset($validated['address']) && trim((string) $validated['address']) !== ''
                ? trim((string) $validated['address'])
                : null,
            'device_name' => isset($validated['device_name']) && trim((string) $validated['device_name']) !== ''
                ? substr(trim((string) $validated['device_name']), 0, 120)
                : null,
        ];

        $previousSnapshot = $existing?->only([
            'otp_hash', 'payload', 'attempts', 'max_attempts',
            'expires_at', 'resend_available_at', 'resend_count',
        ]);

        $record = DB::transaction(function () use ($email, $existing, $otpCode, $safePayload, $now) {
            if ($existing) {
                $sameHour = $existing->created_at?->gt($now->copy()->subHour()) ?? false;
                $existing->update([
                    'otp_hash' => Hash::make($otpCode),
                    'payload' => $safePayload,
                    'attempts' => 0,
                    'max_attempts' => self::MAX_ATTEMPTS,
                    'expires_at' => $now->copy()->addSeconds(self::OTP_TTL_SECONDS),
                    'resend_available_at' => $now->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS),
                    'resend_count' => $sameHour ? ($existing->resend_count + 1) : 0,
                ]);

                // Bersihkan duplikat unverified lama untuk email ini jika ada
                RegistrationOtp::where('email', $email)
                    ->whereNull('verified_at')
                    ->where('id', '!=', $existing->id)
                    ->delete();

                return $existing->fresh();
            }

            return RegistrationOtp::create([
                'email' => $email,
                'otp_hash' => Hash::make($otpCode),
                'payload' => $safePayload,
                'attempts' => 0,
                'max_attempts' => self::MAX_ATTEMPTS,
                'expires_at' => $now->copy()->addSeconds(self::OTP_TTL_SECONDS),
                'resend_available_at' => $now->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS),
                'resend_count' => 0,
            ]);
        });

        try {
            Mail::to($email)->send(new RegistrationOtpMail(
                ownerName: $safePayload['owner_name'],
                storeName: $safePayload['store_name'],
                otpCode: $otpCode,
                expiresInMinutes: self::OTP_TTL_MINUTES
            ));
        } catch (Throwable $e) {
            // Kembalikan state agar user tidak terjebak cooldown jika SMTP gagal
            if ($existing && $previousSnapshot) {
                $record->update($previousSnapshot);
            } else {
                $record->delete();
            }

            Log::error('Gagal mengirim email OTP registrasi.', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            throw new HttpResponseException(response()->json([
                'code' => 'MAIL_DELIVERY_FAILED',
                'message' => 'Gagal mengirim email kode verifikasi. Periksa konfigurasi email atau coba beberapa saat lagi.',
            ], 503));
        }

        return [
            'email' => $email,
            'masked_email' => $this->maskEmail($email),
            'expires_in_seconds' => self::OTP_TTL_SECONDS,
            'resend_cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
        ];
    }

    /**
     * Mengirim ulang kode OTP baru untuk sesi registrasi yang masih tertunda.
     *
     * @return array<string, mixed>
     */
    public function resendOtp(string $emailInput): array
    {
        $email = strtolower(trim($emailInput));
        $this->assertEmailAvailable($email);

        $record = RegistrationOtp::where('email', $email)
            ->whereNull('verified_at')
            ->latest('id')
            ->first();

        if (!$record) {
            throw ValidationException::withMessages([
                'email' => ['Sesi pendaftaran tidak ditemukan atau sudah kedaluwarsa. Silakan daftar ulang.'],
            ]);
        }

        if ($record->resend_available_at->isFuture()) {
            $retryAfter = max(1, (int) ceil(now()->diffInSeconds($record->resend_available_at, false)));
            $this->throwTooManyRequests(
                "Tunggu {$retryAfter} detik sebelum mengirim ulang kode OTP.",
                $retryAfter,
                'OTP_COOLDOWN'
            );
        }

        if ($record->resend_count >= self::MAX_RESENDS_PER_HOUR) {
            $retryAfter = $record->created_at
                ? max(60, (int) ceil(now()->diffInSeconds($record->created_at->copy()->addHour(), false)))
                : 3600;
            $this->throwTooManyRequests(
                'Batas maksimal kirim ulang kode OTP tercapai. Silakan coba lagi nanti.',
                $retryAfter,
                'OTP_RESEND_LIMIT'
            );
        }

        $otpCode = $this->generateOtpCode();
        $now = now();
        $previousSnapshot = $record->only([
            'otp_hash', 'attempts', 'expires_at', 'resend_available_at', 'resend_count',
        ]);

        $record->update([
            'otp_hash' => Hash::make($otpCode),
            'attempts' => 0,
            'expires_at' => $now->copy()->addSeconds(self::OTP_TTL_SECONDS),
            'resend_available_at' => $now->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS),
            'resend_count' => $record->resend_count + 1,
        ]);

        $payload = is_array($record->payload) ? $record->payload : [];
        $ownerName = (string) ($payload['owner_name'] ?? 'Pemilik Toko');
        $storeName = (string) ($payload['store_name'] ?? 'Toko Anda');

        try {
            Mail::to($email)->send(new RegistrationOtpMail(
                ownerName: $ownerName,
                storeName: $storeName,
                otpCode: $otpCode,
                expiresInMinutes: self::OTP_TTL_MINUTES
            ));
        } catch (Throwable $e) {
            $record->update($previousSnapshot);

            Log::error('Gagal mengirim ulang email OTP registrasi.', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            throw new HttpResponseException(response()->json([
                'code' => 'MAIL_DELIVERY_FAILED',
                'message' => 'Gagal mengirim ulang email kode verifikasi. Silakan coba beberapa saat lagi.',
            ], 503));
        }

        return [
            'email' => $email,
            'masked_email' => $this->maskEmail($email),
            'expires_in_seconds' => self::OTP_TTL_SECONDS,
            'resend_cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
        ];
    }

    /**
     * Memverifikasi kode OTP 6 digit secara atomik (dengan lockForUpdate),
     * lalu membuat tenant, toko, cabang utama, user owner (email_verified_at terisi),
     * lisensi trial, dan token autentikasi.
     *
     * @return array{user: User, token: string, tenant: Tenant}
     */
    public function verifyOtp(string $emailInput, string $otp, ?string $deviceName = null): array
    {
        $email = strtolower(trim($emailInput));
        $cleanOtp = trim($otp);

        $outcome = DB::transaction(function () use ($email, $cleanOtp, $deviceName) {
            /** @var RegistrationOtp|null $record */
            $record = RegistrationOtp::where('email', $email)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$record) {
                return [
                    'ok' => false,
                    'field' => 'otp',
                    'message' => 'Kode OTP tidak valid atau sudah digunakan. Silakan minta kode verifikasi baru.',
                ];
            }

            if ($record->expires_at->isPast()) {
                return [
                    'ok' => false,
                    'field' => 'otp',
                    'message' => 'Kode OTP telah kedaluwarsa. Silakan kirim ulang kode baru.',
                ];
            }

            if ($record->attempts >= $record->max_attempts) {
                return [
                    'ok' => false,
                    'field' => 'otp',
                    'message' => 'Batas percobaan kode OTP telah habis. Silakan klik Kirim Ulang Kode OTP untuk mendapatkan kode baru.',
                ];
            }

            if (!Hash::check($cleanOtp, $record->otp_hash)) {
                $nextAttempts = $record->attempts + 1;
                $record->update(['attempts' => $nextAttempts]);
                $remaining = max(0, $record->max_attempts - $nextAttempts);

                $msg = $remaining > 0
                    ? "Kode OTP tidak sesuai. Sisa percobaan: {$remaining} kali."
                    : 'Kode OTP tidak sesuai dan batas percobaan telah habis. Silakan kirim ulang kode OTP baru.';

                return [
                    'ok' => false,
                    'field' => 'otp',
                    'message' => $msg,
                    'remaining_attempts' => $remaining,
                ];
            }

            // Cek ulang ketersediaan email di dalam transaksi terkunci untuk mencegah race condition
            if (
                User::withoutGlobalScopes()->where('email', $email)->exists()
                || Tenant::where('owner_email', $email)->exists()
            ) {
                $record->update(['verified_at' => now()]);

                return [
                    'ok' => false,
                    'field' => 'email',
                    'message' => 'Alamat email ini sudah terdaftar. Silakan masuk melalui halaman Login.',
                ];
            }

            $payload = is_array($record->payload) ? $record->payload : [];
            if ($deviceName !== null && trim($deviceName) !== '') {
                $payload['device_name'] = substr(trim($deviceName), 0, 120);
            }
            $payload['email'] = $email;
            $payload['email_verified_at'] = now();

            $registration = $this->registerTenantService->register($payload);

            // Tandai OTP sudah terpakai (sekali pakai) dan bersihkan pending lain untuk email ini
            $record->update(['verified_at' => now()]);
            RegistrationOtp::where('email', $email)
                ->whereNull('verified_at')
                ->delete();

            return [
                'ok' => true,
                'registration' => $registration,
            ];
        });

        if (!$outcome['ok']) {
            throw ValidationException::withMessages([
                $outcome['field'] => [$outcome['message']],
            ]);
        }

        return $outcome['registration'];
    }

    private function assertEmailAvailable(string $email): void
    {
        if (
            User::withoutGlobalScopes()->where('email', $email)->exists()
            || Tenant::where('owner_email', $email)->exists()
        ) {
            throw ValidationException::withMessages([
                'email' => ['Alamat email ini sudah terdaftar. Silakan gunakan email lain atau masuk ke akun Anda.'],
            ]);
        }
    }

    private function generateOtpCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return $email;
        }
        [$local, $domain] = $parts;
        $len = strlen($local);
        if ($len <= 2) {
            return substr($local, 0, 1) . '***@' . $domain;
        }

        return substr($local, 0, 2) . str_repeat('*', min(4, max(2, $len - 2))) . '@' . $domain;
    }

    private function throwTooManyRequests(string $message, int $retryAfterSeconds, string $code): never
    {
        throw new HttpResponseException(response()->json([
            'code' => $code,
            'message' => $message,
            'retry_after_seconds' => $retryAfterSeconds,
        ], 429));
    }
}
