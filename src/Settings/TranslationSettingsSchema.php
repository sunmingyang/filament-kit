<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Settings;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Sunmingyang\FilamentKit\Translations\Support\PublicEndpointValidator;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;

final class TranslationSettingsSchema
{
    /**
     * @return array<int, Section>
     */
    public static function make(): array
    {
        $trimToNull = static fn (?string $state): ?string => ($trimmed = trim((string) $state)) !== '' ? $trimmed : null;

        $publicUrlRule = static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || trim((string) $value) === '') {
                return;
            }

            if (! PublicEndpointValidator::isSafePublicHttpUrl(trim((string) $value))) {
                $fail(__('filament-kit::kit.translations.settings.invalid_public_url'));
            }
        };

        return [
            Section::make(__('filament-kit::kit.translations.settings.section'))
                ->description(__('filament-kit::kit.translations.settings.description'))
                ->icon('heroicon-o-language')
                ->schema([
                    Grid::make(3)->schema([
                        TextInput::make('translation_base_locale')
                            ->label(__('filament-kit::kit.translations.settings.base_locale'))
                            ->helperText(__('filament-kit::kit.translations.settings.base_locale_help'))
                            ->required()
                            ->maxLength(16)
                            ->regex('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,4})?$/'),
                        TagsInput::make('translation_target_locales')
                            ->label(__('filament-kit::kit.translations.settings.target_locales'))
                            ->helperText(__('filament-kit::kit.translations.settings.target_locales_help'))
                            ->placeholder('en, ko, ja')
                            ->suggestions(['en', 'ko', 'ja', 'zh_TW', 'vi', 'th', 'id', 'es', 'fr', 'de', 'ar', 'hi'])
                            ->dehydrateStateUsing(static fn (?array $state): array => TranslationSettingsResolver::normalizeLocaleList($state ?? [])),
                        Select::make('translation_driver')
                            ->label(__('filament-kit::kit.translations.settings.driver'))
                            ->helperText(__('filament-kit::kit.translations.settings.driver_help'))
                            ->required()
                            ->options([
                                'google' => 'Google Cloud Translation v2',
                                'openai' => 'OpenAI Compatible LLM (GPT / Gemini / Grok / DeepSeek)',
                                'deepl' => 'DeepL API v2',
                            ]),
                    ]),

                    Grid::make(2)->schema([
                        TextInput::make('translation_google_api_key')
                            ->label(__('filament-kit::kit.translations.settings.google_api_key'))
                            ->helperText(__('filament-kit::kit.translations.settings.google_api_key_help'))
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->nullable()
                            ->dehydrateStateUsing($trimToNull),
                        Toggle::make('translation_google_free_fallback')
                            ->label(__('filament-kit::kit.translations.settings.google_free_fallback'))
                            ->helperText(__('filament-kit::kit.translations.settings.google_free_fallback_help')),
                    ]),

                    Grid::make(3)->schema([
                        TextInput::make('translation_openai_base_url')
                            ->label(__('filament-kit::kit.translations.settings.openai_base_url'))
                            ->helperText(__('filament-kit::kit.translations.settings.openai_base_url_help'))
                            ->placeholder('https://api.openai.com/v1')
                            ->maxLength(512)
                            ->nullable()
                            ->dehydrateStateUsing($trimToNull)
                            ->rule($publicUrlRule),
                        TextInput::make('translation_openai_model')
                            ->label(__('filament-kit::kit.translations.settings.openai_model'))
                            ->helperText(__('filament-kit::kit.translations.settings.openai_model_help'))
                            ->placeholder('gpt-4o-mini')
                            ->maxLength(128)
                            ->nullable()
                            ->dehydrateStateUsing($trimToNull),
                        TextInput::make('translation_openai_api_key')
                            ->label(__('filament-kit::kit.translations.settings.openai_api_key'))
                            ->helperText(__('filament-kit::kit.translations.settings.openai_api_key_help'))
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->nullable()
                            ->dehydrateStateUsing($trimToNull),
                    ]),

                    Grid::make(2)->schema([
                        TextInput::make('translation_deepl_base_url')
                            ->label(__('filament-kit::kit.translations.settings.deepl_base_url'))
                            ->helperText(__('filament-kit::kit.translations.settings.deepl_base_url_help'))
                            ->placeholder('https://api-free.deepl.com/v2')
                            ->maxLength(512)
                            ->nullable()
                            ->dehydrateStateUsing($trimToNull)
                            ->rule($publicUrlRule),
                        TextInput::make('translation_deepl_api_key')
                            ->label(__('filament-kit::kit.translations.settings.deepl_api_key'))
                            ->helperText(__('filament-kit::kit.translations.settings.deepl_api_key_help'))
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->nullable()
                            ->dehydrateStateUsing($trimToNull),
                    ]),
                ]),
        ];
    }
}
