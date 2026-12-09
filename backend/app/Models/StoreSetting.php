<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class StoreSetting extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'store_id', 'group', 'key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}