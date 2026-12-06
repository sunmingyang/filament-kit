<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Observability;

final class SentryEventScrubber
{
    public static function beforeSend(mixed $event, mixed $hint = null): mixed
    {
        return self::scrub($event);
    }

    /**
     * @param  array<int, string>|null  $dropPaths
     * @param  array<int, string>|null  $stripRequestBodyPaths
     * @param  array<int, string>|null  $scrubKeys
     */
    public static function scrub(
        mixed $event,
        ?array $dropPaths = null,
        ?array $stripRequestBodyPaths = null,
        ?array $scrubKeys = null,
    ): mixed {
        if (! is_object($event) || ! method_exists($event, 'getRequest') || ! method_exists($event, 'setRequest')) {
            return $event;
        }

        $drop = $dropPaths ?? (array) config('filament-kit.sentry.drop_paths', []);
        $stripBody = $stripRequestBodyPaths ?? (array) config('filament-kit.sentry.strip_request_body_paths', []);
        $keys = array_map('strtolower', $scrubKeys ?? (array) config('filament-kit.sentry.scrub_keys', []));

        $request = (array) $event->getRequest();
        $url = $request['url'] ?? null;
        $path = is_string($url) ? ltrim((string) parse_url($url, PHP_URL_PATH), '/') : '';

        foreach ($drop as $prefix) {
            $normalized = ltrim((string) $prefix, '/');
            if ($normalized !== '' && $path !== '' && str_starts_with($path, $normalized)) {
                return null;
            }
        }

        $bodyStripped = false;
        foreach ($stripBody as $prefix) {
            $normalized = ltrim((string) $prefix, '/');
            if ($normalized !== '' && $path !== '' && str_starts_with($path, $normalized)) {
                unset($request['data'], $request['query_string'], $request['headers'], $request['cookies']);
                if (is_string($url)) {
                    $request['url'] = explode('?', explode('#', $url, 2)[0], 2)[0];
                }
                $bodyStripped = true;
                break;
            }
        }

        if ($keys !== []) {
            $sections = $bodyStripped ? ['env'] : ['data', 'headers', 'cookies', 'env'];
            foreach ($sections as $section) {
                if (isset($request[$section]) && is_array($request[$section])) {
                    $request[$section] = self::scrubArray($request[$section], $keys);
                }
            }
        }

        $event->setRequest($request);

        return $event;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @param  array<int, string>  $scrubKeys
     * @return array<mixed, mixed>
     */
    public static function scrubArray(array $data, array $scrubKeys): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            $matched = false;
            foreach ($scrubKeys as $sensitive) {
                if ($sensitive !== '' && str_contains($normalizedKey, $sensitive)) {
                    $matched = true;
                    break;
                }
            }

            $sanitized[$key] = $matched
                ? '[Filtered]'
                : (is_array($value) ? self::scrubArray($value, $scrubKeys) : $value);
        }

        return $sanitized;
    }
}
