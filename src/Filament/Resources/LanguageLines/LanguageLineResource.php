<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament\Resources\LanguageLines;

use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use Sunmingyang\FilamentKit\Filament\Resources\LanguageLines\Pages\ManageLanguageLines;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;

class LanguageLineResource extends Resource
{
    protected static ?string $model = LanguageLine::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-language';

    protected static ?int $navigationSort = 890;

    protected static ?string $slug = 'translations';

    public static function canAccess(): bool
    {
        return static::canViewAny();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament-kit::kit.translations.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('filament-kit::kit.translations.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament-kit::kit.translations.plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament-kit::kit.translations.navigation_group');
    }

    public static function form(Schema $schema): Schema
    {
        $resolver = app(TranslationSettingsResolver::class);
        $baseLocale = $resolver->baseLocale();
        $locales = $resolver->allLocales();

        $localeInputs = [];
        foreach ($locales as $locale) {
            $localeInputs[] = Textarea::make("text.{$locale}")
                ->label(TranslationSettingsResolver::localeLabel($locale))
                ->rows(2)
                ->helperText(static function (?LanguageLine $record) use ($locale, $baseLocale): ?string {
                    if ($record === null) {
                        return $locale === $baseLocale
                            ? __('filament-kit::kit.translations.form.base_locale_hint')
                            : __('filament-kit::kit.translations.form.human_protect_hint');
                    }

                    if ($locale === $baseLocale) {
                        $snapshot = is_array($record->source) ? ($record->source[$baseLocale] ?? null) : null;

                        return is_string($snapshot) && $snapshot !== ''
                            ? __('filament-kit::kit.translations.form.source_snapshot', ['text' => $snapshot])
                            : __('filament-kit::kit.translations.form.base_locale_hint');
                    }

                    $status = $record->localeStatus($locale, $baseLocale);
                    $provider = is_array($record->translation_meta)
                        ? ($record->translation_meta[$locale]['provider'] ?? null)
                        : null;

                    return match ($status) {
                        LanguageLine::STATUS_HUMAN => __('filament-kit::kit.translations.status_help.human'),
                        LanguageLine::STATUS_STALE => __('filament-kit::kit.translations.status_help.stale'),
                        LanguageLine::STATUS_MACHINE => __('filament-kit::kit.translations.status_help.machine', [
                            'provider' => is_string($provider) && $provider !== '' ? $provider : 'auto',
                        ]),
                        LanguageLine::STATUS_IMPORT => __('filament-kit::kit.translations.status_help.import'),
                        default => __('filament-kit::kit.translations.status_help.missing'),
                    };
                });
        }

        return $schema
            ->columns(1)
            ->components([
                Section::make(__('filament-kit::kit.translations.form.identity_section'))
                    ->compact()
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('namespace')
                                ->label(__('filament-kit::kit.translations.columns.namespace'))
                                ->default('*')
                                ->required()
                                ->maxLength(64)
                                ->disabled(static fn (?LanguageLine $record): bool => $record !== null),
                            TextInput::make('group')
                                ->label(__('filament-kit::kit.translations.columns.group'))
                                ->default('*')
                                ->required()
                                ->maxLength(128)
                                ->disabled(static fn (?LanguageLine $record): bool => $record !== null),
                        ]),
                        Textarea::make('key')
                            ->label(__('filament-kit::kit.translations.columns.key'))
                            ->required()
                            ->rows(2)
                            ->maxLength(500)
                            ->unique(
                                table: 'language_lines',
                                column: 'key',
                                ignoreRecord: true,
                                modifyRuleUsing: static fn (Unique $rule, Get $get): Unique => $rule
                                    ->where('namespace', trim((string) ($get('namespace') ?? '*')) ?: '*')
                                    ->where('group', trim((string) ($get('group') ?? '*')) ?: '*'),
                            )
                            ->disabled(static fn (?LanguageLine $record): bool => $record !== null),
                    ]),

                Section::make(__('filament-kit::kit.translations.form.locales_section'))
                    ->description(__('filament-kit::kit.translations.form.locales_description'))
                    ->compact()
                    ->schema($localeInputs),
            ]);
    }

    public static function table(Table $table): Table
    {
        $resolver = app(TranslationSettingsResolver::class);
        $baseLocale = $resolver->baseLocale();
        $targetLocales = $resolver->targetLocales();

        $columns = [
            TextColumn::make('namespace')
                ->label(__('filament-kit::kit.translations.columns.namespace'))
                ->badge()
                ->color(static fn (string $state): string => $state === '*' ? 'gray' : 'warning')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),

            TextColumn::make('group')
                ->label(__('filament-kit::kit.translations.columns.group'))
                ->badge()
                ->color('gray')
                ->sortable()
                ->searchable(),

            TextColumn::make('key')
                ->label(__('filament-kit::kit.translations.columns.key'))
                ->searchable()
                ->copyable()
                ->limit(45)
                ->tooltip(static fn (?string $state): ?string => $state),

            TextColumn::make("base_text_{$baseLocale}")
                ->label(TranslationSettingsResolver::localeLabel($baseLocale))
                ->state(static fn (LanguageLine $record): string => $record->resolveBaseText($baseLocale))
                ->limit(45)
                ->tooltip(static fn (LanguageLine $record): string => $record->resolveBaseText($baseLocale))
                ->searchable(query: static function (Builder $query, string $search) use ($baseLocale): Builder {
                    if (preg_match('/^[A-Za-z0-9_]+$/', $baseLocale) !== 1) {
                        return $query;
                    }

                    return $query->where(static function (Builder $q) use ($baseLocale, $search): void {
                        $q->where("text->{$baseLocale}", 'like', "%{$search}%")
                            ->orWhere('key', 'like', "%{$search}%");
                    });
                }),
        ];

        foreach ($targetLocales as $locale) {
            $columns[] = TextColumn::make("text.{$locale}")
                ->label(TranslationSettingsResolver::localeLabel($locale))
                ->placeholder('—')
                ->limit(45)
                ->tooltip(static fn (?string $state): ?string => $state)
                ->searchable(query: static function (Builder $query, string $search) use ($locale): Builder {
                    if (preg_match('/^[A-Za-z0-9_]+$/', $locale) !== 1) {
                        return $query;
                    }

                    return $query->where("text->{$locale}", 'like', "%{$search}%");
                });
        }

        $columns[] = TextColumn::make('translation_status_badges')
            ->label(__('filament-kit::kit.translations.columns.status'))
            ->badge()
            ->state(static function (LanguageLine $record) use ($targetLocales, $baseLocale): array {
                $badges = [];
                foreach ($targetLocales as $locale) {
                    $status = $record->localeStatus($locale, $baseLocale);
                    $statusLabel = self::statusBadgeLabel($status);
                    $badges[] = "{$locale} · {$statusLabel}";
                }

                return $badges;
            })
            ->color(static function (string $state): string {
                $missingLabel = self::statusBadgeLabel(LanguageLine::STATUS_MISSING);
                $humanLabel = self::statusBadgeLabel(LanguageLine::STATUS_HUMAN);
                $staleLabel = self::statusBadgeLabel(LanguageLine::STATUS_STALE);
                $importLabel = self::statusBadgeLabel(LanguageLine::STATUS_IMPORT);

                return match (true) {
                    str_ends_with($state, $missingLabel) => 'danger',
                    str_ends_with($state, $humanLabel) => 'success',
                    str_ends_with($state, $staleLabel) => 'warning',
                    str_ends_with($state, $importLabel) => 'gray',
                    default => 'info',
                };
            });

        $targetLocaleOptions = [];
        foreach ($targetLocales as $locale) {
            $targetLocaleOptions[$locale] = TranslationSettingsResolver::localeLabel($locale);
        }

        return $table
            ->columns($columns)
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('namespace')
                    ->label(__('filament-kit::kit.translations.columns.namespace'))
                    ->options(static fn (): array => LanguageLine::namespaceOptions()),

                SelectFilter::make('group')
                    ->label(__('filament-kit::kit.translations.columns.group'))
                    ->options(static fn (): array => LanguageLine::groupOptions())
                    ->searchable(),

                Filter::make('locale_status')
                    ->schema([
                        Select::make('locale')
                            ->label(__('filament-kit::kit.translations.filters.locale'))
                            ->placeholder(__('filament-kit::kit.translations.filters.all_locales'))
                            ->options($targetLocaleOptions),
                        Select::make('status')
                            ->label(__('filament-kit::kit.translations.filters.status'))
                            ->placeholder(__('filament-kit::kit.translations.filters.all_statuses'))
                            ->options([
                                LanguageLine::STATUS_MISSING => __('filament-kit::kit.translations.status.missing'),
                                LanguageLine::STATUS_HUMAN => __('filament-kit::kit.translations.status.human'),
                                LanguageLine::STATUS_MACHINE => __('filament-kit::kit.translations.status.machine'),
                                LanguageLine::STATUS_STALE => __('filament-kit::kit.translations.status.stale'),
                            ]),
                    ])
                    ->query(static function (Builder $query, array $data) use ($targetLocales, $baseLocale): Builder {
                        $selectedStatus = trim((string) ($data['status'] ?? ''));
                        if ($selectedStatus === '') {
                            return $query;
                        }

                        $selectedLocale = trim((string) ($data['locale'] ?? ''));
                        $localesToInspect = ($selectedLocale !== '' && in_array($selectedLocale, $targetLocales, true))
                            ? [$selectedLocale]
                            : $targetLocales;

                        if ($localesToInspect === []) {
                            return $query;
                        }

                        $matchingIds = [];
                        foreach (LanguageLine::query()->select([
                            'id',
                            'namespace',
                            'group',
                            'key',
                            'base_locale',
                            'source',
                            'text',
                            'translation_meta',
                        ])->cursor() as $candidate) {
                            /** @var LanguageLine $candidate */
                            foreach ($localesToInspect as $loc) {
                                if ($candidate->localeStatus($loc, $baseLocale) === $selectedStatus) {
                                    $matchingIds[] = $candidate->id;
                                    break;
                                }
                            }
                        }

                        if ($matchingIds === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $matchingIds);
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->using(static fn (LanguageLine $record, array $data): LanguageLine => $record->saveFromHumanEdit($data, $baseLocale)),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLanguageLines::route('/'),
        ];
    }

    public static function statusBadgeLabel(string $status): string
    {
        return match ($status) {
            LanguageLine::STATUS_MISSING => __('filament-kit::kit.translations.status.missing'),
            LanguageLine::STATUS_HUMAN => __('filament-kit::kit.translations.status.human'),
            LanguageLine::STATUS_STALE => __('filament-kit::kit.translations.status.stale'),
            LanguageLine::STATUS_IMPORT => __('filament-kit::kit.translations.status.import'),
            default => __('filament-kit::kit.translations.status.machine'),
        };
    }
}
