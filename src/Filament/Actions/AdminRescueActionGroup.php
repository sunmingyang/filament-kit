<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;

/**
 * 一键挂载「重置登录密码 / 清空动态口令（TOTP）/ 清空通行密钥（Passkey）」的组合按钮工厂。
 */
final class AdminRescueActionGroup
{
    /**
     * 创建可直接放入 Table::recordActions() 或 Page::getHeaderActions() 的下拉操作组。
     */
    public static function make(
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
        ?bool $clearDatabaseSessions = null,
        bool $disableTotpWhenNotBound = true,
        bool $disablePasskeysWhenEmpty = true,
        ?Closure $afterPasswordReset = null,
        ?Closure $afterTotpReset = null,
        ?Closure $afterPasskeysClear = null,
    ): ActionGroup {
        return ActionGroup::make(self::actions(
            authorizeUsing: $authorizeUsing,
            allowSelf: $allowSelf,
            clearDatabaseSessions: $clearDatabaseSessions,
            disableTotpWhenNotBound: $disableTotpWhenNotBound,
            disablePasskeysWhenEmpty: $disablePasskeysWhenEmpty,
            afterPasswordReset: $afterPasswordReset,
            afterTotpReset: $afterTotpReset,
            afterPasskeysClear: $afterPasskeysClear,
        ))
            ->label(static fn (): string => __('filament-kit::kit.admin_rescue.group_label'))
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('warning');
    }

    /**
     * 返回平铺的三个独立救急 Action，便于直接展开在详情页 Header 或自定义分组中。
     *
     * @return list<Action>
     */
    public static function actions(
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
        ?bool $clearDatabaseSessions = null,
        bool $disableTotpWhenNotBound = true,
        bool $disablePasskeysWhenEmpty = true,
        ?Closure $afterPasswordReset = null,
        ?Closure $afterTotpReset = null,
        ?Closure $afterPasskeysClear = null,
    ): array {
        $passwordAction = ResetAdminPasswordAction::make()
            ->authorizeUsing($authorizeUsing)
            ->clearDatabaseSessions($clearDatabaseSessions)
            ->afterReset($afterPasswordReset);

        $totpAction = ResetAdminTotpAction::make()
            ->authorizeUsing($authorizeUsing)
            ->disableWhenNotBound($disableTotpWhenNotBound)
            ->afterReset($afterTotpReset);

        $passkeysAction = ClearAdminPasskeysAction::make()
            ->authorizeUsing($authorizeUsing)
            ->disableWhenEmpty($disablePasskeysWhenEmpty)
            ->afterClear($afterPasskeysClear);

        if ($allowSelf !== null) {
            $passwordAction->allowSelf($allowSelf);
            $totpAction->allowSelf($allowSelf);
            $passkeysAction->allowSelf($allowSelf);
        }

        return [
            $passwordAction,
            $totpAction,
            $passkeysAction,
        ];
    }
}
