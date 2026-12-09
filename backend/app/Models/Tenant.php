<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Tenant extends Model
{
    use SoftDeletes;

    protected $fillable = ['uuid', 'code', 'name', 'owner_email', 'phone', 'business_type', 'status'];

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant) {
            $tenant->uuid ??= (string) Str::uuid();
        });
    }

    public function stores(): HasMany { return $this->hasMany(Store::class); }
    public function branches(): HasMany { return $this->hasMany(Branch::class); }
    public function users(): HasMany { return $this->hasMany(User::class); }
    public function licenses(): HasMany { return $this->hasMany(License::class); }
    public function subscriptions(): HasMany { return $this->hasMany(Subscription::class); }
}