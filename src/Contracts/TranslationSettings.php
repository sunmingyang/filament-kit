<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Contracts;

interface TranslationSettings
{
    public function baseLocale(): string;

    /**
     * @return array<int, string>
     */
    public function targetLocales(): array;

    public function defaultDriver(): string;

    public function googleApiKey(): ?string;

    public function allowGoogleFreeFallback(): bool;

    public function openAiBaseUrl(): ?string;

    public function openAiApiKey(): ?string;

    public function openAiModel(): ?string;

    public function deepLApiKey(): ?string;

    public function deepLBaseUrl(): ?string;
}
