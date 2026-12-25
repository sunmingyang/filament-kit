<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Sunmingyang\FilamentKit\Translations\Support\PlaceholderProtection;
use Sunmingyang\FilamentKit\Translations\Support\PlaceholderProtector;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;

final class BatchTranslationService
{
    public const string LOCK_KEY = 'filament-kit:translations:translate';

    public function __construct(
        private readonly TranslationDriverManager $driverManager,
        private readonly PlaceholderProtector $placeholderProtector,
        private readonly TranslationSettingsResolver $settingsResolver,
    ) {}

    /**
     * @param  array<int, string>|null  $toLocales
     */
    public function translate(
        ?string $fromLocale = null,
        ?array $toLocales = null,
        ?string $driverName = null,
        bool $onlyMissing = false,
        bool $retranslateStale = false,
        bool $forceHuman = false,
        int $chunkSize = 40,
        bool $dryRun = false,
    ): BatchTranslationReport {
        $lock = Cache::lock(self::LOCK_KEY, 300);
        if (! $lock->get()) {
            return new BatchTranslationReport(
                driver: $driverName ?? $this->settingsResolver->defaultDriver(),
                fromLocale: $fromLocale ?? $this->settingsResolver->baseLocale(),
                targetLocales: $toLocales ?? $this->settingsResolver->targetLocales(),
                translatedCount: 0,
                skippedHumanCount: 0,
                skippedUpToDateCount: 0,
                placeholderFailureCount: 0,
                batchRequestCount: 0,
                dryRun: $dryRun,
                locked: true,
                warnings: ['Another automatic translation task is currently running.'],
            );
        }

        try {
            return $this->runTranslation(
                fromLocale: $fromLocale,
                toLocales: $toLocales,
                driverName: $driverName,
                onlyMissing: $onlyMissing,
                retranslateStale: $retranslateStale,
                forceHuman: $forceHuman,
                chunkSize: max(1, $chunkSize),
                dryRun: $dryRun,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, string>|null  $toLocales
     */
    private function runTranslation(
        ?string $fromLocale,
        ?array $toLocales,
        ?string $driverName,
        bool $onlyMissing,
        bool $retranslateStale,
        bool $forceHuman,
        int $chunkSize,
        bool $dryRun,
    ): BatchTranslationReport {
        $resolvedFrom = trim((string) ($fromLocale ?? '')) ?: $this->settingsResolver->baseLocale();
        $resolvedTargets = $toLocales !== null && $toLocales !== []
            ? TranslationSettingsResolver::normalizeLocaleList($toLocales, excludeLocale: $resolvedFrom)
            : $this->settingsResolver->targetLocales();

        $driver = $this->driverManager->driver($driverName);
        $lines = LanguageLine::query()->orderBy('id')->get();

        $skippedHumanCount = 0;
        $skippedUpToDateCount = 0;
        $translatedCount = 0;
        $placeholderFailureCount = 0;
        $batchRequestCount = 0;
        $warnings = [];
        $previews = [];
        $affectedGroups = [];

        foreach ($resolvedTargets as $targetLocale) {
            /** @var array<int, array{line: LanguageLine, baseText: string, sourceHash: string, protection: PlaceholderProtection}> $candidates */
            $candidates = [];

            foreach ($lines as $line) {
                $baseText = $line->resolveBaseText($resolvedFrom);
                if (trim($baseText) === '') {
                    continue;
                }

                $currentTargetText = trim($line->getLocaleTranslation($targetLocale));
                $isMissing = $currentTargetText === '';
                $isHuman = $line->isLocaleHumanProtected($targetLocale);
                $isStale = $line->isLocaleStale($targetLocale, $resolvedFrom);

                if (! $isMissing && $isHuman && ! $forceHuman) {
                    $skippedHumanCount++;

                    continue;
                }

                if ($onlyMissing && ! $retranslateStale) {
                    if (! $isMissing) {
                        $skippedUpToDateCount++;

                        continue;
                    }
                } elseif ($retranslateStale) {
                    if (! $isMissing && ! $isStale) {
                        $skippedUpToDateCount++;

                        continue;
                    }
                }

                $candidates[] = [
                    'line' => $line,
                    'baseText' => $baseText,
                    'sourceHash' => sha1($baseText),
                    'protection' => $this->placeholderProtector->protect($baseText),
                ];
            }

            foreach (array_chunk($candidates, $chunkSize) as $chunk) {
                $protectedBatch = array_map(
                    static fn (array $item): string => $item['protection']->protectedText,
                    $chunk,
                );

                $translatedBatch = $driver->translateBatch($protectedBatch, $resolvedFrom, $targetLocale);
                $batchRequestCount++;

                $nowIso = now()->toIso8601String();
                $dirtyLines = [];

                foreach ($chunk as $idx => $item) {
                    /** @var LanguageLine $line */
                    $line = $item['line'];
                    $rawTranslated = $translatedBatch[$idx] ?? null;

                    if (! is_string($rawTranslated) || trim($rawTranslated) === '') {
                        $placeholderFailureCount++;
                        $warning = sprintf(
                            'Empty translation returned for [%s::%s.%s] (%s); skipped.',
                            $line->namespace,
                            $line->group,
                            $line->key,
                            $targetLocale,
                        );
                        $warnings[] = $warning;
                        Log::warning('translations.empty_result', ['warning' => $warning]);

                        continue;
                    }

                    $restored = $this->placeholderProtector->restore($rawTranslated, $item['protection']);
                    if (! $restored->ok || $restored->text === null) {
                        $placeholderFailureCount++;
                        $warning = sprintf(
                            'Placeholder integrity failed for [%s::%s.%s] (%s): %s',
                            $line->namespace,
                            $line->group,
                            $line->key,
                            $targetLocale,
                            implode(' ', $restored->errors),
                        );
                        $warnings[] = $warning;
                        Log::warning('translations.placeholder_corrupted', [
                            'namespace' => $line->namespace,
                            'group' => $line->group,
                            'key' => $line->key,
                            'locale' => $targetLocale,
                            'raw_translated' => $rawTranslated,
                            'errors' => $restored->errors,
                        ]);

                        continue;
                    }

                    $translatedCount++;
                    $previews[] = [
                        'id' => $line->id,
                        'key' => $line->key,
                        'locale' => $targetLocale,
                        'from_text' => $item['baseText'],
                        'to_text' => $restored->text,
                    ];

                    if ($dryRun) {
                        continue;
                    }

                    $textMap = is_array($line->text) ? $line->text : [];
                    $metaMap = is_array($line->translation_meta) ? $line->translation_meta : [];

                    if (! isset($textMap[$resolvedFrom]) && $line->namespace === '*' && $line->group === '*') {
                        $textMap[$resolvedFrom] = $item['baseText'];
                    }

                    $textMap[$targetLocale] = $restored->text;
                    $metaMap[$targetLocale] = [
                        'origin' => LanguageLine::ORIGIN_MACHINE,
                        'provider' => $driver->name(),
                        'source_hash' => $item['sourceHash'],
                        'updated_at' => $nowIso,
                    ];

                    $line->text = $textMap;
                    $line->translation_meta = $metaMap;
                    $dirtyLines[] = $line;
                    $affectedGroups[] = [
                        'namespace' => $line->namespace,
                        'group' => $line->group,
                    ];
                }

                if (! $dryRun && $dirtyLines !== []) {
                    DB::transaction(static function () use ($dirtyLines): void {
                        foreach ($dirtyLines as $dirtyLine) {
                            $dirtyLine->saveQuietly();
                        }
                    });
                }
            }
        }

        if (! $dryRun && $affectedGroups !== []) {
            DatabaseTranslationLoader::forgetGroups($affectedGroups);
        }

        return new BatchTranslationReport(
            driver: $driver->name(),
            fromLocale: $resolvedFrom,
            targetLocales: $resolvedTargets,
            translatedCount: $translatedCount,
            skippedHumanCount: $skippedHumanCount,
            skippedUpToDateCount: $skippedUpToDateCount,
            placeholderFailureCount: $placeholderFailureCount,
            batchRequestCount: $batchRequestCount,
            dryRun: $dryRun,
            locked: false,
            warnings: $warnings,
            previews: $previews,
        );
    }
}
