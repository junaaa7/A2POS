<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'store_id', 'code', 'name', 'type', 'requires_online', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['requires_online' => 'boolean', 'is_active' => 'boolean'];
    }
}