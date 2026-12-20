<?php

namespace Tests\Feature;

use App\Mail\RegistrationOtpMail;
use App\Models\LicenseActivation;
use App\Models\PaymentMethod;
use App\Models\RegistrationOtp;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'owner_name' => 'Dimas Pratama',
            'email' => 'dimas.pratama@gmail.com',
            'password' => 'Rahasia#2026',
            'password_confirmation' => 'Rahasia#2026',
            'phone' => '081234567890',
            'store_name' => 'Kopi Dimas Nusantara',
            'business_type' => 'cafe_restaurant',
            'address' => 'Jl. Asia Afrika No. 20, Bandung',
        ], $overrides);
    }

    public function test_request_otp_sends_mail_hashes_otp_and_password_and_defers_account_creation(): void
    {
        Mail::fake();

        $res = $this->postJson('/api/v1/auth/register/request-otp', $this->basePayload());

        $res->assertOk()
            ->assertJsonPath('email', 'dimas.pratama@gmail.com')
            ->assertJsonPath('expires_in_seconds', 300)
            ->assertJsonPath('resend_cooldown_seconds', 60);

        $capturedOtp = null;
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$capturedOtp) {
            $capturedOtp = $mail->otpCode;

            return $mail->hasTo('dimas.pratama@gmail.com')
                && $mail->ownerName === 'Dimas Pratama'
                && $mail->storeName === 'Kopi Dimas Nusantara'
                && preg_match('/^[0-9]{6}$/', $mail->otpCode) === 1;
        });

        $this->assertNotNull($capturedOtp);
        // Kode OTP plain text TIDAK BOLEH muncul di respons API
        $this->assertStringNotContainsString($capturedOtp, $res->getContent());

        // Pastikan HTML email merender nama toko & kode OTP
        $rendered = (new RegistrationOtpMail('Dimas Pratama', 'Kopi Dimas Nusantara', $capturedOtp, 5))->render();
        $this->assertStringContainsString('Kopi Dimas Nusantara', $rendered);
        $this->assertStringContainsString($capturedOtp, $rendered);

        // OTP & password tersimpan dalam bentuk hash di registration_otps
        $record = RegistrationOtp::where('email', 'dimas.pratama@gmail.com')->firstOrFail();
        $this->assertNotSame($capturedOtp, $record->otp_hash);
        $this->assertTrue(Hash::check($capturedOtp, $record->otp_hash));
        $this->assertNotSame('Rahasia#2026', $record->payload['password']);
        $this->assertTrue(Hash::check('Rahasia#2026', $record->payload['password']));
        $this->assertNull($record->verified_at);

        // Tenant dan User BELUM boleh dibuat sebelum verifikasi OTP berhasil
        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::withoutGlobalScopes()->count());
    }

    public function test_request_otp_rejects_already_registered_email_and_sends_no_mail(): void
    {
        Mail::fake();

        User::create([
            'name' => 'Akun Lama',
            'email' => 'sudahada@gmail.com',
            'password' => 'Password#123',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/auth/register/request-otp', $this->basePayload([
            'email' => 'sudahada@gmail.com',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        Mail::assertNothingSent();
        $this->assertSame(0, RegistrationOtp::count());
    }

    public function test_wrong_otp_increments_attempts_and_blocks_after_max_attempts(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register/request-otp', $this->basePayload())->assertOk();

        $capturedOtp = '';
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$capturedOtp) {
            $capturedOtp = $mail->otpCode;

            return true;
        });

        $wrongOtp = $capturedOtp === '000000' ? '999999' : '000000';

        // 5 kali salah berturut-turut -> masing-masing 422 dan attempts tersimpan di DB
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/register/verify-otp', [
                'email' => 'dimas.pratama@gmail.com',
                'otp' => $wrongOtp,
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['otp']);

            $this->assertSame($i, RegistrationOtp::where('email', 'dimas.pratama@gmail.com')->value('attempts'));
        }

        // Percobaan ke-6 meskipun OTP benar WAJIB tetap ditolak karena melebihi max_attempts
        $this->postJson('/api/v1/auth/register/verify-otp', [
            'email' => 'dimas.pratama@gmail.com',
            'otp' => $capturedOtp,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['otp']);

        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::withoutGlobalScopes()->count());
    }

    public function test_expired_otp_is_rejected(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register/request-otp', $this->basePayload())->assertOk();

        $capturedOtp = '';
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$capturedOtp) {
            $capturedOtp = $mail->otpCode;

            return true;
        });

        $this->travel(6)->minutes();

        $this->postJson('/api/v1/auth/register/verify-otp', [
            'email' => 'dimas.pratama@gmail.com',
            'otp' => $capturedOtp,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['otp']);

        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::withoutGlobalScopes()->count());
    }

    public function test_resend_otp_enforces_cooldown_and_invalidates_previous_otp(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/register/request-otp', $this->basePayload())->assertOk();

        $sentOtps = [];
        Mail::assertSent(RegistrationOtpMail::class, function (RegistrationOtpMail $mail) use (&$sentOtps) {
            $sentOtps[] = $mail->otpCode;

            return true;
        });
        $firstOtp = $sentOtps[0];

        // Kirim ulang segera sebelum 60 detik -> ditolak 429 + retry_after_seconds
        $cooldownRes = $this->postJson('/api/v1/auth/register/resend-otp', [
            'email' => 'dimas.pratama@gmail.com',
        ])->assertStatus(429);
        $this->assertGreaterThan(0, (int) $cooldownRes->json('retry_after_seconds'));

        // Lewati cooldown 61 detik -> berhasil kirim OTP baru
        $this->travel(61)->seconds();

        // Paksa OTP pertama berbeda dari OTP baru dengan mencatat semua email terkirim
        $this->postJson('/api/v1/auth/register/resend-otp', [
            'email' => 'dimas.pratama@gmail.com',
        ])
            ->assertOk()
            ->assertJsonPath('expires_in_seconds', 300)
            ->assertJsonPath('resend_cooldown_seconds', 60);

        $allSent = Mail::sent(RegistrationOtpMail::class);
        $this->assertCount(2, $allSent);
        $secondOtp = $allSent[1]->otpCode;

        $record = RegistrationOtp::where('email', 'dimas.pratama@gmail.com')->firstOrFail();
        $this->assertSame(1, $record->resend_count);
        $this->assertSame(0, $record->attempts);

        if ($firstOtp !== $secondOtp) {
            $this->postJson('/api/v1/auth/register/verify-otp', [
                'email' => 'dimas.pratama@gmail.com',
                'otp' => $firstOtp,
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['otp']);
        }

        // OTP baru valid dan berhasil membuat akun
        $this->postJson('/api/v1/auth/register/verify-otp', [
            'email' => 'dimas.pratama@gmail.com',
            'otp' => $secondOtp,
        ])->assertCreated();
    }

    public function test_verify_otp_creates_verified_owner_tenant_license_device_binding_and_prevents_reuse(): void
    {
        Mail::fake();
        config(['a2pos.license.enforce' => true]);

        $this->postJson('/api/v1/auth/register/request-otp', $this->basePayload())->assertOk();

        $capturedOtp = Mail::sent(RegistrationOtpMail::class)->first()->otpCode;

        $deviceFp = str_repeat('a', 64);
        $verifyRes = $this->postJson('/api/v1/auth/register/verify-otp', [
            'email' => 'dimas.pratama@gmail.com',
            'otp' => $capturedOtp,
            'device_fingerprint' => $deviceFp,
            'device_name' => 'Chrome Windows Kasir',
        ]);

        $verifyRes->assertCreated()
            ->assertJsonStructure([
                'token',
                'user' => ['id', 'name', 'email', 'roles', 'tenant', 'store', 'branch', 'settings', 'license'],
                'license_token',
            ])
            ->assertJsonPath('user.email', 'dimas.pratama@gmail.com')
            ->assertJsonPath('user.store.name', 'Kopi Dimas Nusantara')
            ->assertJsonPath('user.settings.modules.cafe_restaurant', true)
            ->assertJsonPath('user.license.type', 'trial')
            ->assertJsonPath('user.license.status', 'active');

        $owner = User::withoutGlobalScopes()->where('email', 'dimas.pratama@gmail.com')->firstOrFail();
        $this->assertNotNull($owner->email_verified_at);

        $tenantId = (int) $verifyRes->json('user.tenant.id');
        $this->assertSame(4, PaymentMethod::withoutGlobalScopes()->where('tenant_id', $tenantId)->count());
        $this->assertSame(1, LicenseActivation::where('device_fingerprint', $deviceFp)->where('is_active', true)->count());

        // Token dari verify-otp langsung aktif di /auth/me
        $token = (string) $verifyRes->json('token');
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ])
            ->assertOk()
            ->assertJsonPath('user.email', 'dimas.pratama@gmail.com');

        // Password tidak ter-double-hash: owner dapat login normal dengan kata sandi asli
        $this->postJson('/api/v1/auth/login', [
            'email' => 'dimas.pratama@gmail.com',
            'password' => 'Rahasia#2026',
            'device_fingerprint' => $deviceFp,
            'device_name' => 'Chrome Windows Kasir',
        ])->assertOk();

        // OTP yang sama TIDAK BOLEH bisa dipakai ulang kedua kalinya
        $this->postJson('/api/v1/auth/register/verify-otp', [
            'email' => 'dimas.pratama@gmail.com',
            'otp' => $capturedOtp,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['otp']);

        $this->assertSame(1, Tenant::count());
        $this->assertSame(1, User::withoutGlobalScopes()->count());
    }

    public function test_prune_registration_otps_command_removes_old_records_only(): void
    {
        RegistrationOtp::create([
            'email' => 'lama@gmail.com',
            'otp_hash' => Hash::make('123456'),
            'payload' => ['owner_name' => 'Lama'],
            'expires_at' => now()->subHours(26),
            'resend_available_at' => now()->subHours(26),
        ]);

        RegistrationOtp::create([
            'email' => 'baru@gmail.com',
            'otp_hash' => Hash::make('654321'),
            'payload' => ['owner_name' => 'Baru'],
            'expires_at' => now()->addMinutes(5),
            'resend_available_at' => now()->addMinute(),
        ]);

        $this->artisan('a2pos:prune-registration-otps')->assertExitCode(0);

        $this->assertDatabaseMissing('registration_otps', ['email' => 'lama@gmail.com']);
        $this->assertDatabaseHas('registration_otps', ['email' => 'baru@gmail.com']);
    }
}
