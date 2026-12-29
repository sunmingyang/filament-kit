<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;
use Sunmingyang\FilamentKit\AdminRescue\AdminCredentialRescueService;
use Sunmingyang\FilamentKit\AdminRescue\AdminRescueAuthorization;
use Sunmingyang\FilamentKit\Contracts\ConsoleGuardSettings;
use Sunmingyang\FilamentKit\Contracts\ObservabilitySettings;
use Sunmingyang\FilamentKit\Environment\EnvironmentIndicator;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureConsoleHostIsolation;
use Sunmingyang\FilamentKit\Observability\AttachTraceId;
use Sunmingyang\FilamentKit\Security\ConsoleHostPolicy;
use Sunmingyang\FilamentKit\Security\Listeners\ClearPasskeyMfaSessionState;
use Sunmingyang\FilamentKit\Translations\BatchTranslationService;
use Sunmingyang\FilamentKit\Translations\Commands\ScanTranslationsCommand;
use Sunmingyang\FilamentKit\Translations\Commands\TranslateTranslationsCommand;
use Sunmingyang\FilamentKit\Translations\DatabaseTranslationLoader;
use Sunmingyang\FilamentKit\Translations\Listeners\FlushTranslatorLoadedLines;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Sunmingyang\FilamentKit\Translations\Policies\LanguageLinePolicy;
use Sunmingyang\FilamentKit\Translations\Scanner\TranslationScanner;
use Sunmingyang\FilamentKit\Translations\Support\PlaceholderProtector;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;
use Sunmingyang\FilamentKit\Translations\TranslationDriverManager;

class FilamentKitServiceProvider extends ServiceProvider
{
    public const string VERSION = '0.2.3';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/filament-kit.php', 'filament-kit');

        // 使用 bind 而非 singleton，避免 Octane 长驻进程下缓存陈旧的 DB Settings 或旧沙箱 Config 实例。
        $this->app->bind(ConsoleHostPolicy::class, static fn (Application $app): ConsoleHostPolicy => new ConsoleHostPolicy(
            settings: $app->bound(ConsoleGuardSettings::class) ? $app->make(ConsoleGuardSettings::class) : null,
            allowUnconfiguredHostInLocal: (bool) config('filament-kit.allow_unconfigured_host_in_local', true),
        ));

        $this->app->bind(EnsureConsoleHostIsolation::class, static fn (): EnsureConsoleHostIsolation => new EnsureConsoleHostIsolation);

        $this->app->bind(ClearPasskeyMfaSessionState::class, static fn (Application $app): ClearPasskeyMfaSessionState => new ClearPasskeyMfaSessionState($app));

        $this->app->bind(EnvironmentIndicator::class, static fn (Application $app): EnvironmentIndicator => new EnvironmentIndicator(
            settings: $app->bound(ObservabilitySettings::class) ? $app->make(ObservabilitySettings::class) : null,
        ));

        $this->app->bind(TranslationSettingsResolver::class, static fn (Application $app): TranslationSettingsResolver => new TranslationSettingsResolver($app));

        $this->app->bind(TranslationDriverManager::class, static fn (Application $app): TranslationDriverManager => new TranslationDriverManager(
            settingsResolver: $app->make(TranslationSettingsResolver::class),
            container: $app,
        ));

        $this->app->bind(TranslationScanner::class, static fn (Application $app): TranslationScanner => new TranslationScanner(
            settingsResolver: $app->make(TranslationSettingsResolver::class),
        ));

        $this->app->bind(BatchTranslationService::class, static fn (Application $app): BatchTranslationService => new BatchTranslationService(
            driverManager: $app->make(TranslationDriverManager::class),
            placeholderProtector: $app->make(PlaceholderProtector::class),
            settingsResolver: $app->make(TranslationSettingsResolver::class),
        ));

        $this->app->bind(AdminRescueAuthorization::class, static fn (): AdminRescueAuthorization => new AdminRescueAuthorization);

        $this->app->bind(AdminCredentialRescueService::class, static fn (Application $app): AdminCredentialRescueService => new AdminCredentialRescueService(
            authorization: $app->make(AdminRescueAuthorization::class),
        ));

        if ((bool) config('filament-kit.translations.enabled', true)) {
            $this->app->extend('translation.loader', static function (Loader $loader): Loader {
                return $loader instanceof DatabaseTranslationLoader
                    ? $loader
                    : new DatabaseTranslationLoader($loader);
            });
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'filament-kit');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'filament-kit');

        if ((bool) config('filament-kit.translations.load_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        Gate::policy(LanguageLine::class, LanguageLinePolicy::class);

        $this->commands([
            ScanTranslationsCommand::class,
            TranslateTranslationsCommand::class,
        ]);

        foreach ([RequestReceived::class, TaskReceived::class, TickReceived::class] as $octaneEvent) {
            if (class_exists($octaneEvent)) {
                Event::listen($octaneEvent, FlushTranslatorLoadedLines::class);
                Event::listen($octaneEvent, static function (object $event): void {
                    $sandboxConfig = null;
                    if (property_exists($event, 'sandbox') && $event->sandbox instanceof Application && $event->sandbox->bound('config')) {
                        $resolved = $event->sandbox->make('config');
                        if ($resolved instanceof ConfigRepository) {
                            $sandboxConfig = $resolved;
                        }
                    }

                    EnsureConsoleHostIsolation::resetPasskeyConfig($sandboxConfig);
                    Facade::clearResolvedInstance('config');
                });
            }
        }

        if (class_exists(RequestTerminated::class)) {
            Event::listen(RequestTerminated::class, static function (): void {
                AttachTraceId::resetContext();
                EnsureConsoleHostIsolation::resetPasskeyConfig();
            });
        }

        foreach ([Login::class, Logout::class, CurrentDeviceLogout::class, Failed::class] as $authEvent) {
            Event::listen($authEvent, ClearPasskeyMfaSessionState::class);
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/filament-kit.php' => config_path('filament-kit.php')], 'filament-kit-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'filament-kit-migrations');
            $this->publishes([__DIR__.'/../resources/lang' => lang_path('vendor/filament-kit')], 'filament-kit-translations');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/filament-kit')], 'filament-kit-views');
        }
    }
}
