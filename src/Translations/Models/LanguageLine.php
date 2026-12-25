<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Sunmingyang\FilamentKit\Translations\DatabaseTranslationLoader;

/**
 * @property int $id
 * @property string $namespace
 * @property string $group
 * @property string $key
 * @property string $base_locale
 * @property array<string, string>|null $source
 * @property array<string, string>|null $text
 * @property array<string, array{origin?: string, provider?: ?string, source_hash?: string, updated_at?: string}>|null $translation_meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LanguageLine extends Model
{
    public const string ORIGIN_HUMAN = 'human';

    public const string ORIGIN_MACHINE = 'machine';

    public const string ORIGIN_IMPORT = 'import';

    public const string STATUS_BASE = 'base';

    public const string STATUS_MISSING = 'missing';

    public const string STATUS_HUMAN = 'human';

    public const string STATUS_MACHINE = 'machine';

    public const string STATUS_STALE = 'stale';

    public const string STATUS_IMPORT = 'import';

    protected $table = 'language_lines';

    protected $fillable = [
        'namespace',
        'group',
        'key',
        'base_locale',
        'source',
        'text',
        'translation_meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => 'array',
            'text' => 'array',
            'translation_meta' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static function (self $line): void {
            DatabaseTranslationLoader::forgetGroup($line->namespace, $line->group);

            if ($line->wasChanged(['namespace', 'group'])) {
                $originalNs = (string) ($line->getOriginal('namespace') ?: '*');
                $originalGroup = (string) ($line->getOriginal('group') ?: '*');
                DatabaseTranslationLoader::forgetGroup($originalNs, $originalGroup);
            }
        });

        static::deleted(static function (self $line): void {
            DatabaseTranslationLoader::forgetGroup($line->namespace, $line->group);
        });
    }

    public function resolveBaseText(?string $fromLocale = null): string
    {
        $locale = $fromLocale ?? ($this->base_locale !== '' ? $this->base_locale : 'zh_CN');
        $text = is_array($this->text) ? $this->text : [];
        $source = is_array($this->source) ? $this->source : [];

        if (isset($text[$locale]) && is_string($text[$locale]) && trim($text[$locale]) !== '') {
            return $text[$locale];
        }

        if (isset($source[$locale]) && is_string($source[$locale]) && trim($source[$locale]) !== '') {
            return $source[$locale];
        }

        if ($this->namespace === '*' && $this->group === '*') {
            return $this->key;
        }

        return '';
    }

    public function computeSourceHash(?string $fromLocale = null): string
    {
        $baseText = $this->resolveBaseText($fromLocale);

        return $baseText !== '' ? sha1($baseText) : '';
    }

    public function getLocaleTranslation(string $locale): string
    {
        $text = is_array($this->text) ? $this->text : [];
        $value = $text[$locale] ?? '';

        return is_string($value) ? $value : '';
    }

    public function getLocaleOrigin(string $locale): ?string
    {
        $meta = is_array($this->translation_meta) ? $this->translation_meta : [];
        $origin = $meta[$locale]['origin'] ?? null;

        return is_string($origin) && $origin !== '' ? $origin : null;
    }

    public function isLocaleHumanProtected(string $locale): bool
    {
        return $this->getLocaleOrigin($locale) === self::ORIGIN_HUMAN;
    }

    public function isLocaleStale(string $locale, ?string $fromLocale = null): bool
    {
        $currentTranslation = trim($this->getLocaleTranslation($locale));
        if ($currentTranslation === '') {
            return false;
        }

        $meta = is_array($this->translation_meta) ? $this->translation_meta : [];
        $recordedHash = (string) ($meta[$locale]['source_hash'] ?? '');
        if ($recordedHash === '') {
            return false;
        }

        $currentHash = $this->computeSourceHash($fromLocale);
        if ($currentHash === '') {
            return false;
        }

        return ! hash_equals($recordedHash, $currentHash);
    }

    public function localeStatus(string $locale, ?string $fromLocale = null): string
    {
        $base = $fromLocale ?? ($this->base_locale !== '' ? $this->base_locale : 'zh_CN');
        if ($locale === $base) {
            return self::STATUS_BASE;
        }

        if (trim($this->getLocaleTranslation($locale)) === '') {
            return self::STATUS_MISSING;
        }

        $origin = $this->getLocaleOrigin($locale);
        if ($origin === self::ORIGIN_HUMAN) {
            return self::STATUS_HUMAN;
        }

        if ($this->isLocaleStale($locale, $base)) {
            return self::STATUS_STALE;
        }

        if ($origin === self::ORIGIN_IMPORT) {
            return self::STATUS_IMPORT;
        }

        return self::STATUS_MACHINE;
    }

    /**
     * Create a new translation line from manual Filament form submission,
     * tagging every non-empty target translation as `human`.
     *
     * @param  array<string, mixed>  $data
     */
    public static function createFromHumanEdit(array $data, string $baseLocale = 'zh_CN'): self
    {
        $namespace = trim((string) ($data['namespace'] ?? '*')) ?: '*';
        $group = trim((string) ($data['group'] ?? '*')) ?: '*';
        $key = (string) ($data['key'] ?? '');
        $incomingText = is_array($data['text'] ?? null) ? $data['text'] : [];

        $cleanText = [];
        foreach ($incomingText as $locale => $value) {
            $strVal = is_string($value) ? trim($value) : '';
            if ($strVal !== '') {
                $cleanText[(string) $locale] = (string) $value;
            }
        }

        if ($namespace === '*' && $group === '*' && ! isset($cleanText[$baseLocale]) && $key !== '') {
            $cleanText[$baseLocale] = $key;
        }

        $source = isset($cleanText[$baseLocale]) ? [$baseLocale => $cleanText[$baseLocale]] : [];
        $line = new self([
            'namespace' => $namespace,
            'group' => $group,
            'key' => $key,
            'base_locale' => $baseLocale,
            'source' => $source,
            'text' => $cleanText,
            'translation_meta' => [],
        ]);

        $baseHash = $line->computeSourceHash($baseLocale);
        $nowIso = now()->toIso8601String();
        $meta = [];

        foreach ($cleanText as $locale => $val) {
            $meta[$locale] = [
                'origin' => self::ORIGIN_HUMAN,
                'provider' => null,
                'source_hash' => $baseHash,
                'updated_at' => $nowIso,
            ];
        }

        $line->translation_meta = $meta;
        $line->save();

        return $line;
    }

    /**
     * Save manual edits from Filament UI: any locale whose value was added or modified
     * by the operator is marked as `origin = "human"`, while untouched machine locales
     * retain their original metadata.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveFromHumanEdit(array $data, ?string $baseLocale = null): self
    {
        $base = $baseLocale ?? ($this->base_locale !== '' ? $this->base_locale : 'zh_CN');
        $existingText = is_array($this->text) ? $this->text : [];
        $existingMeta = is_array($this->translation_meta) ? $this->translation_meta : [];
        $incomingText = is_array($data['text'] ?? null) ? $data['text'] : [];

        $newText = $existingText;
        $changedLocales = [];
        $clearedLocales = [];

        foreach ($incomingText as $locale => $rawVal) {
            $localeKey = (string) $locale;
            $newVal = is_string($rawVal) ? $rawVal : '';
            $oldVal = is_string($existingText[$localeKey] ?? null) ? $existingText[$localeKey] : '';

            if (trim($newVal) === '') {
                unset($newText[$localeKey]);
                if (trim($oldVal) !== '') {
                    $clearedLocales[] = $localeKey;
                }

                continue;
            }

            $newText[$localeKey] = $newVal;
            if ($newVal !== $oldVal) {
                $changedLocales[] = $localeKey;
            }
        }

        $this->text = $newText;
        $newBaseHash = $this->computeSourceHash($base);
        $nowIso = now()->toIso8601String();

        foreach ($clearedLocales as $localeKey) {
            unset($existingMeta[$localeKey]);
        }

        foreach ($changedLocales as $localeKey) {
            $existingMeta[$localeKey] = [
                'origin' => self::ORIGIN_HUMAN,
                'provider' => null,
                'source_hash' => $newBaseHash,
                'updated_at' => $nowIso,
            ];
        }

        $this->translation_meta = $existingMeta;
        $this->save();

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public static function groupOptions(): array
    {
        return static::query()
            ->select('group')
            ->distinct()
            ->orderBy('group')
            ->pluck('group', 'group')
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function namespaceOptions(): array
    {
        return static::query()
            ->select('namespace')
            ->distinct()
            ->orderBy('namespace')
            ->pluck('namespace', 'namespace')
            ->all();
    }
}
