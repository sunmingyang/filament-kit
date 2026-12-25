<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue\Events;

use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * 管理员通行密钥（Passkey）被清空后触发的审计事件。
 */
final readonly class AdminPasskeysWereCleared
{
    public function __construct(
        public Model $target,
        public ?Authenticatable $actor,
        public int $deletedCount,
        public ?string $ipAddress,
        public DateTimeImmutable $occurredAt,
    ) {}
}
