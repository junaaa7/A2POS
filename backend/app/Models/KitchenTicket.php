<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KitchenTicket extends Model
{
    use BelongsToTenant;

    protected $attributes = [
        'order_type' => 'dine_in',
        'status' => 'queued',
    ];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'transaction_id',
        'dining_table_id',
        'customer_name',
        'ticket_number',
        'order_type',
        'status',
        'items_snapshot',
        'notes',
        'prepared_at',
        'ready_at',
        'served_at',
    ];

    protected function casts(): array
    {
        return [
            'items_snapshot' => 'array',
            'prepared_at' => 'datetime',
            'ready_at' => 'datetime',
            'served_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
