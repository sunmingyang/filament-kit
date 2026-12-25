<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament\Actions\Concerns;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Sunmingyang\FilamentKit\AdminRescue\AdminRescueAuthorization;

trait InteractsWithAdminRescue
{
    protected ?Closure $rescueAuthorizeUsing = null;

    protected ?bool $rescueAllowSelf = null;

    public function authorizeUsing(?Closure $callback): static
    {
        $this->rescueAuthorizeUsing = $callback;

        return $this;
    }

    public function allowSelf(bool $allow = true): static
    {
        $this->rescueAllowSelf = $allow;

        return $this;
    }

    protected function resolveRescueActor(): ?Authenticatable
    {
        try {
            if (Filament::getCurrentPanel() !== null) {
                $panelUser = Filament::auth()->user();
                if ($panelUser instanceof Authenticatable) {
                    return $panelUser;
                }
            }
        } catch (\Throwable) {
            // 非面板上下文回退默认认证守卫。
        }

        $user = auth()->user();

        return $user instanceof Authenticatable ? $user : null;
    }

    protected function isAuthorizedForRescue(?Model $record, string $action): bool
    {
        if ($record === null) {
            return false;
        }

        return app(AdminRescueAuthorization::class)->canRescue(
            actor: $this->resolveRescueActor(),
            target: $record,
            authorizeUsing: $this->rescueAuthorizeUsing,
            allowSelf: $this->rescueAllowSelf,
            action: $action,
        );
    }
}
