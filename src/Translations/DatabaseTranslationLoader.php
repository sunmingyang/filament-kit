<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Throwable;

final class DatabaseTranslationLoader implements Loader
{
    public const int DEFAULT_CACHE_TTL_SECONDS = 86400;

    private const string CACHE_PREFIX = 'fk:tl:v1:';

    private const string KNOWN_KEYS_CACHE_KEY = 'fk:tl:v1:known_keys';

    public function __construct(private readonly Loader $inner) {}

    /**
     * @param  string  $locale
     * @param  string  $group
     * @param  string|null  $namespace
     * @return array<string, mixed>
     */
    public function load($locale, $group, $namespace = null): array
    {
        $fileLines = $this->inner->load($locale, $group, $namespace);
        if (! is_array($fileLines)) {
            $fileLines = [];
        }

        $normalizedNamespace = self::normalizeSegment($namespace);
        $normalizedGroup = self::normalizeSegment($group);

        $allLocalesMap = $this->loadCachedGroupMap($normalizedNamespace, $normalizedGroup);
        $localeOverrides = $allLocalesMap[(string) $locale] ?? [];

        if ($localeOverrides === []) {
            return $fileLines;
        }

        if ($normalizedGroup === '*') {
            // JSON lines (`__("包含句号.的中文文案")`): MUST assign directly without Arr::set dot splitting!
            foreach ($localeOverrides as $key => $value) {
                $fileLines[$key] = $value;
            }

            return $fileLines;
        }

        foreach ($localeOverrides as $key => $value) {
            Arr::set($fileLines, $key, $value);
        }

        return $fileLines;
    }

    public function addNamespace($namespace, $hint): void
    {
        $this->inner->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path): void
    {
        $this->inner->addJsonPath($path);
    }

    /**
     * @return array<string, string>
     */
    public function namespaces(): array
    {
        return $this->inner->namespaces();
    }

    public function addPath(string $path): void
    {
        if (method_exists($this->inner, 'addPath')) {
            $this->inner->addPath($path);
        }
    }

    /**
     * @return array<int, string>
     */
    public function paths(): array
    {
        if (method_exists($this->inner, 'paths')) {
            return (array) $this->inner->paths();
        }

        return [];
    }

    /**
     * @return array<int, string>
     */
    public function jsonPaths(): array
    {
        if (method_exists($this->inner, 'jsonPaths')) {
            return (array) $this->inner->jsonPaths();
        }

        return [];
    }

    public function innerLoader(): Loader
    {
        return $this->inner;
    }

    public static function cacheKey(?string $namespace, ?string $group): string
    {
        $ns = self::normalizeSegment($namespace);
        $grp = self::normalizeSegment($group);

        return self::CACHE_PREFIX.sha1($ns.'::'.$grp);
    }

    public static function forgetGroup(?string $namespace, ?string $group): void
    {
        try {
            self::cacheRepository()->forget(self::cacheKey($namespace, $group));
        } catch (Throwable) {
            // Ignore cache unavailability during boot/teardown.
        }
    }

    /**
     * @param  iterable<int, array{namespace: string, group: string}>  $pairs
     */
    public static function forgetGroups(iterable $pairs): void
    {
        $seen = [];

        foreach ($pairs as $pair) {
            $ns = self::normalizeSegment($pair['namespace'] ?? '*');
            $grp = self::normalizeSegment($pair['group'] ?? '*');
            $id = $ns.'::'.$grp;

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            self::forgetGroup($ns, $grp);
        }
    }

    public static function flushAllCaches(): void
    {
        try {
            $cache = self::cacheRepository();
            $knownKeys = $cache->get(self::KNOWN_KEYS_CACHE_KEY, []);

            if (is_array($knownKeys)) {
                foreach (array_keys($knownKeys) as $cacheKey) {
                    if (is_string($cacheKey) && $cacheKey !== '') {
                        $cache->forget($cacheKey);
                    }
                }
            }

            $cache->forget(self::KNOWN_KEYS_CACHE_KEY);

            $pairs = LanguageLine::query()
                ->select(['namespace', 'group'])
                ->distinct()
                ->get();

            foreach ($pairs as $row) {
                $cache->forget(self::cacheKey($row->namespace, $row->group));
            }
        } catch (Throwable) {
            // Gracefully tolerate unmigrated DB or cache teardown.
        }

        try {
            if (app()->bound('translator')) {
                $translator = app('translator');
                if (method_exists($translator, 'setLoaded')) {
                    $translator->setLoaded([]);
                }
            }
        } catch (Throwable) {
            // No-op if translator cannot be reset in current context.
        }
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function loadCachedGroupMap(string $namespace, string $group): array
    {
        $cacheKey = self::cacheKey($namespace, $group);
        $ttl = max(1, (int) config('filament-kit.translations.cache_ttl', self::DEFAULT_CACHE_TTL_SECONDS));

        try {
            $cache = self::cacheRepository();
            $cached = $cache->get($cacheKey);

            if (is_array($cached)) {
                return $cached;
            }

            // Query OUTSIDE silent catch inside remember so an unmigrated table throws BEFORE writing cache!
            $map = $this->queryGroupMapFromDatabase($namespace, $group);
            $cache->put($cacheKey, $map, $ttl);
            $this->recordKnownCacheKey($cache, $cacheKey, $ttl);

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function queryGroupMapFromDatabase(string $namespace, string $group): array
    {
        $rows = LanguageLine::query()
            ->where('namespace', $namespace)
            ->where('group', $group)
            ->get(['key', 'text']);

        $map = [];

        foreach ($rows as $row) {
            $texts = is_array($row->text) ? $row->text : [];

            foreach ($texts as $locale => $value) {
                if (! is_string($locale) || $locale === '' || ! is_string($value) || $value === '') {
                    continue;
                }

                $map[$locale][$row->key] = $value;
            }
        }

        return $map;
    }

    private function recordKnownCacheKey(CacheRepository $cache, string $cacheKey, int $ttl): void
    {
        $known = $cache->get(self::KNOWN_KEYS_CACHE_KEY, []);
        if (! is_array($known)) {
            $known = [];
        }

        if (! isset($known[$cacheKey])) {
            $known[$cacheKey] = true;
            $cache->put(self::KNOWN_KEYS_CACHE_KEY, $known, $ttl);
        }
    }

    private static function cacheRepository(): CacheRepository
    {
        $store = config('filament-kit.translations.cache_store');

        return is_string($store) && trim($store) !== ''
            ? Cache::store(trim($store))
            : Cache::store();
    }

    private static function normalizeSegment(?string $value): string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : '*';
    }
}
