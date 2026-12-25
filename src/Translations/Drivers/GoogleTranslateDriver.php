<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Drivers;

use Illuminate\Support\Facades\Http;
use Sunmingyang\FilamentKit\Translations\Contracts\TranslationDriver;
use Sunmingyang\FilamentKit\Translations\Exceptions\TranslationException;

final class GoogleTranslateDriver implements TranslationDriver
{
    private const string CLOUD_V2_ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';

    private const string FREE_GTX_ENDPOINT = 'https://translate.googleapis.com/translate_a/single';

    private const string BATCH_SEPARATOR = 'ZXQSEP99ZXQ';

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly bool $allowFreeFallback = false,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function name(): string
    {
        return 'google';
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
        if ($key !== '') {
            return $this->translateViaCloudV2($items, $from, $to, $key);
        }

        if ($this->allowFreeFallback) {
            return $this->translateViaFreeEndpoint($items, $from, $to);
        }

        throw TranslationException::missingCredentials(
            'google',
            'Configure Google Cloud Translation API Key or enable the local google_free fallback in Console Settings.',
        );
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private function translateViaCloudV2(array $items, string $from, string $to, string $apiKey): array
    {
        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->withHeaders([
                'X-goog-api-key' => $apiKey,
            ])
            ->post(self::CLOUD_V2_ENDPOINT, [
                'q' => $items,
                'source' => self::normalizeLocale($from),
                'target' => self::normalizeLocale($to),
                'format' => 'text',
            ]);

        if (! $response->successful()) {
            throw TranslationException::upstreamFailure(
                'google',
                sprintf('HTTP %d from Google Cloud Translation v2.', $response->status()),
            );
        }

        $rawTranslations = $response->json('data.translations');
        if (! is_array($rawTranslations) || count($rawTranslations) !== count($items)) {
            throw TranslationException::upstreamFailure(
                'google',
                'Mismatched translation count returned from Google Cloud Translation v2.',
            );
        }

        $results = [];
        foreach ($rawTranslations as $idx => $entry) {
            $translated = is_array($entry) ? ($entry['translatedText'] ?? null) : null;
            if (! is_string($translated)) {
                throw TranslationException::upstreamFailure('google', "Missing translatedText at index {$idx}.");
            }

            $results[] = html_entity_decode($translated, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $results;
    }

    /**
     * Single-request batch translation over Google GTX fallback using an untranslateable separator token.
     *
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private function translateViaFreeEndpoint(array $items, string $from, string $to): array
    {
        $joined = implode("\n".self::BATCH_SEPARATOR."\n", $items);

        $response = Http::timeout($this->timeoutSeconds)
            ->asForm()
            ->post(self::FREE_GTX_ENDPOINT.'?'.http_build_query([
                'client' => 'gtx',
                'sl' => self::normalizeLocale($from),
                'tl' => self::normalizeLocale($to),
                'dt' => 't',
            ]), [
                'q' => $joined,
            ]);

        if (! $response->successful()) {
            throw TranslationException::upstreamFailure(
                'google',
                sprintf('HTTP %d from google_free endpoint.', $response->status()),
            );
        }

        $payload = $response->json();
        $segments = is_array($payload) && isset($payload[0]) && is_array($payload[0]) ? $payload[0] : null;
        if ($segments === null) {
            throw TranslationException::upstreamFailure('google', 'Malformed payload from google_free endpoint.');
        }

        $combined = '';
        foreach ($segments as $segment) {
            if (is_array($segment) && isset($segment[0]) && is_string($segment[0])) {
                $combined .= $segment[0];
            }
        }

        if (count($items) === 1) {
            return [trim($combined)];
        }

        $parts = preg_split('/\r?\n?[ \t]*'.preg_quote(self::BATCH_SEPARATOR, '/').'[ \t]*\r?\n?/iu', $combined);
        if (! is_array($parts) || count($parts) !== count($items)) {
            throw TranslationException::upstreamFailure(
                'google',
                sprintf(
                    'google_free batch split count mismatch (expected %d, got %d).',
                    count($items),
                    is_array($parts) ? count($parts) : 0,
                ),
            );
        }

        return array_map(static fn (string $part): string => trim($part), array_values($parts));
    }

    public static function normalizeLocale(string $locale): string
    {
        $normalized = str_replace('_', '-', trim($locale));

        return match (strtolower($normalized)) {
            'zh', 'zh-cn', 'zh-hans' => 'zh-CN',
            'zh-tw', 'zh-hk', 'zh-hant' => 'zh-TW',
            default => $normalized,
        };
    }
}
