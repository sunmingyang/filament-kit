<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Illuminate\Foundation\Auth\User as Authenticatable;

class RescueMinimalAdmin extends Authenticatable
{
    protected $table = 'rescue_minimal_admins';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'totp_secret',
        'totp_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'totp_confirmed_at' => 'datetime',
        ];
    }
}
