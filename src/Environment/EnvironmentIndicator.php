<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Environment;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PDOException;
use Sunmingyang\FilamentKit\Contracts\ObservabilitySettings;

final class EnvironmentIndicator
{
    public function __construct(
        private readonly ?ObservabilitySettings $settings = null,
    ) {}

    /**
     * @param  bool|Closure(): bool|null  $enabledOverride
     * @param  array<int, string>  $showFrameIn
     * @return array{enabled: bool, show_frame: bool, environment: string, label: string, badge_color: string, title_prefix: string, tone: string, known_prefixes: array<int, string>}
     */
    public function current(bool|Closure|null $enabledOverride = null, array $showFrameIn = ['production', 'staging']): array
    {
        return $this->resolve((string) app()->environment(), $enabledOverride, $showFrameIn);
    }

    /**
     * @param  bool|Closure(): bool|null  $enabledOverride
     * @param  array<int, string>  $showFrameIn
     * @return array{enabled: bool, show_frame: bool, environment: string, label: string, badge_color: string, title_prefix: string, tone: string, known_prefixes: array<int, string>}
     */
    public function resolve(
        string $environment,
        bool|Closure|null $enabledOverride = null,
        array $showFrameIn = ['production', 'staging'],
    ): array {
        $normalized = Str::of($environment)->trim()->lower()->value();

        $config = match ($normalized) {
            'local' => ['environment' => 'local', 'label' => __('filament-kit::kit.env.local'), 'badge_color' => 'success', 'tone' => 'local'],
            'staging', 'testing' => ['environment' => 'staging', 'label' => __('filament-kit::kit.env.staging'), 'badge_color' => 'warning', 'tone' => 'staging'],
            'production' => ['environment' => 'production', 'label' => __('filament-kit::kit.env.production'), 'badge_color' => 'danger', 'tone' => 'production'],
            default => ['environment' => $normalized === '' ? 'unknown' : $normalized, 'label' => Str::upper($normalized === '' ? 'unknown' : $normalized), 'badge_color' => 'gray', 'tone' => 'unknown'],
        };

        $enabled = $this->resolveEnabled($enabledOverride);

        $knownPrefixes = array_values(array_unique([
            '['.__('filament-kit::kit.env.local', [], 'zh_CN').']',
            '['.__('filament-kit::kit.env.staging', [], 'zh_CN').']',
            '['.__('filament-kit::kit.env.production', [], 'zh_CN').']',
            '['.__('filament-kit::kit.env.local', [], 'en').']',
            '['.__('filament-kit::kit.env.staging', [], 'en').']',
            '['.__('filament-kit::kit.env.production', [], 'en').']',
            '['.$config['label'].']',
        ]));

        return [
            'enabled' => $enabled,
            'show_frame' => $enabled && in_array($config['tone'], $showFrameIn, true),
            ...$config,
            'title_prefix' => '['.$config['label'].']',
            'known_prefixes' => $knownPrefixes,
        ];
    }

    private function resolveEnabled(bool|Closure|null $enabledOverride): bool
    {
        if (is_bool($enabledOverride)) {
            return $enabledOverride;
        }
        if ($enabledOverride instanceof Closure) {
            return (bool) $enabledOverride();
        }
        if ($this->settings === null) {
            return true;
        }

        try {
            return $this->settings->isEnvironmentIndicatorEnabled();
        } catch (QueryException|PDOException) {
            return true;
        }
    }
}
