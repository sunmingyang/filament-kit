<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestTerminated;
use Sunmingyang\FilamentKit\Contracts\ConsoleGuardSettings;
use Sunmingyang\FilamentKit\Contracts\ObservabilitySettings;
use Sunmingyang\FilamentKit\Environment\EnvironmentIndicator;
use Sunmingyang\FilamentKit\Observability\AttachTraceId;
use Sunmingyang\FilamentKit\Security\ConsoleHostPolicy;

class FilamentKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/filament-kit.php', 'filament-kit');

        // 使用 bind 而非 singleton，避免 Octane 长驻进程下缓存陈旧的 DB Settings 实例。
        $this->app->bind(ConsoleHostPolicy::class, static fn (Application $app): ConsoleHostPolicy => new ConsoleHostPolicy(
            settings: $app->bound(ConsoleGuardSettings::class) ? $app->make(ConsoleGuardSettings::class) : null,
            allowUnconfiguredHostInLocal: (bool) config('filament-kit.allow_unconfigured_host_in_local', true),
        ));

        $this->app->bind(EnvironmentIndicator::class, static fn (Application $app): EnvironmentIndicator => new EnvironmentIndicator(
            settings: $app->bound(ObservabilitySettings::class) ? $app->make(ObservabilitySettings::class) : null,
        ));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'filament-kit');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'filament-kit');

        if (class_exists(RequestTerminated::class)) {
            Event::listen(RequestTerminated::class, static function (): void {
                AttachTraceId::resetContext();
            });
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/filament-kit.php' => config_path('filament-kit.php')], 'filament-kit-config');
            $this->publishes([__DIR__.'/../resources/lang' => lang_path('vendor/filament-kit')], 'filament-kit-translations');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/filament-kit')], 'filament-kit-views');
        }
    }
}
