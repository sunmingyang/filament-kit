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
 * 清空管理员名下全部通行密钥（Passkey）Action。
 *
 * 严格按目标账号的 Eloquent passkeys 关联删除，绝不影响其他管理员或跨模型记录。
 */
class ClearAdminPasskeysAction extends Action
{
    use InteractsWithAdminRescue;

    protected bool $shouldDisableWhenEmpty = true;

    protected ?Closure $afterClearCallback = null;

    public static function getDefaultName(): ?string
    {
        return 'clearAdminPasskeys';
    }

    public function disableWhenEmpty(bool $disable = true): static
    {
        $this->shouldDisableWhenEmpty = $disable;

        return $this;
    }

    public function afterClear(?Closure $callback): static
    {
        $this->afterClearCallback = $callback;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(static fn (): string => __('filament-kit::kit.admin_rescue.clear_passkeys.action'))
            ->icon(Heroicon::OutlinedFingerPrint)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (?Model $record): bool => $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS))
            ->authorize(fn (?Model $record): bool => $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS))
            ->authorizationNotification()
            ->authorizationMessage(static fn (): string => __('filament-kit::kit.admin_rescue.forbidden'))
            ->disabled(fn (?Model $record): bool => $this->shouldDisableWhenEmpty
                && $record !== null
                && app(AdminCredentialRescueService::class)->countPasskeys($record) === 0)
            ->modalHeading(static fn (): string => __('filament-kit::kit.admin_rescue.clear_passkeys.heading'))
            ->modalDescription(static function (?Model $record): string {
                if ($record === null) {
                    return __('filament-kit::kit.admin_rescue.clear_passkeys.empty_description');
                }

                $count = app(AdminCredentialRescueService::class)->countPasskeys($record);

                if ($count === 0) {
                    return __('filament-kit::kit.admin_rescue.clear_passkeys.empty_description');
                }

                return __('filament-kit::kit.admin_rescue.clear_passkeys.description', ['count' => $count]);
            })
            ->modalSubmitActionLabel(static fn (): string => __('filament-kit::kit.admin_rescue.clear_passkeys.confirm'))
            ->modalCancelActionLabel(static fn (): string => __('filament-kit::kit.admin_rescue.cancel'))
            ->action(function (?Model $record, Action $action): void {
                if (! $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS)) {
                    Notification::make()
                        ->danger()
                        ->title(__('filament-kit::kit.admin_rescue.forbidden'))
                        ->send();

                    $action->cancel();

                    return;
                }

                $result = app(AdminCredentialRescueService::class)->clearPasskeys(
                    target: $record,
                    actor: $this->resolveRescueActor(),
                    afterClear: $this->afterClearCallback,
                );

                if ($result->deletedCount === 0) {
                    Notification::make()
                        ->info()
                        ->title(__('filament-kit::kit.admin_rescue.clear_passkeys.already_empty_title'))
                        ->body(__('filament-kit::kit.admin_rescue.clear_passkeys.already_empty_body'))
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('filament-kit::kit.admin_rescue.clear_passkeys.success_title'))
                    ->body(__('filament-kit::kit.admin_rescue.clear_passkeys.success_body', ['count' => $result->deletedCount]))
                    ->send();
            });
    }
}
