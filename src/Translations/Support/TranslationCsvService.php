<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Support;

use Illuminate\Support\Facades\DB;
use Sunmingyang\FilamentKit\Translations\DatabaseTranslationLoader;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;

final class TranslationCsvService
{
    /**
     * @param  array<int, string>  $locales
     */
    public function exportCsvString(array $locales, ?string $namespace = null, ?string $group = null): string
    {
        $query = LanguageLine::query()
            ->orderBy('namespace')
            ->orderBy('group')
            ->orderBy('key');

        if ($namespace !== null && $namespace !== '') {
            $query->where('namespace', $namespace);
        }

        if ($group !== null && $group !== '') {
            $query->where('group', $group);
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        // UTF-8 BOM so Excel opens Chinese/Korean/Japanese characters cleanly without mojibake.
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['namespace', 'group', 'key', 'base_locale', ...$locales]);

        foreach ($query->cursor() as $line) {
            /** @var LanguageLine $line */
            $row = [
                $line->namespace,
                $line->group,
                $line->key,
                $line->base_locale,
            ];

            foreach ($locales as $locale) {
                $val = $locale === $line->base_locale
                    ? $line->resolveBaseText($locale)
                    : $line->getLocaleTranslation($locale);
                $row[] = self::escapeCsvFormula($val);
            }

            fputcsv($stream, $row);
        }

        rewind($stream);
        $contents = (string) stream_get_contents($stream);
        fclose($stream);

        return $contents;
    }

    /**
     * Import translations from a CSV file path. Empty cells never wipe existing values.
     *
     * @return array{updated: int, created: int, skipped: int}
     */
    public function importCsvFile(string $filePath, string $defaultBaseLocale = 'zh_CN', bool $markAsHuman = true): array
    {
        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            return ['updated' => 0, 'created' => 0, 'skipped' => 0];
        }

        $updated = 0;
        $created = 0;
        $skipped = 0;
        $affectedGroups = [];

        try {
            $header = fgetcsv($handle);
            if (! is_array($header) || $header === []) {
                return ['updated' => 0, 'created' => 0, 'skipped' => 0];
            }

            // Strip UTF-8 BOM from first header cell if present
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
            $header = array_map(static fn ($col): string => trim((string) $col), $header);

            $reservedColumns = ['id', 'namespace', 'group', 'key', 'base_locale'];
            $colIndex = array_flip($header);

            if (! isset($colIndex['key'])) {
                return ['updated' => 0, 'created' => 0, 'skipped' => 0];
            }

            $localeColumns = [];
            foreach ($header as $idx => $colName) {
                if (
                    $colName !== ''
                    && ! in_array($colName, $reservedColumns, true)
                    && preg_match('/^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,4})?$/', $colName) === 1
                ) {
                    $localeColumns[$idx] = str_replace('-', '_', $colName);
                }
            }

            $rows = [];
            while (($row = fgetcsv($handle)) !== false) {
                if (! is_array($row) || $row === [null]) {
                    continue;
                }
                $rows[] = $row;
            }

            $origin = $markAsHuman ? LanguageLine::ORIGIN_HUMAN : LanguageLine::ORIGIN_IMPORT;
            $nowIso = now()->toIso8601String();

            DB::transaction(static function () use (
                $rows,
                $colIndex,
                $localeColumns,
                $defaultBaseLocale,
                $origin,
                $nowIso,
                &$updated,
                &$created,
                &$skipped,
                &$affectedGroups,
            ): void {
                foreach ($rows as $row) {
                    $namespace = trim((string) ($row[$colIndex['namespace'] ?? -1] ?? '*')) ?: '*';
                    $group = trim((string) ($row[$colIndex['group'] ?? -1] ?? '*')) ?: '*';
                    $key = (string) ($row[$colIndex['key']] ?? '');
                    $baseLocale = trim((string) ($row[$colIndex['base_locale'] ?? -1] ?? $defaultBaseLocale)) ?: $defaultBaseLocale;

                    if (trim($key) === '' || mb_strlen($key) > 500) {
                        $skipped++;

                        continue;
                    }

                    $incoming = [];
                    foreach ($localeColumns as $idx => $locale) {
                        $cell = isset($row[$idx]) ? self::unescapeCsvFormula((string) $row[$idx]) : '';
                        if (trim($cell) !== '') {
                            $incoming[$locale] = $cell;
                        }
                    }

                    if ($incoming === []) {
                        $skipped++;

                        continue;
                    }

                    /** @var LanguageLine|null $existing */
                    $existing = LanguageLine::query()
                        ->where('namespace', $namespace)
                        ->where('group', $group)
                        ->where('key', $key)
                        ->first();

                    if ($existing === null) {
                        $source = isset($incoming[$baseLocale])
                            ? [$baseLocale => $incoming[$baseLocale]]
                            : ($namespace === '*' && $group === '*' ? [$baseLocale => $key] : []);

                        $line = new LanguageLine([
                            'namespace' => $namespace,
                            'group' => $group,
                            'key' => $key,
                            'base_locale' => $baseLocale,
                            'source' => $source,
                            'text' => $incoming,
                            'translation_meta' => [],
                        ]);

                        $baseHash = $line->computeSourceHash($baseLocale);
                        $meta = [];
                        foreach ($incoming as $loc => $_) {
                            $meta[$loc] = [
                                'origin' => $origin,
                                'provider' => null,
                                'source_hash' => $baseHash,
                                'updated_at' => $nowIso,
                            ];
                        }

                        $line->translation_meta = $meta;
                        $line->saveQuietly();
                        $created++;
                        $affectedGroups[] = ['namespace' => $namespace, 'group' => $group];

                        continue;
                    }

                    $textMap = is_array($existing->text) ? $existing->text : [];
                    $metaMap = is_array($existing->translation_meta) ? $existing->translation_meta : [];
                    $changedLocales = [];

                    foreach ($incoming as $loc => $val) {
                        if (($textMap[$loc] ?? null) !== $val) {
                            $textMap[$loc] = $val;
                            $changedLocales[] = $loc;
                        }
                    }

                    if ($changedLocales === []) {
                        $skipped++;

                        continue;
                    }

                    $existing->text = $textMap;
                    $baseHash = $existing->computeSourceHash($existing->base_locale ?: $baseLocale);
                    foreach ($changedLocales as $loc) {
                        $metaMap[$loc] = [
                            'origin' => $origin,
                            'provider' => null,
                            'source_hash' => $baseHash,
                            'updated_at' => $nowIso,
                        ];
                    }

                    $existing->translation_meta = $metaMap;
                    $existing->saveQuietly();
                    $updated++;
                    $affectedGroups[] = ['namespace' => $namespace, 'group' => $group];
                }
            });
        } finally {
            fclose($handle);
        }

        if ($affectedGroups !== []) {
            DatabaseTranslationLoader::forgetGroups($affectedGroups);
        }

        return ['updated' => $updated, 'created' => $created, 'skipped' => $skipped];
    }

    /**
     * Prevent CSV spreadsheet formula injection (=, +, -, @) while round-tripping cleanly.
     */
    private static function escapeCsvFormula(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private static function unescapeCsvFormula(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === "'" && in_array($value[1], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return substr($value, 1);
        }

        return $value;
    }
}
