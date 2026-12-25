<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament\Resources\LanguageLines\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Sunmingyang\FilamentKit\Filament\Resources\LanguageLines\LanguageLineResource;
use Sunmingyang\FilamentKit\Translations\BatchTranslationService;
use Sunmingyang\FilamentKit\Translations\DatabaseTranslationLoader;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Sunmingyang\FilamentKit\Translations\Policies\LanguageLinePolicy;
use Sunmingyang\FilamentKit\Translations\Scanner\TranslationScanner;
use Sunmingyang\FilamentKit\Translations\Support\TranslationCsvService;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ManageLanguageLines extends ManageRecords
{
    protected static string $resource = LanguageLineResource::class;

    protected function getHeaderActions(): array
    {
        $resolver = app(TranslationSettingsResolver::class);
        $baseLocale = $resolver->baseLocale();

        return [
            CreateAction::make()
                ->label(__('filament-kit::kit.translations.actions.create'))
                ->modalWidth(Width::ThreeExtraLarge)
                ->using(static fn (array $data): LanguageLine => LanguageLine::createFromHumanEdit($data, $baseLocale)),

            Action::make('scan')
                ->label(__('filament-kit::kit.translations.actions.scan'))
                ->icon('heroicon-o-magnifying-glass')
                ->color('info')
                ->visible(static fn (): bool => LanguageLineResource::canCreate())
                ->requiresConfirmation()
                ->action(function (TranslationScanner $scanner): void {
                    $report = $scanner->scan(fix: true);

                    if ($report->locked) {
                        Notification::make()
                            ->warning()
                            ->title(__('filament-kit::kit.translations.notifications.scan_locked'))
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title(__('filament-kit::kit.translations.notifications.scan_done', [
                            'scanned' => $report->scannedCount,
                            'inserted' => $report->insertedCount,
                        ]))
                        ->send();
                }),

            Action::make('autoTranslate')
                ->label(__('filament-kit::kit.translations.actions.auto_translate'))
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->visible(fn (): bool => $this->canMutateTranslations())
                ->modalWidth(Width::Large)
                ->fillForm(static fn (): array => [
                    'to_locales' => $resolver->targetLocales(),
                    'driver' => $resolver->defaultDriver(),
                    'retranslate_stale' => true,
                    'only_missing' => false,
                    'force_human' => false,
                ])
                ->schema([
                    TagsInput::make('to_locales')
                        ->label(__('filament-kit::kit.translations.settings.target_locales'))
                        ->required()
                        ->suggestions(['en', 'ko', 'ja', 'zh_TW', 'vi', 'th', 'id', 'es', 'fr', 'de', 'ar', 'hi']),
                    Select::make('driver')
                        ->label(__('filament-kit::kit.translations.settings.driver'))
                        ->required()
                        ->options([
                            'google' => 'Google Cloud Translation v2',
                            'openai' => 'OpenAI Compatible LLM',
                            'deepl' => 'DeepL API v2',
                        ]),
                    Toggle::make('retranslate_stale')
                        ->label(__('filament-kit::kit.translations.actions.retranslate_stale_label'))
                        ->helperText(__('filament-kit::kit.translations.actions.retranslate_stale_help')),
                    Toggle::make('only_missing')
                        ->label(__('filament-kit::kit.translations.actions.only_missing_label')),
                    Toggle::make('force_human')
                        ->label(__('filament-kit::kit.translations.actions.force_human_label'))
                        ->helperText(__('filament-kit::kit.translations.actions.force_human_help')),
                ])
                ->action(function (array $data, BatchTranslationService $service) use ($baseLocale): void {
                    $retranslateStale = (bool) ($data['retranslate_stale'] ?? true);
                    $onlyMissing = (bool) ($data['only_missing'] ?? false);

                    // From UI "一键自动翻译缺译": default only translates missing + stale (not billing unchanged machine items!)
                    if (! $retranslateStale && ! $onlyMissing) {
                        $onlyMissing = true;
                    }

                    try {
                        $report = $service->translate(
                            fromLocale: $baseLocale,
                            toLocales: is_array($data['to_locales'] ?? null) ? $data['to_locales'] : null,
                            driverName: is_string($data['driver'] ?? null) ? $data['driver'] : null,
                            onlyMissing: $onlyMissing,
                            retranslateStale: $retranslateStale,
                            forceHuman: (bool) ($data['force_human'] ?? false),
                        );
                    } catch (Throwable $e) {
                        Notification::make()
                            ->danger()
                            ->title(__('filament-kit::kit.translations.notifications.translate_failed'))
                            ->body($e->getMessage())
                            ->send();

                        return;
                    }

                    if ($report->locked) {
                        Notification::make()
                            ->warning()
                            ->title(__('filament-kit::kit.translations.notifications.translate_locked'))
                            ->send();

                        return;
                    }

                    $notification = Notification::make()
                        ->title(__('filament-kit::kit.translations.notifications.translate_done', [
                            'translated' => $report->translatedCount,
                            'skipped_human' => $report->skippedHumanCount,
                            'failed' => $report->placeholderFailureCount,
                        ]));

                    if ($report->placeholderFailureCount > 0) {
                        $notification->warning()->body(implode("\n", array_slice($report->warnings, 0, 3)));
                    } else {
                        $notification->success();
                    }

                    $notification->send();
                }),

            Action::make('exportCsv')
                ->label(__('filament-kit::kit.translations.actions.export_csv'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->action(function (TranslationCsvService $csvService) use ($resolver): StreamedResponse {
                    $namespaceFilter = is_string($this->tableFilters['namespace']['value'] ?? null)
                        ? $this->tableFilters['namespace']['value']
                        : null;
                    $groupFilter = is_string($this->tableFilters['group']['value'] ?? null)
                        ? $this->tableFilters['group']['value']
                        : null;

                    $csv = $csvService->exportCsvString(
                        locales: $resolver->allLocales(),
                        namespace: $namespaceFilter,
                        group: $groupFilter,
                    );

                    $filename = 'translations-'.now()->format('Ymd-His').'.csv';

                    return response()->streamDownload(static function () use ($csv): void {
                        echo $csv;
                    }, $filename, [
                        'Content-Type' => 'text/csv; charset=UTF-8',
                    ]);
                }),

            Action::make('importCsv')
                ->label(__('filament-kit::kit.translations.actions.import_csv'))
                ->icon('heroicon-o-arrow-up-tray')
                ->color('warning')
                ->visible(fn (): bool => $this->canMutateTranslations())
                ->modalWidth(Width::Large)
                ->schema([
                    FileUpload::make('csv_file')
                        ->label(__('filament-kit::kit.translations.actions.csv_file_label'))
                        ->disk('local')
                        ->directory('tmp-translations')
                        ->visibility('private')
                        ->acceptedFileTypes([
                            'text/csv',
                            'text/plain',
                            'application/csv',
                            'application/vnd.ms-excel',
                        ])
                        ->required(),
                    Toggle::make('mark_as_human')
                        ->label(__('filament-kit::kit.translations.actions.import_mark_human'))
                        ->default(true),
                ])
                ->action(function (array $data, TranslationCsvService $csvService) use ($baseLocale): void {
                    $storedPath = is_string($data['csv_file'] ?? null) ? $data['csv_file'] : '';
                    if ($storedPath === '') {
                        return;
                    }

                    $fullPath = Storage::disk('local')->path($storedPath);

                    try {
                        $result = $csvService->importCsvFile(
                            filePath: $fullPath,
                            defaultBaseLocale: $baseLocale,
                            markAsHuman: (bool) ($data['mark_as_human'] ?? true),
                        );

                        Notification::make()
                            ->success()
                            ->title(__('filament-kit::kit.translations.notifications.import_done', [
                                'created' => $result['created'],
                                'updated' => $result['updated'],
                                'skipped' => $result['skipped'],
                            ]))
                            ->send();
                    } finally {
                        Storage::disk('local')->delete($storedPath);
                    }
                }),

            Action::make('flushCache')
                ->label(__('filament-kit::kit.translations.actions.flush_cache'))
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => $this->canMutateTranslations())
                ->requiresConfirmation()
                ->action(function (): void {
                    DatabaseTranslationLoader::flushAllCaches();

                    Notification::make()
                        ->success()
                        ->title(__('filament-kit::kit.translations.notifications.cache_flushed'))
                        ->send();
                }),
        ];
    }

    private function canMutateTranslations(): bool
    {
        $user = Filament::auth()->user();
        if ($user === null) {
            return false;
        }

        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin() === true) {
            return true;
        }

        if (Gate::forUser($user)->allows('create', LanguageLine::class)) {
            return true;
        }

        return $user->can(LanguageLinePolicy::permissionKeyFor('update'));
    }
}
