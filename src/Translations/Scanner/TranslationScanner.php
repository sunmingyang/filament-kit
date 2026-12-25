<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Scanner;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Sunmingyang\FilamentKit\Translations\DatabaseTranslationLoader;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;

final class TranslationScanner
{
    public const string LOCK_KEY = 'filament-kit:translations:scan';

    public function __construct(
        private readonly TranslationSettingsResolver $settingsResolver,
    ) {}

    /**
     * @param  array<int, string>|null  $paths
     */
    public function scan(bool $fix = false, ?array $paths = null): ScanReport
    {
        if ($fix) {
            $lock = Cache::lock(self::LOCK_KEY, 120);
            if (! $lock->get()) {
                return new ScanReport(
                    scannedCount: 0,
                    missingCount: 0,
                    insertedCount: 0,
                    sourceUpdatedCount: 0,
                    missingItems: [],
                    locked: true,
                );
            }

            try {
                return $this->performScan(fix: true, paths: $paths);
            } finally {
                $lock->release();
            }
        }

        return $this->performScan(fix: false, paths: $paths);
    }

    /**
     * @param  array<int, string>|null  $paths
     * @return array<int, array{namespace: string, group: string, key: string, file: string}>
     */
    public function discoverKeys(?array $paths = null): array
    {
        $configuredPaths = config('filament-kit.translations.scan_paths');
        $scanPaths = $paths ?? (is_array($configuredPaths) && $configuredPaths !== []
            ? $configuredPaths
            : [
                app_path(),
                resource_path('views'),
            ]);

        $found = [];
        $seen = [];

        foreach ($scanPaths as $scanPath) {
            if (! is_string($scanPath) || $scanPath === '' || ! File::isDirectory($scanPath)) {
                continue;
            }

            foreach (File::allFiles($scanPath) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $rawKeys = $this->extractKeysFromContent($file->getContents());
                foreach ($rawKeys as $rawKey) {
                    if ($rawKey === '' || mb_strlen($rawKey) > 500 || strlen($rawKey) > 500) {
                        continue;
                    }

                    $split = $this->splitKey($rawKey);
                    $signature = $split['namespace'].'::'.$split['group'].'::'.$split['key'];

                    if (isset($seen[$signature])) {
                        continue;
                    }

                    $seen[$signature] = true;
                    $found[] = [
                        'namespace' => $split['namespace'],
                        'group' => $split['group'],
                        'key' => $split['key'],
                        'file' => $file->getRelativePathname(),
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * @return array<int, string>
     */
    public function extractKeysFromContent(string $content): array
    {
        $extracted = [];

        // Single-quoted first argument in __(), trans(), trans_choice(), Lang::get(), @lang()
        $singleQuotedPattern = '/(?:(?<![A-Za-z0-9_])(?:__|trans|trans_choice)|Lang::get|@lang)\(\s*\'((?:\\\\\'|\\\\|[^\'])+)\'\s*(?:,|\))/u';
        if (preg_match_all($singleQuotedPattern, $content, $singleMatches) > 0) {
            foreach ($singleMatches[1] as $raw) {
                $extracted[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $raw);
            }
        }

        // Double-quoted non-interpolated first argument (excludes strings containing unescaped $)
        $doubleQuotedPattern = '/(?:(?<![A-Za-z0-9_])(?:__|trans|trans_choice)|Lang::get|@lang)\(\s*"((?:\\\\"|\\\\\\\\|[^"$])+)"\s*(?:,|\))/u';
        if (preg_match_all($doubleQuotedPattern, $content, $doubleMatches) > 0) {
            foreach ($doubleMatches[1] as $raw) {
                $extracted[] = str_replace(['\\"', '\\\\', '\\n', '\\t'], ['"', '\\', "\n", "\t"], $raw);
            }
        }

        return array_values(array_unique($extracted));
    }

    /**
     * Split a raw translation key into (namespace, group, key).
     * Any Chinese / sentence / trailing-dot / space-containing key is treated as group `*` (JSON base line)
     * so periods inside sentences are never corrupted.
     *
     * @return array{namespace: string, group: string, key: string}
     */
    public function splitKey(string $fullKey): array
    {
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9_-]*)::([a-zA-Z][a-zA-Z0-9_\/-]*)\.([a-zA-Z0-9_][a-zA-Z0-9_.-]*)$/', $fullKey, $nsMatch) === 1
            && ! str_ends_with($nsMatch[3], '.')
        ) {
            return [
                'namespace' => $nsMatch[1],
                'group' => $nsMatch[2],
                'key' => $nsMatch[3],
            ];
        }

        if (preg_match('/^([a-z][a-z0-9_-]*(?:\/[a-z0-9_-]+)*)\.([a-zA-Z0-9_][a-zA-Z0-9_.-]*)$/', $fullKey, $groupMatch) === 1
            && ! str_ends_with($groupMatch[2], '.')
        ) {
            return [
                'namespace' => '*',
                'group' => $groupMatch[1],
                'key' => $groupMatch[2],
            ];
        }

        return [
            'namespace' => '*',
            'group' => '*',
            'key' => $fullKey,
        ];
    }

    /**
     * @param  array<int, string>|null  $paths
     */
    private function performScan(bool $fix, ?array $paths): ScanReport
    {
        $discovered = $this->discoverKeys($paths);
        $baseLocale = $this->settingsResolver->baseLocale();
        $locales = $this->settingsResolver->allLocales();
        $fileTranslator = $this->buildPureFileTranslator($baseLocale);

        $existing = LanguageLine::query()
            ->get()
            ->keyBy(static fn (LanguageLine $line): string => $line->namespace.'::'.$line->group.'::'.$line->key);

        $missingRows = [];
        $sourceUpdates = [];

        foreach ($discovered as $item) {
            $signature = $item['namespace'].'::'.$item['group'].'::'.$item['key'];
            $sourceSnapshot = $this->resolveSourceSnapshot(
                translator: $fileTranslator,
                namespace: $item['namespace'],
                group: $item['group'],
                key: $item['key'],
                baseLocale: $baseLocale,
                locales: $locales,
            );

            /** @var LanguageLine|null $existingLine */
            $existingLine = $existing->get($signature);
            if ($existingLine === null) {
                $missingRows[] = [
                    'namespace' => $item['namespace'],
                    'group' => $item['group'],
                    'key' => $item['key'],
                    'source' => $sourceSnapshot,
                ];

                continue;
            }

            $currentSource = is_array($existingLine->source) ? $existingLine->source : [];
            if ($sourceSnapshot !== [] && $currentSource !== $sourceSnapshot) {
                $sourceUpdates[] = [
                    'line' => $existingLine,
                    'source' => array_replace($currentSource, $sourceSnapshot),
                ];
            }
        }

        $insertedCount = 0;
        $sourceUpdatedCount = 0;

        if ($fix && ($missingRows !== [] || $sourceUpdates !== [])) {
            $affectedGroups = [];
            $now = now();

            DB::transaction(static function () use ($missingRows, $sourceUpdates, $baseLocale, $now, &$insertedCount, &$sourceUpdatedCount, &$affectedGroups): void {
                if ($missingRows !== []) {
                    $payloads = [];
                    foreach ($missingRows as $row) {
                        $payloads[] = [
                            'namespace' => $row['namespace'],
                            'group' => $row['group'],
                            'key' => $row['key'],
                            'base_locale' => $baseLocale,
                            'source' => json_encode($row['source'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            'text' => json_encode($row['source'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            'translation_meta' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $affectedGroups[] = ['namespace' => $row['namespace'], 'group' => $row['group']];
                    }

                    foreach (array_chunk($payloads, 100) as $chunk) {
                        // insertOrIgnore guarantees existing rows (and their `text`) are NEVER overwritten!
                        $insertedCount += DB::table('language_lines')->insertOrIgnore($chunk);
                    }
                }

                foreach ($sourceUpdates as $update) {
                    /** @var LanguageLine $line */
                    $line = $update['line'];
                    $line->source = $update['source'];
                    $line->save();
                    $sourceUpdatedCount++;
                    $affectedGroups[] = ['namespace' => $line->namespace, 'group' => $line->group];
                }
            });

            DatabaseTranslationLoader::forgetGroups($affectedGroups);
        }

        return new ScanReport(
            scannedCount: count($discovered),
            missingCount: count($missingRows),
            insertedCount: $insertedCount,
            sourceUpdatedCount: $sourceUpdatedCount,
            missingItems: $missingRows,
            locked: false,
        );
    }

    /**
     * @param  array<int, string>  $locales
     * @return array<string, string>
     */
    private function resolveSourceSnapshot(
        Translator $translator,
        string $namespace,
        string $group,
        string $key,
        string $baseLocale,
        array $locales,
    ): array {
        $snapshot = [];

        foreach ($locales as $locale) {
            $lookupKey = match (true) {
                $namespace !== '*' => "{$namespace}::{$group}.{$key}",
                $group !== '*' => "{$group}.{$key}",
                default => $key,
            };

            $val = $translator->get($lookupKey, [], $locale, false);
            if (is_string($val) && $val !== '' && $val !== $lookupKey) {
                $snapshot[$locale] = $val;
            }
        }

        if ($namespace === '*' && $group === '*' && ! isset($snapshot[$baseLocale]) && $key !== '') {
            $snapshot[$baseLocale] = $key;
        }

        return $snapshot;
    }

    private function buildPureFileTranslator(string $baseLocale): Translator
    {
        $fileLoader = new FileLoader(new Filesystem, lang_path());

        if (app()->bound('translation.loader')) {
            $activeLoader = app('translation.loader');
            if (method_exists($activeLoader, 'namespaces')) {
                foreach ((array) $activeLoader->namespaces() as $ns => $hint) {
                    if (is_string($ns) && is_string($hint)) {
                        $fileLoader->addNamespace($ns, $hint);
                    }
                }
            }
        }

        return new Translator($fileLoader, $baseLocale);
    }
}
