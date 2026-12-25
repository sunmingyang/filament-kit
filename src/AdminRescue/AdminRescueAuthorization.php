<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * 管理员凭证与二次验证救急的统一权限门禁。
 *
 * 默认采取安全闭环策略（Security by Default）：
 * 1. 必须存在已认证操作者；
 * 2. 默认禁止对操作者自身执行重置密码/清空 TOTP/清空 Passkey（可通过配置或 allowSelf 覆盖）；
 * 3. 若传入自定义 authorizeUsing 回调则以其为准；否则按超管能力自动判定，无法识别一律拒绝。
 */
class AdminRescueAuthorization
{
    public const string ACTION_RESET_PASSWORD = 'reset_password';

    public const string ACTION_RESET_TOTP = 'reset_totp';

    public const string ACTION_CLEAR_PASSKEYS = 'clear_passkeys';

    public function canRescue(
        ?Authenticatable $actor,
        Model $target,
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
        ?string $action = null,
    ): bool {
        if ($actor === null) {
            return false;
        }

        $effectiveAllowSelf = $allowSelf ?? (bool) config('filament-kit.admin_rescue.allow_self_rescue', false);

        if (! $effectiveAllowSelf && $this->isSameAccount($actor, $target)) {
            return false;
        }

        if ($authorizeUsing !== null) {
            return (bool) $authorizeUsing($actor, $target, $action);
        }

        return $this->hasDefaultSuperAdminPrivilege($actor);
    }

    /**
     * @throws AuthorizationException
     */
    public function assertAuthorized(
        ?Authenticatable $actor,
        Model $target,
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
        ?string $action = null,
    ): void {
        if (! $this->canRescue($actor, $target, $authorizeUsing, $allowSelf, $action)) {
            throw new AuthorizationException(__('filament-kit::kit.admin_rescue.forbidden'));
        }
    }

    public function isSameAccount(?Authenticatable $actor, Model $target): bool
    {
        if (! $actor instanceof Model) {
            return false;
        }

        if ($actor::class !== $target::class) {
            return false;
        }

        $actorKey = $actor->getKey();
        $targetKey = $target->getKey();

        if ($actorKey === null || $targetKey === null) {
            return false;
        }

        return (string) $actorKey === (string) $targetKey;
    }

    private function hasDefaultSuperAdminPrivilege(Authenticatable $actor): bool
    {
        if (method_exists($actor, 'isSuperAdmin') && (bool) $actor->isSuperAdmin()) {
            return true;
        }

        if (method_exists($actor, 'hasRole')) {
            $configuredRole = config('filament-kit.admin_rescue.super_admin_role');
            $role = is_string($configuredRole) && $configuredRole !== ''
                ? $configuredRole
                : (string) config('filament-shield.super_admin.name', 'super_admin');

            if ($role !== '' && (bool) $actor->hasRole($role)) {
                return true;
            }
        }

        if (method_exists($actor, 'isPlatform') && (bool) $actor->isPlatform()) {
            return true;
        }

        return false;
    }
}
