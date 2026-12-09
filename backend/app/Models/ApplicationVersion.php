<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApplicationVersion extends Model
{
    protected $attributes = [
        'channel' => 'stable',
        'is_force_update' => false,
        'is_active' => true,
    ];

    protected $fillable = [
        'version',
        'channel',
        'min_supported_version',
        'is_force_update',
        'is_active',
        'release_notes',
        'download_url',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'is_force_update' => 'boolean',
            'is_active' => 'boolean',
            'released_at' => 'datetime',
        ];
    }
}
