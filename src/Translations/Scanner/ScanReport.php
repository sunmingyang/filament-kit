<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Scanner;

final readonly class ScanReport
{
    /**
     * @param  array<int, array{namespace: string, group: string, key: string, source: array<string, string>}>  $missingItems
     */
    public function __construct(
        public int $scannedCount,
        public int $missingCount,
        public int $insertedCount,
        public int $sourceUpdatedCount,
        public array $missingItems = [],
        public bool $locked = false,
    ) {}
}
