<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['username', 'password', 'role', 'permissions', 'must_change_password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use Notifiable;

    public const ROLES = ['admin', 'user'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'permissions' => 'array',
            'must_change_password' => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Effective permission keys (admins have all). Unknown keys are ignored. */
    public function effectivePermissions(): array
    {
        $all = array_keys(config('permissions.list'));

        return $this->isAdmin() ? $all : array_values(array_intersect($all, $this->permissions ?? []));
    }

    public function hasPermission(string ...$keys): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        $mine = $this->permissions ?? [];
        foreach ($keys as $k) {
            if (in_array($k, $mine, true)) {
                return true;
            }
        }

        return false;
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }
}
