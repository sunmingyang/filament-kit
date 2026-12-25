<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Support;

final readonly class PlaceholderProtection
{
    /**
     * @param  array<string, string>  $tokens  Map of frozen token (e.g. ZXQPH0ZXQ) => original placeholder (e.g. :count)
     * @param  array<string, int>  $expectedCounts  Map of placeholder => occurrence count in original text
     */
    public function __construct(
        public string $originalText,
        public string $protectedText,
        public array $tokens,
        public array $expectedCounts,
    ) {}
}
