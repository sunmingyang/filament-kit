<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Security;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PDOException;
use Sunmingyang\FilamentKit\Contracts\ConsoleGuardSettings;

final class ConsoleHostPolicy
{
    public function __construct(
        private readonly ?ConsoleGuardSettings $settings = null,
        private readonly bool $allowUnconfiguredHostInLocal = true,
    ) {}

    public function resolveEntryPath(string $fallback = 'admin'): string
    {
        if ($this->settings === null) {
            return $fallback;
        }

        try {
            $raw = $this->settings->entryPath();
        } catch (QueryException|PDOException|InvalidArgumentException) {
            // 首次 migrate 前数据库文件或 settings 表尚未就绪，回退默认路径避免 artisan 引导失败。
            return $fallback;
        }

        $path = trim($raw, '/ ');

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{1,63}$/', $path) === 1 ? $path : $fallback;
    }

    public function allowedHost(): ?string
    {
        if ($this->settings === null) {
            return null;
        }

        try {
            $raw = $this->settings->allowedHost();
        } catch (QueryException|PDOException|InvalidArgumentException) {
            return null;
        }

        $host = strtolower(trim((string) ($raw ?? '')));

        return $host !== '' ? $host : null;
    }

    public function isMfaRequired(bool $fallback = true): bool
    {
        if ($this->settings === null) {
            return $fallback;
        }

        try {
            return $this->settings->isMfaRequired();
        } catch (QueryException|PDOException|InvalidArgumentException) {
            return $fallback;
        }
    }

    public function isRequestHostAllowed(Request $request, ?bool $isLocalOrTesting = null): bool
    {
        $allowedHost = $this->allowedHost();
        if ($allowedHost === null) {
            if (! $this->allowUnconfiguredHostInLocal) {
                return false;
            }

            return $isLocalOrTesting ?? app()->environment(['local', 'testing']);
        }

        return strtolower($request->getHost()) === $allowedHost;
    }

    public static function describeDevice(string $userAgent): string
    {
        $os = match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Macintosh'), str_contains($userAgent, 'Mac OS X') => 'macOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'Unknown OS',
        };

        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/'), str_contains($userAgent, 'Opera') => 'Opera',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Firefox/') || str_contains($userAgent, 'FxiOS/') => 'Firefox',
            str_contains($userAgent, 'Safari/') => 'Safari',
            str_contains($userAgent, 'curl/') => 'cURL',
            default => 'Unknown Browser',
        };

        return "{$os} · {$browser}";
    }
}
