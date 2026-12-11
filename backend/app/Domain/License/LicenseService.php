<?php

namespace App\Domain\License;

use App\Domain\Audit\AuditService;
use App\Models\ApplicationVersion;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\LicenseLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LicenseService
{
    public function __construct(
        private readonly Ed25519Signer $signer,
        private readonly LicenseKeyGenerator $keyGenerator,
        private readonly AuditService $audit
    ) {}

    public function generate(Tenant $tenant, Plan $plan, array $options, User $superAdmin): License
    {
        return DB::transaction(function () use ($tenant, $plan, $options, $superAdmin) {
            $now = now();
            $isLifetime = $plan->code === 'lifetime' || $plan->duration_days === null;

            $expiresAt = null;
            if (!empty($options['expires_at'])) {
                $expiresAt = Carbon::parse($options['expires_at'])->endOfDay();
            } elseif (!$isLifetime) {
                $durationDays = (int) ($options['duration_days'] ?? $plan->duration_days ?? 30);
                $expiresAt = $now->copy()->addDays(max(1, $durationDays));
            }

            $subscription = Subscription::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'starts_at' => $now,
                'ends_at' => $expiresAt,
                'amount_paid' => (float) ($options['amount_paid'] ?? $plan->price),
                'payment_reference' => $options['payment_reference'] ?? null,
                'notes' => $options['notes'] ?? null,
            ]);

            $licenseType = in_array($plan->code, ['trial', 'personal', 'business', 'enterprise', 'lifetime'], true)
                ? $plan->code
                : ($isLifetime ? 'lifetime' : 'business');

            $initialStatus = ($options['auto_activate'] ?? false) ? 'active' : 'inactive';

            $license = License::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'subscription_id' => $subscription->id,
                'license_key' => $this->keyGenerator->generate(),
                'type' => $licenseType,
                'status' => $initialStatus,
                'max_devices' => (int) ($options['max_devices'] ?? $plan->max_devices),
                'offline_grace_days' => (int) ($options['offline_grace_days'] ?? $plan->offline_grace_days ?? config('a2pos.license.offline_grace_days', 7)),
                'issued_at' => $now,
                'activated_at' => $initialStatus === 'active' ? $now : null,
                'expires_at' => $expiresAt,
                'notes' => $options['notes'] ?? null,
            ]);

            if ($initialStatus === 'active' && $tenant->status !== 'active') {
                $tenant->update(['status' => 'active']);
            }

            $this->logEvent($license, 'generated', $superAdmin->id, null, [
                'plan_code' => $plan->code,
                'max_devices' => $license->max_devices,
                'expires_at' => $license->expires_at?->toIso8601String(),
            ]);

            $this->audit->log('license.generated', $license, null, [
                'tenant_id' => $tenant->id,
                'license_key' => $license->license_key,
                'plan_code' => $plan->code,
            ]);

            return $license->fresh(['tenant:id,code,name,status', 'plan', 'activations']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function activate(string $licenseKey, string $deviceFingerprint, array $deviceMeta, User $actor): array
    {
        $normalizedKey = strtoupper(trim($licenseKey));
        $fingerprint = substr(trim($deviceFingerprint), 0, 128);

        if ($fingerprint === '') {
            throw ValidationException::withMessages([
                'device_fingerprint' => ['Sidik jari perangkat wajib dikirimkan.'],
            ]);
        }

        /** @var License|null $license */
        $license = License::withoutGlobalScopes()
            ->with(['plan', 'tenant'])
            ->whereRaw('UPPER(license_key) = ?', [$normalizedKey])
            ->first();

        if (!$license || (int) $license->tenant_id !== (int) $actor->tenant_id) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'LICENSE_NOT_FOUND',
                'message' => 'License key tidak valid atau tidak terdaftar untuk toko Anda.',
            ];
        }

        if (in_array($license->status, ['suspended', 'revoked'], true)) {
            $this->logEvent($license, 'validation_failed', $actor->id, $fingerprint, [
                'reason' => 'LICENSE_' . strtoupper($license->status),
            ]);

            return [
                'ok' => false,
                'http_status' => 403,
                'code' => 'LICENSE_' . strtoupper($license->status),
                'message' => $license->status === 'suspended'
                    ? 'Lisensi ini sedang ditangguhkan oleh administrator platform.'
                    : 'Lisensi ini telah dicabut dan tidak dapat digunakan.',
                'allow_backup' => true,
            ];
        }

        if ($license->isExpired()) {
            if ($license->status !== 'expired') {
                $license->update(['status' => 'expired']);
                $this->logEvent($license, 'expired', $actor->id, $fingerprint);
            }

            return [
                'ok' => false,
                'http_status' => 402,
                'code' => 'LICENSE_EXPIRED',
                'message' => 'Masa berlaku license key ini sudah berakhir. Silakan perpanjang lisensi.',
                'allow_backup' => true,
            ];
        }

        return DB::transaction(function () use ($license, $fingerprint, $deviceMeta, $actor) {
            /** @var License $lockedLicense */
            $lockedLicense = License::withoutGlobalScopes()
                ->with(['plan', 'tenant'])
                ->whereKey($license->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existingActivation = LicenseActivation::withoutGlobalScopes()
                ->where('license_id', $lockedLicense->id)
                ->where('device_fingerprint', $fingerprint)
                ->first();

            $now = now();
            $ip = request()?->ip();

            if ($existingActivation && $existingActivation->is_active) {
                $existingActivation->update([
                    'device_name' => $deviceMeta['device_name'] ?? $existingActivation->device_name,
                    'platform' => $deviceMeta['platform'] ?? $existingActivation->platform,
                    'app_version' => $deviceMeta['app_version'] ?? $existingActivation->app_version,
                    'ip_address' => $ip,
                    'last_validated_at' => $now,
                ]);
                $activation = $existingActivation;
            } else {
                $activeCount = LicenseActivation::withoutGlobalScopes()
                    ->where('license_id', $lockedLicense->id)
                    ->where('is_active', true)
                    ->count();

                if ($activeCount >= $lockedLicense->max_devices) {
                    $this->logEvent($lockedLicense, 'validation_failed', $actor->id, $fingerprint, [
                        'reason' => 'DEVICE_LIMIT_REACHED',
                        'active_devices' => $activeCount,
                        'max_devices' => $lockedLicense->max_devices,
                    ]);

                    return [
                        'ok' => false,
                        'http_status' => 403,
                        'code' => 'DEVICE_LIMIT_REACHED',
                        'message' => "Batas perangkat tercapai ({$activeCount}/{$lockedLicense->max_devices}). Reset perangkat lama melalui Super Admin untuk mengaktivasi perangkat ini.",
                        'active_devices' => $activeCount,
                        'max_devices' => $lockedLicense->max_devices,
                    ];
                }

                if ($existingActivation) {
                    $existingActivation->update([
                        'device_name' => $deviceMeta['device_name'] ?? $existingActivation->device_name,
                        'platform' => $deviceMeta['platform'] ?? $existingActivation->platform,
                        'app_version' => $deviceMeta['app_version'] ?? $existingActivation->app_version,
                        'ip_address' => $ip,
                        'is_active' => true,
                        'activated_at' => $now,
                        'last_validated_at' => $now,
                        'deactivated_at' => null,
                    ]);
                    $activation = $existingActivation;
                } else {
                    $activation = LicenseActivation::withoutGlobalScopes()->create([
                        'license_id' => $lockedLicense->id,
                        'tenant_id' => $lockedLicense->tenant_id,
                        'device_fingerprint' => $fingerprint,
                        'device_name' => $deviceMeta['device_name'] ?? null,
                        'platform' => $deviceMeta['platform'] ?? 'web-pwa',
                        'app_version' => $deviceMeta['app_version'] ?? '1.0.0',
                        'ip_address' => $ip,
                        'is_active' => true,
                        'activated_at' => $now,
                        'last_validated_at' => $now,
                    ]);
                }
            }

            $lockedLicense->update([
                'status' => 'active',
                'activated_at' => $lockedLicense->activated_at ?? $now,
                'last_validated_at' => $now,
            ]);

            if ($lockedLicense->tenant && $lockedLicense->tenant->status !== 'active') {
                $lockedLicense->tenant->update(['status' => 'active']);
            }

            $payload = $this->buildTokenPayload($lockedLicense->fresh(['plan', 'tenant']), $fingerprint);
            $signedToken = $this->signer->signPayload($payload);

            $this->logEvent($lockedLicense, 'activated', $actor->id, $fingerprint, [
                'device_name' => $activation->device_name,
                'platform' => $activation->platform,
            ]);

            $this->audit->log('license.activated', $lockedLicense, null, [
                'license_key' => $lockedLicense->license_key,
                'device_fingerprint' => $fingerprint,
            ]);

            return [
                'ok' => true,
                'http_status' => 200,
                'license' => $this->formatLicenseSummary($lockedLicense->fresh(['plan', 'activations'])),
                'activation' => $activation->fresh(),
                'signed_token' => $signedToken,
                'payload' => $payload,
                'latest_version' => $this->getLatestAppVersion(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function validate(string $deviceFingerprint, array $deviceMeta, User $actor): array
    {
        $fingerprint = substr(trim($deviceFingerprint), 0, 128);
        $latestVersion = $this->getLatestAppVersion();

        $license = $this->findPrimaryLicenseForTenant($actor->tenant_id);
        if (!$license) {
            return [
                'valid' => false,
                'reason_code' => 'UNLICENSED',
                'status' => 'unlicensed',
                'message' => 'Toko belum memiliki lisensi aktif.',
                'allow_backup' => true,
                'license' => null,
                'latest_version' => $latestVersion,
            ];
        }

        if ($license->status === 'active' && $license->isExpired()) {
            $license->update(['status' => 'expired']);
            if ($license->tenant && $license->tenant->status === 'active') {
                $license->tenant->update(['status' => 'expired']);
            }
            $this->logEvent($license, 'expired', $actor->id, $fingerprint);
        }

        if ($license->status !== 'active') {
            $reasonCode = 'LICENSE_' . strtoupper($license->status);
            $this->logEvent($license, 'validation_failed', $actor->id, $fingerprint, ['reason' => $reasonCode]);

            return [
                'valid' => false,
                'reason_code' => $reasonCode,
                'status' => $license->status,
                'message' => match ($license->status) {
                    'expired' => 'Masa berlaku lisensi telah berakhir. Anda tetap dapat melihat data dan mengunduh backup.',
                    'suspended' => 'Lisensi toko sedang ditangguhkan.',
                    'revoked' => 'Lisensi toko telah dicabut.',
                    default => 'Lisensi belum diaktivasi pada perangkat ini.',
                },
                'allow_backup' => true,
                'license' => $this->formatLicenseSummary($license),
                'latest_version' => $latestVersion,
            ];
        }

        $activation = LicenseActivation::withoutGlobalScopes()
            ->where('license_id', $license->id)
            ->where('device_fingerprint', $fingerprint)
            ->where('is_active', true)
            ->first();

        if (!$activation) {
            $this->logEvent($license, 'validation_failed', $actor->id, $fingerprint, ['reason' => 'DEVICE_NOT_BOUND']);

            return [
                'valid' => false,
                'reason_code' => 'DEVICE_NOT_BOUND',
                'status' => 'device_not_bound',
                'message' => 'Perangkat ini belum terikat pada lisensi toko. Aktivasi ulang dengan license key Anda.',
                'allow_backup' => true,
                'license' => $this->formatLicenseSummary($license),
                'latest_version' => $latestVersion,
            ];
        }

        $now = now();
        $activation->update([
            'device_name' => $deviceMeta['device_name'] ?? $activation->device_name,
            'platform' => $deviceMeta['platform'] ?? $activation->platform,
            'app_version' => $deviceMeta['app_version'] ?? $activation->app_version,
            'ip_address' => request()?->ip(),
            'last_validated_at' => $now,
        ]);
        $license->update(['last_validated_at' => $now]);

        $payload = $this->buildTokenPayload($license->fresh(['plan', 'tenant']), $fingerprint);
        $signedToken = $this->signer->signPayload($payload);

        $this->logEvent($license, 'validated', $actor->id, $fingerprint);

        return [
            'valid' => true,
            'status' => 'active',
            'license' => $this->formatLicenseSummary($license->fresh(['plan', 'activations'])),
            'activation' => $activation->fresh(),
            'signed_token' => $signedToken,
            'payload' => $payload,
            'latest_version' => $latestVersion,
        ];
    }

    public function renew(
        License $license,
        ?int $extendDays,
        ?string $expiresAt,
        ?int $planId,
        User $superAdmin,
        ?float $amountPaid = null,
        ?string $notes = null
    ): License {
        return DB::transaction(function () use ($license, $extendDays, $expiresAt, $planId, $superAdmin, $amountPaid, $notes) {
            /** @var License $locked */
            $locked = License::withoutGlobalScopes()->with(['plan', 'tenant'])->whereKey($license->id)->lockForUpdate()->firstOrFail();
            $old = $locked->only(['plan_id', 'status', 'expires_at', 'type', 'max_devices']);

            $plan = $planId ? Plan::findOrFail($planId) : $locked->plan;
            $isLifetime = $plan->code === 'lifetime' || $plan->duration_days === null;

            $base = ($locked->expires_at && $locked->expires_at->isFuture())
                ? $locked->expires_at->copy()
                : now();

            if ($isLifetime && empty($expiresAt)) {
                $newExpiresAt = null;
            } elseif (!empty($expiresAt)) {
                $newExpiresAt = Carbon::parse($expiresAt)->endOfDay();
            } elseif ($extendDays !== null) {
                $newExpiresAt = $base->addDays(max(1, $extendDays));
            } elseif ($plan->duration_days !== null) {
                $newExpiresAt = $base->addDays(max(1, (int) $plan->duration_days));
            } else {
                $newExpiresAt = $base->addDays(30);
            }

            $subscription = Subscription::withoutGlobalScopes()->create([
                'tenant_id' => $locked->tenant_id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'starts_at' => now(),
                'ends_at' => $newExpiresAt,
                'amount_paid' => $amountPaid ?? (float) $plan->price,
                'notes' => $notes ?? 'Perpanjangan lisensi',
            ]);

            $licenseType = in_array($plan->code, ['trial', 'personal', 'business', 'enterprise', 'lifetime'], true)
                ? $plan->code
                : ($isLifetime ? 'lifetime' : $locked->type);

            $locked->update([
                'plan_id' => $plan->id,
                'subscription_id' => $subscription->id,
                'type' => $licenseType,
                'status' => 'active',
                'max_devices' => $planId ? $plan->max_devices : $locked->max_devices,
                'offline_grace_days' => $planId ? $plan->offline_grace_days : $locked->offline_grace_days,
                'expires_at' => $newExpiresAt,
                'notes' => $notes ?? $locked->notes,
            ]);

            if ($locked->tenant && $locked->tenant->status !== 'active') {
                $locked->tenant->update(['status' => 'active']);
            }

            $this->logEvent($locked, 'renewed', $superAdmin->id, null, [
                'old_plan_id' => $old['plan_id'],
                'new_plan_id' => $plan->id,
                'old_expires_at' => $old['expires_at'],
                'new_expires_at' => $newExpiresAt?->toIso8601String(),
                'plan_code' => $plan->code,
                'max_devices' => $locked->max_devices,
            ]);

            $this->audit->log('license.renewed', $locked, $old, [
                'plan_id' => $plan->id,
                'type' => $licenseType,
                'max_devices' => $locked->max_devices,
                'expires_at' => $newExpiresAt?->toIso8601String(),
                'status' => 'active',
            ]);

            return $locked->fresh(['tenant:id,code,name,status', 'plan', 'activations']);
        });
    }

    public function updateStatus(License $license, string $status, ?string $reason, User $superAdmin): License
    {
        return DB::transaction(function () use ($license, $status, $reason, $superAdmin) {
            /** @var License $locked */
            $locked = License::withoutGlobalScopes()->with('tenant')->whereKey($license->id)->lockForUpdate()->firstOrFail();
            $oldStatus = $locked->status;

            $locked->update([
                'status' => $status,
                'notes' => $reason !== null && trim($reason) !== '' ? trim($reason) : $locked->notes,
            ]);

            if ($locked->tenant) {
                if ($status === 'active' && $locked->tenant->status !== 'active') {
                    $locked->tenant->update(['status' => 'active']);
                }
            }

            $event = match ($status) {
                'active' => 'reactivated',
                'suspended' => 'suspended',
                'revoked' => 'revoked',
                default => $status,
            };

            $this->logEvent($locked, $event, $superAdmin->id, null, [
                'old_status' => $oldStatus,
                'new_status' => $status,
                'reason' => $reason,
            ]);

            $this->audit->log("license.{$event}", $locked, ['status' => $oldStatus], [
                'status' => $status,
                'reason' => $reason,
            ]);

            return $locked->fresh(['tenant:id,code,name,status', 'plan', 'activations']);
        });
    }

    public function resetDevices(License $license, ?int $activationId, User $superAdmin): int
    {
        return DB::transaction(function () use ($license, $activationId, $superAdmin) {
            $query = LicenseActivation::withoutGlobalScopes()
                ->where('license_id', $license->id)
                ->where('is_active', true);

            if ($activationId !== null) {
                $query->where('id', $activationId);
            }

            $count = $query->update([
                'is_active' => false,
                'deactivated_at' => now(),
            ]);

            $this->logEvent($license, 'device_reset', $superAdmin->id, null, [
                'activation_id' => $activationId,
                'deactivated_count' => $count,
            ]);

            $this->audit->log('license.device_reset', $license, null, [
                'license_key' => $license->license_key,
                'activation_id' => $activationId,
                'deactivated_count' => $count,
            ]);

            return $count;
        });
    }

    public function findPrimaryLicenseForTenant(?int $tenantId): ?License
    {
        if (!$tenantId) {
            return null;
        }

        $active = License::withoutGlobalScopes()
            ->with(['plan', 'tenant', 'activations'])
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END DESC')
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->first();

        if ($active) {
            return $active;
        }

        return License::withoutGlobalScopes()
            ->with(['plan', 'tenant', 'activations'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();
    }

    public function formatLicenseSummary(?License $license): ?array
    {
        if (!$license) {
            return null;
        }

        $activeDevices = $license->relationLoaded('activations')
            ? $license->activations->where('is_active', true)->count()
            : $license->activeActivationsCount();

        $effectiveStatus = ($license->status === 'active' && $license->isExpired())
            ? 'expired'
            : $license->status;

        return [
            'id' => $license->id,
            'license_key' => $license->license_key,
            'type' => $license->type,
            'status' => $effectiveStatus,
            'plan_code' => $license->plan?->code,
            'plan_name' => $license->plan?->name,
            'features' => $license->plan?->features ?? [],
            'max_devices' => $license->max_devices,
            'active_devices' => $activeDevices,
            'offline_grace_days' => $license->offline_grace_days,
            'issued_at' => $license->issued_at?->toIso8601String(),
            'activated_at' => $license->activated_at?->toIso8601String(),
            'expires_at' => $license->expires_at?->toIso8601String(),
            'last_validated_at' => $license->last_validated_at?->toIso8601String(),
            'is_lifetime' => $license->isLifetime(),
            'is_expired' => $license->isExpired(),
        ];
    }

    public function getLatestAppVersion(): ?array
    {
        $ver = ApplicationVersion::where('is_active', true)
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->first();

        return $ver?->only([
            'id', 'version', 'channel', 'min_supported_version',
            'is_force_update', 'release_notes', 'download_url', 'released_at',
        ]);
    }

    private function buildTokenPayload(License $license, string $deviceFingerprint): array
    {
        $graceDays = max(1, (int) ($license->offline_grace_days ?: config('a2pos.license.offline_grace_days', 7)));
        $graceUntil = now()->addDays($graceDays);

        if ($license->expires_at !== null && $graceUntil->gt($license->expires_at)) {
            $graceUntil = $license->expires_at->copy();
        }

        $activeDevices = LicenseActivation::withoutGlobalScopes()
            ->where('license_id', $license->id)
            ->where('is_active', true)
            ->count();

        return [
            'license_id' => $license->id,
            'license_key' => $license->license_key,
            'tenant_id' => $license->tenant_id,
            'tenant_code' => $license->tenant?->code,
            'plan_code' => $license->plan?->code,
            'plan_name' => $license->plan?->name,
            'type' => $license->type,
            'status' => $license->status,
            'features' => $license->plan?->features ?? [],
            'max_devices' => $license->max_devices,
            'active_devices' => $activeDevices,
            'device_fingerprint' => $deviceFingerprint,
            'issued_at' => now()->toIso8601String(),
            'expires_at' => $license->expires_at?->toIso8601String(),
            'offline_grace_days' => $graceDays,
            'offline_grace_until' => $graceUntil->toIso8601String(),
        ];
    }

    private function logEvent(
        License $license,
        string $event,
        ?int $actorId,
        ?string $fingerprint = null,
        ?array $metadata = null
    ): void {
        LicenseLog::withoutGlobalScopes()->create([
            'license_id' => $license->id,
            'tenant_id' => $license->tenant_id,
            'actor_id' => $actorId,
            'event' => $event,
            'device_fingerprint' => $fingerprint,
            'ip_address' => request()?->ip(),
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
