<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue;

use DateTimeImmutable;

final readonly class PasskeysClearResult
{
    public function __construct(
        public int $deletedCount,
        public bool $supported,
        public int|string $targetKey,
        public string $targetLabel,
        public ?string $targetEmail,
        public DateTimeImmutable $clearedAt,
    ) {}
}
