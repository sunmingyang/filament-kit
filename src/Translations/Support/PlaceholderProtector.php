<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Support;

final class PlaceholderProtector
{
    /**
     * Matches Laravel `:attribute` / `:Count` / `:NAME` placeholders (excluding `::` and URLs),
     * ICU / Symfony `{0}` / `{count}` placeholders, and sprintf `%s` / `%d` / `%1$s` tokens.
     */
    private const string PLACEHOLDER_REGEX = '/(?<!:):[A-Za-z_][A-Za-z0-9_]*|\{[A-Za-z0-9_]+\}|%(?:\d+\$)?[sd]/u';

    private const string TOKEN_LEFTOVER_REGEX = '/ZXQPH\d+ZXQ/iu';

    public function protect(string $text): PlaceholderProtection
    {
        $tokens = [];
        $expectedCounts = [];
        $index = 0;

        $protected = (string) preg_replace_callback(
            self::PLACEHOLDER_REGEX,
            static function (array $matches) use (&$tokens, &$expectedCounts, &$index): string {
                $placeholder = $matches[0];
                $token = 'ZXQPH'.$index.'ZXQ';
                $index++;

                $tokens[$token] = $placeholder;
                $expectedCounts[$placeholder] = ($expectedCounts[$placeholder] ?? 0) + 1;

                return $token;
            },
            $text,
        );

        return new PlaceholderProtection(
            originalText: $text,
            protectedText: $protected,
            tokens: $tokens,
            expectedCounts: $expectedCounts,
        );
    }

    public function restore(string $translatedText, PlaceholderProtection $protection): PlaceholderRestoreResult
    {
        if ($protection->tokens === []) {
            if (preg_match(self::TOKEN_LEFTOVER_REGEX, $translatedText) === 1) {
                return new PlaceholderRestoreResult(
                    ok: false,
                    text: null,
                    errors: ['Unexpected placeholder freeze token remained in translated output.'],
                );
            }

            return new PlaceholderRestoreResult(ok: true, text: $translatedText);
        }

        $errors = [];
        $restored = $translatedText;

        foreach ($protection->tokens as $token => $placeholder) {
            $pattern = '/'.preg_quote($token, '/').'/iu';
            $count = 0;
            $restored = (string) preg_replace($pattern, $placeholder, $restored, -1, $count);

            if ($count !== 1) {
                $errors[] = sprintf(
                    'Placeholder [%s] (token %s) expected 1 occurrence, found %d.',
                    $placeholder,
                    $token,
                    $count,
                );
            }
        }

        if (preg_match(self::TOKEN_LEFTOVER_REGEX, $restored) === 1) {
            $errors[] = 'Unresolved placeholder token remained after restoration.';
        }

        $actualCounts = $this->extractPlaceholderCounts($restored);
        foreach ($protection->expectedCounts as $placeholder => $expectedCount) {
            $actualCount = $actualCounts[$placeholder] ?? 0;
            if ($actualCount !== $expectedCount) {
                $errors[] = sprintf(
                    'Placeholder [%s] count mismatch after restore: expected %d, got %d.',
                    $placeholder,
                    $expectedCount,
                    $actualCount,
                );
            }
        }

        if ($errors !== []) {
            return new PlaceholderRestoreResult(
                ok: false,
                text: null,
                errors: array_values(array_unique($errors)),
            );
        }

        return new PlaceholderRestoreResult(ok: true, text: $restored);
    }

    /**
     * @return array<string, int>
     */
    public function extractPlaceholderCounts(string $text): array
    {
        preg_match_all(self::PLACEHOLDER_REGEX, $text, $matches);
        $counts = [];

        foreach ($matches[0] as $placeholder) {
            $counts[$placeholder] = ($counts[$placeholder] ?? 0) + 1;
        }

        return $counts;
    }
}
