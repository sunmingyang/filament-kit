<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Drivers;

use Illuminate\Support\Facades\Http;
use Sunmingyang\FilamentKit\Translations\Contracts\TranslationDriver;
use Sunmingyang\FilamentKit\Translations\Exceptions\TranslationException;
use Sunmingyang\FilamentKit\Translations\Support\PublicEndpointValidator;

final class DeepLTranslationDriver implements TranslationDriver
{
    private const string PRO_BASE_URL = 'https://api.deepl.com/v2';

    private const string FREE_BASE_URL = 'https://api-free.deepl.com/v2';

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $baseUrl = null,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function name(): string
    {
        return 'deepl';
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, string>
     */
    public function translateBatch(array $texts, string $from, string $to): array
    {
        $items = array_values($texts);
        if ($items === []) {
            return [];
        }

        $key = trim((string) ($this->apiKey ?? ''));
        if ($key === '') {
            throw TranslationException::missingCredentials('deepl');
        }

        $defaultUrl = str_ends_with($key, ':fx') ? self::FREE_BASE_URL : self::PRO_BASE_URL;
        $resolvedBaseUrl = rtrim(trim((string) ($this->baseUrl ?? '')) ?: $defaultUrl, '/');

        if (! PublicEndpointValidator::isSafePublicHttpUrl($resolvedBaseUrl)) {
            throw TranslationException::unsafeEndpoint('deepl', $resolvedBaseUrl);
        }

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->withHeaders([
                'Authorization' => 'DeepL-Auth-Key '.$key,
            ])
            ->post($resolvedBaseUrl.'/translate', [
                'text' => $items,
                'source_lang' => self::normalizeSourceLocale($from),
                'target_lang' => self::normalizeTargetLocale($to),
            ]);

        if (! $response->successful()) {
            throw TranslationException::upstreamFailure(
                'deepl',
                sprintf('HTTP %d from DeepL API.', $response->status()),
            );
        }

        $rawTranslations = $response->json('translations');
        if (! is_array($rawTranslations) || count($rawTranslations) !== count($items)) {
            throw TranslationException::upstreamFailure('deepl', 'Mismatched translation count returned from DeepL.');
        }

        $results = [];
        foreach ($rawTranslations as $idx => $entry) {
            $text = is_array($entry) ? ($entry['text'] ?? null) : null;
            if (! is_string($text)) {
                throw TranslationException::upstreamFailure('deepl', "Missing text at index {$idx}.");
            }
            $results[] = $text;
        }

        return $results;
    }

    private static function normalizeSourceLocale(string $locale): string
    {
        $upper = strtoupper(str_replace('_', '-', trim($locale)));

        return str_starts_with($upper, 'ZH') ? 'ZH' : explode('-', $upper)[0];
    }

    private static function normalizeTargetLocale(string $locale): string
    {
        $upper = strtoupper(str_replace('_', '-', trim($locale)));

        return match ($upper) {
            'ZH', 'ZH-CN', 'ZH-HANS' => 'ZH-HANS',
            'ZH-TW', 'ZH-HK', 'ZH-HANT' => 'ZH-HANT',
            'EN' => 'EN-US',
            'PT' => 'PT-PT',
            default => $upper,
        };
    }
}
