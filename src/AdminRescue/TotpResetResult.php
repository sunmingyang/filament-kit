<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue;

use DateTimeImmutable;

final readonly class TotpResetResult
{
    /**
     * @param  list<string>  $clearedFields
     */
    public function __construct(
        public bool $hadTotp,
        public array $clearedFields,
        public int|string $targetKey,
        public string $targetLabel,
        public ?string $targetEmail,
        public DateTimeImmutable $resetAt,
    ) {}
}
