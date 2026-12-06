<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Settings;

use DateTimeInterface;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Carbon;

final class ConsoleSettingsSchema
{
    /**
     * @param  callable(): ?DateTimeInterface|null  $telescopeEnabledUntilResolver
     * @return array<int, Section>
     */
    public static function make(?callable $telescopeEnabledUntilResolver = null): array
    {
        return [
            Section::make(__('filament-kit::kit.settings.security_section'))
                ->description(__('filament-kit::kit.settings.security_description'))
                ->icon('heroicon-o-shield-check')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('entry_path')
                            ->label(__('filament-kit::kit.settings.entry_path'))
                            ->helperText(__('filament-kit::kit.settings.entry_path_help'))
                            ->required()
                            ->regex('/^[A-Za-z0-9][A-Za-z0-9_-]{1,63}$/'),
                        TextInput::make('allowed_host')
                            ->label(__('filament-kit::kit.settings.allowed_host'))
                            ->helperText(__('filament-kit::kit.settings.allowed_host_help'))
                            ->placeholder('admin.example.com'),
                        Toggle::make('require_mfa')
                            ->label(__('filament-kit::kit.settings.require_mfa'))
                            ->helperText(__('filament-kit::kit.settings.require_mfa_help')),
                    ]),
                ]),

            Section::make(__('filament-kit::kit.settings.observability_section'))
                ->description(__('filament-kit::kit.settings.observability_description'))
                ->icon('heroicon-o-eye')
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('environment_indicator_enabled')
                            ->label(__('filament-kit::kit.settings.environment_indicator_enabled'))
                            ->helperText(__('filament-kit::kit.settings.environment_indicator_enabled_help')),
                        Placeholder::make('telescope_window_status')
                            ->label(__('filament-kit::kit.settings.telescope_window_status'))
                            ->content(static function () use ($telescopeEnabledUntilResolver): string {
                                $until = $telescopeEnabledUntilResolver !== null ? $telescopeEnabledUntilResolver() : null;
                                if (! $until instanceof DateTimeInterface || Carbon::instance($until)->isPast()) {
                                    return __('filament-kit::kit.settings.telescope_closed');
                                }

                                return __('filament-kit::kit.settings.telescope_open_until', [
                                    'time' => Carbon::instance($until)->format('Y-m-d H:i:s'),
                                ]);
                            }),
                    ]),
                ]),
        ];
    }
}
