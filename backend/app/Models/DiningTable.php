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
        'qr_token',
        'name',
        'area',
        'capacity',
        'status',
        'active_transaction_id',
        'is_active',
    ];

    protected static function booted(): void
    {
        static::creating(function (DiningTable $table) {
            if (empty($table->qr_token)) {
                $table->qr_token = self::generateUniqueQrToken();
            }
        });
    }

    public static function generateUniqueQrToken(): string
    {
        do {
            $token = bin2hex(random_bytes(16)); // 32 karakter acak (128-bit entropy)
        } while (self::withoutGlobalScope('tenant')->withTrashed()->where('qr_token', $token)->exists());

        return $token;
    }

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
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
