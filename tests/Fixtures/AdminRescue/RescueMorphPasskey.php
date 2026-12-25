<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Illuminate\Database\Eloquent\Model;

class RescueMorphPasskey extends Model
{
    protected $table = 'rescue_morph_passkeys';

    protected $guarded = [];
}
