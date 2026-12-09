<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'code',
        'name',
        'description',
        'price',
        'duration_days',
        'max_devices',
        'max_branches',
        'max_users',
        'offline_grace_days',
        'features',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'duration_days' => 'integer',
            'max_devices' => 'integer',
            'max_branches' => 'integer',
            'max_users' => 'integer',
            'offline_grace_days' => 'integer',
            'features' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(License::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
