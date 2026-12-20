<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $attributes = [
        'is_active' => true,
    ];

    protected $fillable = [
        'tenant_id', 'store_id', 'branch_id', 'name', 'email', 'email_verified_at',
        'phone', 'password', 'pin_hash', 'is_active', 'last_login_at',
    ];

    protected $hidden = ['password', 'pin_hash', 'remember_token'];

    protected $appends = ['has_pin'];

    public function getHasPinAttribute(): bool
    {
        return !empty($this->pin_hash);
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function store(): BelongsTo { return $this->belongsTo(Store::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    public function customPermissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'user_permissions')->withPivot('granted');
    }

    public function hasRole(string $role): bool
    {
        return $this->roles->contains('name', $role);
    }

    public function hasAnyRole(array $roles): bool
    {
        return $this->roles->whereIn('name', $roles)->isNotEmpty();
    }

    public function effectivePermissions(): array
    {
        if ($this->hasRole('super_admin')) {
            return Permission::pluck('name')->all();
        }

        $rolePerms = $this->roles()
            ->with('permissions:id,name')
            ->get()
            ->flatMap(fn ($r) => $r->permissions->pluck('name'))
            ->unique()
            ->values();

        $overrides = $this->customPermissions()->get();
        foreach ($overrides as $perm) {
            if ($perm->pivot->granted) {
                $rolePerms->push($perm->name);
            } else {
                $rolePerms = $rolePerms->reject(fn ($p) => $p === $perm->name);
            }
        }

        return $rolePerms->unique()->values()->all();
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->effectivePermissions(), true);
    }
}