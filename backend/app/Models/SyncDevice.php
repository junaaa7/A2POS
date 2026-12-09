<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncDevice extends Model
{
    use BelongsToTenant;

    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'tenant_id',
        'store_id',
        'branch_id',
        'user_id',
        'device_uuid',
        'device_name',
        'platform',
        'app_version',
        'last_pulled_at',
        'last_pushed_at',
        'last_seen_at',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_pulled_at' => 'datetime',
            'last_pushed_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(SyncLog::class);
    }
}
