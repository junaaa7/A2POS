<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DiningTable extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $attributes = [
        'capacity' => 4,
        'status' => 'available',
        'is_active' => true,
    ];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'code',
        'name',
        'area',
        'capacity',
        'status',
        'active_transaction_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function activeTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'active_transaction_id');
    }

    public function kitchenTickets(): HasMany
    {
        return $this->hasMany(KitchenTicket::class);
    }
}
