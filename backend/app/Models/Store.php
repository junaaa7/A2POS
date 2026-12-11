<?php

namespace App\Models;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Store extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'name', 'legal_name', 'tax_number', 'phone',
        'email', 'address', 'logo_path', 'currency', 'timezone', 'is_active',
    ];

    protected $appends = ['logo_url'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (empty($this->logo_path)) {
            return null;
        }

        if (str_starts_with($this->logo_path, 'http://') || str_starts_with($this->logo_path, 'https://')) {
            return $this->logo_path;
        }

        return '/storage/' . ltrim($this->logo_path, '/');
    }

    public function branches(): HasMany { return $this->hasMany(Branch::class); }
    public function settings(): HasMany { return $this->hasMany(StoreSetting::class); }
    public function paymentMethods(): HasMany { return $this->hasMany(PaymentMethod::class); }
}