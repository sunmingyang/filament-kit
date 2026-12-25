<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue\Events;

use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * 管理员登录密码被重置后触发的审计事件（严禁携带明文密码）。
 */
final readonly class AdminPasswordWasReset
{
    public function __construct(
        public Model $target,
        public ?Authenticatable $actor,
        public string $mode,
        public bool $rememberTokenCleared,
        public int $sessionsCleared,
        public ?string $ipAddress,
        public DateTimeImmutable $occurredAt,
    ) {}
}
