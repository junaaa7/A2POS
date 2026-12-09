<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'sync_device_id',
        'user_id',
        'client_uuid',
        'idempotency_key',
        'entity_type',
        'entity_id',
        'status',
        'has_stock_conflict',
        'conflict_details',
        'conflict_resolved_at',
        'conflict_resolved_by',
        'error_message',
        'payload_snapshot',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'has_stock_conflict' => 'boolean',
            'conflict_details' => 'array',
            'payload_snapshot' => 'array',
            'conflict_resolved_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(SyncDevice::class, 'sync_device_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conflict_resolved_by');
    }
}
