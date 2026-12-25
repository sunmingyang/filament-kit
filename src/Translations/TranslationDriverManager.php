<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Sunmingyang\FilamentKit\Translations\Contracts\TranslationDriver;
use Sunmingyang\FilamentKit\Translations\Drivers\DeepLTranslationDriver;
use Sunmingyang\FilamentKit\Translations\Drivers\FakeTranslationDriver;
use Sunmingyang\FilamentKit\Translations\Drivers\GoogleTranslateDriver;
use Sunmingyang\FilamentKit\Translations\Drivers\OpenAiCompatibleDriver;
use Sunmingyang\FilamentKit\Translations\Support\TranslationSettingsResolver;

final class TranslationDriverManager
{
    public function __construct(
        private readonly TranslationSettingsResolver $settingsResolver,
        private readonly ?Container $container = null,
    ) {}

    public function driver(?string $name = null): TranslationDriver
    {
        $resolvedName = strtolower(trim((string) ($name ?? '')));
        if ($resolvedName === '') {
            $resolvedName = $this->settingsResolver->defaultDriver();
        }

        $settings = $this->settingsResolver->settings();
        $app = $this->container ?? app();

        return match ($resolvedName) {
            'google' => $app->bound(GoogleTranslateDriver::class)
                ? $app->make(GoogleTranslateDriver::class)
                : new GoogleTranslateDriver(
                    apiKey: $settings?->googleApiKey(),
                    allowFreeFallback: $settings?->allowGoogleFreeFallback() ?? false,
                ),
            'openai', 'llm' => $app->bound(OpenAiCompatibleDriver::class)
                ? $app->make(OpenAiCompatibleDriver::class)
                : new OpenAiCompatibleDriver(
                    apiKey: $settings?->openAiApiKey(),
                    baseUrl: $settings?->openAiBaseUrl(),
                    model: $settings?->openAiModel(),
                ),
            'deepl' => $app->bound(DeepLTranslationDriver::class)
                ? $app->make(DeepLTranslationDriver::class)
                : new DeepLTranslationDriver(
                    apiKey: $settings?->deepLApiKey(),
                    baseUrl: $settings?->deepLBaseUrl(),
                ),
            'fake' => $app->bound(FakeTranslationDriver::class)
                ? $app->make(FakeTranslationDriver::class)
                : new FakeTranslationDriver,
            default => throw new InvalidArgumentException("Unsupported translation driver [{$resolvedName}]."),
        };
    }
}
