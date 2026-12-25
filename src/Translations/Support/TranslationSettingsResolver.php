<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Support;

use Illuminate\Contracts\Container\Container;
use Sunmingyang\FilamentKit\Contracts\TranslationSettings;
use Throwable;

final class TranslationSettingsResolver
{
    public function __construct(private readonly ?Container $container = null) {}

    public function settings(): ?TranslationSettings
    {
        $app = $this->container ?? app();

        if (! $app->bound(TranslationSettings::class)) {
            return null;
        }

        try {
            $resolved = $app->make(TranslationSettings::class);

            return $resolved instanceof TranslationSettings ? $resolved : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function baseLocale(): string
    {
        try {
            $fromSettings = trim((string) ($this->settings()?->baseLocale() ?? ''));
            if ($fromSettings !== '') {
                return $fromSettings;
            }
        } catch (Throwable) {
            // Fall back before settings table is migrated.
        }

        $fallback = trim((string) config('filament-kit.translations.base_locale', 'zh_CN'));

        return $fallback !== '' ? $fallback : 'zh_CN';
    }

    /**
     * @return array<int, string>
     */
    public function targetLocales(): array
    {
        $base = $this->baseLocale();
        $raw = null;

        try {
            $raw = $this->settings()?->targetLocales();
        } catch (Throwable) {
            $raw = null;
        }

        if (! is_array($raw)) {
            $raw = (array) config('filament-kit.translations.target_locales', ['en']);
        }

        return self::normalizeLocaleList($raw, excludeLocale: $base);
    }

    /**
     * All active locales with base locale first.
     *
     * @return array<int, string>
     */
    public function allLocales(): array
    {
        $base = $this->baseLocale();

        return array_values(array_unique([$base, ...$this->targetLocales()]));
    }

    public function defaultDriver(): string
    {
        try {
            $driver = strtolower(trim((string) ($this->settings()?->defaultDriver() ?? '')));
            if ($driver !== '') {
                return $driver;
            }
        } catch (Throwable) {
            // Fall back before settings table is migrated.
        }

        return strtolower(trim((string) config('filament-kit.translations.default_driver', 'google'))) ?: 'google';
    }

    /**
     * @param  array<int, mixed>  $locales
     * @return array<int, string>
     */
    public static function normalizeLocaleList(array $locales, ?string $excludeLocale = null): array
    {
        $normalized = [];

        foreach ($locales as $locale) {
            $code = trim((string) $locale);
            if ($code === '' || preg_match('/^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,4})?$/', $code) !== 1) {
                continue;
            }

            $code = str_replace('-', '_', $code);
            if ($excludeLocale !== null && $code === $excludeLocale) {
                continue;
            }

            if (! in_array($code, $normalized, true)) {
                $normalized[] = $code;
            }
        }

        return $normalized;
    }

    public static function localeLabel(string $locale): string
    {
        $labels = [
            'zh_CN' => '简体中文 (zh_CN)',
            'zh_TW' => '繁體中文 (zh_TW)',
            'en' => 'English (en)',
            'ko' => '한국어 (ko)',
            'ja' => '日本語 (ja)',
            'vi' => 'Tiếng Việt (vi)',
            'th' => 'ไทย (th)',
            'id' => 'Bahasa Indonesia (id)',
            'ms' => 'Bahasa Melayu (ms)',
            'es' => 'Español (es)',
            'pt_BR' => 'Português (pt_BR)',
            'fr' => 'Français (fr)',
            'de' => 'Deutsch (de)',
            'ru' => 'Русский (ru)',
            'ar' => 'العربية (ar)',
            'hi' => 'हिन्दी (hi)',
        ];

        return $labels[$locale] ?? $locale;
    }
}
