<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Drivers;

use Illuminate\Support\Facades\Http;
use Sunmingyang\FilamentKit\Translations\Contracts\TranslationDriver;
use Sunmingyang\FilamentKit\Translations\Exceptions\TranslationException;
use Sunmingyang\FilamentKit\Translations\Support\PublicEndpointValidator;

final class OpenAiCompatibleDriver implements TranslationDriver
{
    private const string DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    private const string DEFAULT_MODEL = 'gpt-4o-mini';

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $baseUrl = null,
        private readonly ?string $model = null,
        private readonly int $timeoutSeconds = 60,
    ) {}

    public function name(): string
    {
        return 'openai';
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
            throw TranslationException::missingCredentials('openai');
        }

        $resolvedBaseUrl = rtrim(trim((string) ($this->baseUrl ?? '')) ?: self::DEFAULT_BASE_URL, '/');
        if (! PublicEndpointValidator::isSafePublicHttpUrl($resolvedBaseUrl)) {
            throw TranslationException::unsafeEndpoint('openai', $resolvedBaseUrl);
        }

        $resolvedModel = trim((string) ($this->model ?? '')) ?: self::DEFAULT_MODEL;

        $batchPayload = [];
        foreach ($items as $idx => $sourceText) {
            $batchPayload[] = [
                'id' => $idx,
                'source' => $sourceText,
            ];
        }

        $systemPrompt = implode(' ', [
            "You are a precise software UI localization engine translating from {$from} to {$to}.",
            'Keep every token matching ZXQPH<number>ZXQ verbatim without translating, deleting, or altering spacing around it.',
            'Return ONLY valid JSON with shape: {"translations":[{"id":0,"text":"..."}]}.',
        ]);

        $response = Http::timeout($this->timeoutSeconds)
            ->acceptJson()
            ->withToken($key)
            ->post($resolvedBaseUrl.'/chat/completions', [
                'model' => $resolvedModel,
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => (string) json_encode(['items' => $batchPayload], JSON_UNESCAPED_UNICODE)],
                ],
            ]);

        if (! $response->successful()) {
            throw TranslationException::upstreamFailure(
                'openai',
                sprintf('HTTP %d from OpenAI-compatible endpoint.', $response->status()),
            );
        }

        $content = trim((string) $response->json('choices.0.message.content', ''));
        if ($content === '') {
            throw TranslationException::upstreamFailure('openai', 'Empty assistant message content.');
        }

        $cleanedJson = self::stripMarkdownCodeFence($content);
        $decoded = json_decode($cleanedJson, true);

        if (! is_array($decoded) || ! isset($decoded['translations']) || ! is_array($decoded['translations'])) {
            throw TranslationException::upstreamFailure('openai', 'Invalid JSON structure returned by model.');
        }

        $byId = [];
        foreach ($decoded['translations'] as $row) {
            if (is_array($row) && isset($row['id'], $row['text']) && is_string($row['text'])) {
                $byId[(int) $row['id']] = $row['text'];
            }
        }

        $results = [];
        foreach ($items as $idx => $_) {
            if (! array_key_exists($idx, $byId)) {
                throw TranslationException::upstreamFailure('openai', "Missing translated item id {$idx} in model response.");
            }
            $results[] = $byId[$idx];
        }

        return $results;
    }

    private static function stripMarkdownCodeFence(string $raw): string
    {
        if (preg_match('/^```(?:json)?\s*(.+?)\s*```$/is', trim($raw), $matches) === 1) {
            return trim($matches[1]);
        }

        return $raw;
    }
}
