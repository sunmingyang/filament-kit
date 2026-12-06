<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Contracts;

interface ConsoleGuardSettings
{
    public function entryPath(): string;

    public function allowedHost(): ?string;

    public function isMfaRequired(): bool;
}
