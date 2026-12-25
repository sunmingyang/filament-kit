<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class RescueHashedCastAdmin extends Authenticatable
{
    protected $table = 'rescue_hashed_cast_admins';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(RescueHasManyPasskey::class, 'user_id');
    }
}
