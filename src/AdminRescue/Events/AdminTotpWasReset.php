<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue\Events;

use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * 管理员动态口令（TOTP）被清空后触发的审计事件。
 */
final readonly class AdminTotpWasReset
{
    /**
     * @param  list<string>  $clearedFields
     */
    public function __construct(
        public Model $target,
        public ?Authenticatable $actor,
        public bool $hadTotp,
        public array $clearedFields,
        public ?string $ipAddress,
        public DateTimeImmutable $occurredAt,
    ) {}
}
