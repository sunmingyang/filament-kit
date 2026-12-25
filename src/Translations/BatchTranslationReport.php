<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations;

final readonly class BatchTranslationReport
{
    /**
     * @param  array<int, string>  $warnings
     * @param  array<int, array{id: int, key: string, locale: string, from_text: string, to_text: string}>  $previews
     */
    public function __construct(
        public string $driver,
        public string $fromLocale,
        public array $targetLocales,
        public int $translatedCount,
        public int $skippedHumanCount,
        public int $skippedUpToDateCount,
        public int $placeholderFailureCount,
        public int $batchRequestCount,
        public bool $dryRun = false,
        public bool $locked = false,
        public array $warnings = [],
        public array $previews = [],
    ) {}
}
