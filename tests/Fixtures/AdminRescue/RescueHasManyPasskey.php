<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Illuminate\Database\Eloquent\Model;

class RescueHasManyPasskey extends Model
{
    protected $table = 'rescue_has_many_passkeys';

    protected $guarded = [];
}
