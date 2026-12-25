<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Exceptions;

use RuntimeException;

final class TranslationException extends RuntimeException
{
    public static function missingCredentials(string $driver, string $detail = ''): self
    {
        $suffix = $detail !== '' ? ' '.$detail : '';

        return new self(sprintf(
            'Translation driver [%s] is missing required credentials in Console Settings.%s',
            $driver,
            $suffix,
        ));
    }

    public static function unsafeEndpoint(string $driver, string $url): self
    {
        return new self(sprintf(
            'Translation driver [%s] rejected unsafe or non-public endpoint URL [%s].',
            $driver,
            $url,
        ));
    }

    public static function upstreamFailure(string $driver, string $reason): self
    {
        return new self(sprintf(
            'Translation driver [%s] failed: %s',
            $driver,
            $reason,
        ));
    }
}
