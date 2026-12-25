<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Sunmingyang\FilamentKit\AdminRescue\AdminCredentialRescueService;
use Sunmingyang\FilamentKit\AdminRescue\AdminRescueAuthorization;
use Sunmingyang\FilamentKit\Filament\Actions\Concerns\InteractsWithAdminRescue;

/**
 * 清空管理员动态口令（TOTP）密钥与恢复码 Action。
 */
class ResetAdminTotpAction extends Action
{
    use InteractsWithAdminRescue;

    protected bool $shouldDisableWhenNotBound = true;

    protected ?Closure $afterResetCallback = null;

    public static function getDefaultName(): ?string
    {
        return 'resetAdminTotp';
    }

    public function disableWhenNotBound(bool $disable = true): static
    {
        $this->shouldDisableWhenNotBound = $disable;

        return $this;
    }

    public function afterReset(?Closure $callback): static
    {
        $this->afterResetCallback = $callback;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(static fn (): string => __('filament-kit::kit.admin_rescue.reset_totp.action'))
            ->icon(Heroicon::OutlinedDevicePhoneMobile)
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (?Model $record): bool => $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_RESET_TOTP))
            ->authorize(fn (?Model $record): bool => $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_RESET_TOTP))
            ->authorizationNotification()
            ->authorizationMessage(static fn (): string => __('filament-kit::kit.admin_rescue.forbidden'))
            ->disabled(fn (?Model $record): bool => $this->shouldDisableWhenNotBound
                && $record !== null
                && ! app(AdminCredentialRescueService::class)->hasTotpEnabled($record))
            ->modalHeading(static fn (): string => __('filament-kit::kit.admin_rescue.reset_totp.heading'))
            ->modalDescription(static function (?Model $record): string {
                if ($record !== null && ! app(AdminCredentialRescueService::class)->hasTotpEnabled($record)) {
                    return __('filament-kit::kit.admin_rescue.reset_totp.not_bound_description');
                }

                return __('filament-kit::kit.admin_rescue.reset_totp.description');
            })
            ->modalSubmitActionLabel(static fn (): string => __('filament-kit::kit.admin_rescue.reset_totp.confirm'))
            ->modalCancelActionLabel(static fn (): string => __('filament-kit::kit.admin_rescue.cancel'))
            ->action(function (?Model $record, Action $action): void {
                if (! $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_RESET_TOTP)) {
                    Notification::make()
                        ->danger()
                        ->title(__('filament-kit::kit.admin_rescue.forbidden'))
                        ->send();

                    $action->cancel();

                    return;
                }

                $result = app(AdminCredentialRescueService::class)->resetTotp(
                    target: $record,
                    actor: $this->resolveRescueActor(),
                    afterReset: $this->afterResetCallback,
                );

                if (! $result->hadTotp) {
                    Notification::make()
                        ->info()
                        ->title(__('filament-kit::kit.admin_rescue.reset_totp.already_empty_title'))
                        ->body(__('filament-kit::kit.admin_rescue.reset_totp.already_empty_body'))
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('filament-kit::kit.admin_rescue.reset_totp.success_title'))
                    ->body(__('filament-kit::kit.admin_rescue.reset_totp.success_body'))
                    ->send();
            });
    }
}
