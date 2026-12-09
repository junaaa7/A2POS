<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class License extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'plan_id',
        'subscription_id',
        'license_key',
        'type',
        'status',
        'max_devices',
        'offline_grace_days',
        'issued_at',
        'activated_at',
        'expires_at',
        'last_validated_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'max_devices' => 'integer',
            'offline_grace_days' => 'integer',
            'issued_at' => 'datetime',
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_validated_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function activations(): HasMany
    {
        return $this->hasMany(LicenseActivation::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(LicenseLog::class);
    }

    public function isLifetime(): bool
    {
        return $this->type === 'lifetime' || $this->expires_at === null;
    }

    public function isExpired(): bool
    {
        if ($this->status === 'expired') {
            return true;
        }
        if ($this->isLifetime()) {
            return false;
        }
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function activeActivationsCount(): int
    {
        return $this->activations()->where('is_active', true)->count();
    }
}
