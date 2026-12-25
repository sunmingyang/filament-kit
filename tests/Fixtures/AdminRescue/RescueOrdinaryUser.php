<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Illuminate\Foundation\Auth\User as Authenticatable;

class RescueOrdinaryUser extends Authenticatable
{
    protected $table = 'rescue_ordinary_users';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
    ];
}
