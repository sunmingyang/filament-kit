<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Sunmingyang\FilamentKit\AdminRescue\AdminCredentialRescueService;
use Sunmingyang\FilamentKit\AdminRescue\AdminRescueAuthorization;
use Sunmingyang\FilamentKit\AdminRescue\PasswordResetResult;
use Sunmingyang\FilamentKit\Filament\Actions\Concerns\InteractsWithAdminRescue;

/**
 * 管理员登录密码重置 Action（支持随机生成阅后即焚展示或手动指定新密码）。
 *
 * 同时兼容 Filament 表格 recordActions() 与详情/编辑页 getHeaderActions()。
 */
class ResetAdminPasswordAction extends Action
{
    use InteractsWithAdminRescue;

    protected ?bool $shouldClearDatabaseSessions = null;

    protected ?Closure $afterResetCallback = null;

    /**
     * 仅在当前请求内存暂存随机生成结果用于弹窗一次性展示，不持久化到 Livewire 状态或数据库。
     */
    protected ?PasswordResetResult $lastResetResult = null;

    public static function getDefaultName(): ?string
    {
        return 'resetAdminPassword';
    }

    public function clearDatabaseSessions(?bool $clear = true): static
    {
        $this->shouldClearDatabaseSessions = $clear;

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
            ->label(static fn (): string => __('filament-kit::kit.admin_rescue.reset_password.action'))
            ->icon(Heroicon::OutlinedKey)
            ->color('warning')
            ->visible(fn (?Model $record): bool => $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_RESET_PASSWORD))
            ->authorize(fn (?Model $record): bool => $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_RESET_PASSWORD))
            ->authorizationNotification()
            ->authorizationMessage(static fn (): string => __('filament-kit::kit.admin_rescue.forbidden'))
            ->mountUsing(function (): void {
                $this->lastResetResult = null;
            })
            ->modalHeading(fn (): string => $this->lastResetResult === null
                ? __('filament-kit::kit.admin_rescue.reset_password.heading')
                : __('filament-kit::kit.admin_rescue.reset_password.result_heading'))
            ->modalDescription(fn (): ?string => $this->lastResetResult === null
                ? __('filament-kit::kit.admin_rescue.reset_password.description')
                : null)
            ->schema(function (): array {
                if ($this->lastResetResult !== null) {
                    return [];
                }

                $minLength = max(1, (int) config('filament-kit.admin_rescue.min_password_length', 12));

                return [
                    Radio::make('password_mode')
                        ->label(__('filament-kit::kit.admin_rescue.reset_password.mode_label'))
                        ->options([
                            AdminCredentialRescueService::MODE_GENERATED => __('filament-kit::kit.admin_rescue.reset_password.mode_generated'),
                            AdminCredentialRescueService::MODE_MANUAL => __('filament-kit::kit.admin_rescue.reset_password.mode_manual'),
                        ])
                        ->default(AdminCredentialRescueService::MODE_GENERATED)
                        ->required()
                        ->live()
                        ->columnSpanFull(),
                    TextInput::make('new_password')
                        ->label(__('filament-kit::kit.admin_rescue.reset_password.new_password_label'))
                        ->password()
                        ->revealable()
                        ->minLength($minLength)
                        ->helperText(__('filament-kit::kit.admin_rescue.reset_password.new_password_help', ['min' => $minLength]))
                        ->visible(static fn (Get $get): bool => $get('password_mode') === AdminCredentialRescueService::MODE_MANUAL)
                        ->required(static fn (Get $get): bool => $get('password_mode') === AdminCredentialRescueService::MODE_MANUAL)
                        ->columnSpanFull(),
                    TextInput::make('new_password_confirmation')
                        ->label(__('filament-kit::kit.admin_rescue.reset_password.confirm_password_label'))
                        ->password()
                        ->revealable()
                        ->same('new_password')
                        ->visible(static fn (Get $get): bool => $get('password_mode') === AdminCredentialRescueService::MODE_MANUAL)
                        ->required(static fn (Get $get): bool => $get('password_mode') === AdminCredentialRescueService::MODE_MANUAL)
                        ->columnSpanFull(),
                ];
            })
            ->modalContent(fn (): ?View => $this->lastResetResult === null
                ? null
                : view('filament-kit::components.admin-rescue-password-result', [
                    'result' => $this->lastResetResult,
                ]))
            ->modalSubmitAction(fn (Action $action): Action|false => $this->lastResetResult === null ? $action : false)
            ->modalSubmitActionLabel(static fn (): string => __('filament-kit::kit.admin_rescue.reset_password.confirm'))
            ->modalCancelActionLabel(fn (): string => $this->lastResetResult === null
                ? __('filament-kit::kit.admin_rescue.cancel')
                : __('filament-kit::kit.admin_rescue.close'))
            ->action(function (array $data, ?Model $record, Action $action): void {
                // 后端执行入口二次硬校验，防止伪造 Livewire 请求绕过前端按钮隐藏。
                if (! $this->isAuthorizedForRescue($record, AdminRescueAuthorization::ACTION_RESET_PASSWORD)) {
                    Notification::make()
                        ->danger()
                        ->title(__('filament-kit::kit.admin_rescue.forbidden'))
                        ->send();

                    $action->cancel();

                    return;
                }

                $mode = (string) ($data['password_mode'] ?? AdminCredentialRescueService::MODE_GENERATED);
                $plainPassword = $mode === AdminCredentialRescueService::MODE_MANUAL
                    ? (string) ($data['new_password'] ?? '')
                    : null;

                try {
                    $result = app(AdminCredentialRescueService::class)->resetPassword(
                        target: $record,
                        plainPassword: $plainPassword,
                        actor: $this->resolveRescueActor(),
                        afterReset: $this->afterResetCallback,
                        clearSessions: $this->shouldClearDatabaseSessions,
                    );
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('filament-kit::kit.admin_rescue.reset_password.invalid_password'))
                        ->body($exception->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                if ($result->mode === AdminCredentialRescueService::MODE_GENERATED) {
                    $this->lastResetResult = $result;

                    Notification::make()
                        ->success()
                        ->title(__('filament-kit::kit.admin_rescue.reset_password.success_title'))
                        ->body(__('filament-kit::kit.admin_rescue.reset_password.success_generated_body'))
                        ->send();

                    // 保持弹窗打开以展示一次性新密码与复制按钮。
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('filament-kit::kit.admin_rescue.reset_password.success_title'))
                    ->body(__('filament-kit::kit.admin_rescue.reset_password.success_manual_body'))
                    ->send();
            });
    }
}
