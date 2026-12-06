<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Contracts;

use DateTimeInterface;

interface ObservabilitySettings
{
    public function isEnvironmentIndicatorEnabled(): bool;

    public function telescopeEnabledUntil(): ?DateTimeInterface;
}
