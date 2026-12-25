<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class RescueMerchantUser extends Authenticatable
{
    protected $table = 'rescue_merchant_users';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    public function passkeys(): MorphMany
    {
        return $this->morphMany(RescueMorphPasskey::class, 'authenticatable');
    }
}
