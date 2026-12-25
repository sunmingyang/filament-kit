<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue;

use DateTimeImmutable;

/**
 * 管理员密码重置结果值对象。
 *
 * 明文密码仅用于操作完成后的一次性前端展示，禁止持久化或写入日志；
 * 重写 __debugInfo() 防止意外 var_dump / Sentry 序列化泄露明文。
 */
final readonly class PasswordResetResult
{
    public function __construct(
        public string $plainPassword,
        public int|string $targetKey,
        public string $targetLabel,
        public ?string $targetEmail,
        public string $mode,
        public bool $rememberTokenCleared,
        public int $sessionsCleared,
        public DateTimeImmutable $resetAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'plainPassword' => '[REDACTED]',
            'targetKey' => $this->targetKey,
            'targetLabel' => $this->targetLabel,
            'targetEmail' => $this->targetEmail,
            'mode' => $this->mode,
            'rememberTokenCleared' => $this->rememberTokenCleared,
            'sessionsCleared' => $this->sessionsCleared,
            'resetAt' => $this->resetAt->format(DateTimeImmutable::ATOM),
        ];
    }
}
