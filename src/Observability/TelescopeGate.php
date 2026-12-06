<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Observability;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use PDOException;
use Sunmingyang\FilamentKit\Contracts\ObservabilitySettings;

final class TelescopeGate
{
    public static function shouldEnableRecording(
        string $environment,
        ?DateTimeInterface $enabledUntil,
        ?DateTimeInterface $now = null,
    ): bool {
        if (strtolower(trim($environment)) !== 'production') {
            return true;
        }

        if ($enabledUntil === null) {
            return false;
        }

        return $enabledUntil->getTimestamp() > ($now ?? new DateTimeImmutable('now'))->getTimestamp();
    }

    public static function isRecordingEnabledForCurrentApp(?ObservabilitySettings $settings = null): bool
    {
        $env = (string) app()->environment();
        if (strtolower(trim($env)) !== 'production') {
            return true;
        }

        $resolved = $settings ?? (app()->bound(ObservabilitySettings::class) ? app(ObservabilitySettings::class) : null);
        if ($resolved === null) {
            return false;
        }

        try {
            return self::shouldEnableRecording($env, $resolved->telescopeEnabledUntil());
        } catch (QueryException|PDOException) {
            return false;
        }
    }
}
