<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Contracts;

interface TranslationDriver
{
    public function name(): string;

    /**
     * Translate a 0-indexed batch of strings in a single upstream API request.
     *
     * @param  array<int, string>  $texts
     * @return array<int, string>
     */
    public function translateBatch(array $texts, string $from, string $to): array;
}
