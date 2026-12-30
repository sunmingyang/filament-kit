<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Passkeys\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Passkeys\Passkeys;
use Sunmingyang\FilamentKit\Passkeys\PasskeyGuardResolver;
use Sunmingyang\FilamentKit\Passkeys\Relations\IsolatedPasskeyHasMany;

/**
 * Drop-in multi-guard & polymorphic replacement for `Laravel\Passkeys\PasskeyAuthenticatable`.
 *
 * Scopes `passkeys()` by `(user_type, user_id)` when `user_type` column exists (while remaining
 * covariant with `PasskeyUser::passkeys(): HasMany`), routes physical tables via `guard_tables`
 * when configured, and cleans up the user's own isolated passkeys upon model deletion.
 */
trait HasIsolatedPasskeys
{
    use PasskeyAuthenticatable;

    protected static function bootHasIsolatedPasskeys(): void
    {
        static::deleting(static function (Model $model): void {
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            if (method_exists($model, 'passkeys')) {
                $model->passkeys()->delete();
            }
        });
    }

    /**
     * @return HasMany<Passkey, $this>
     */
    public function passkeys(): HasMany
    {
        $passkeyModel = Passkeys::passkeyModel();
        $guardName = $this->passkeyGuardName();
        $targetTable = PasskeyGuardResolver::resolveTableForGuard($guardName);

        /** @var Passkey $instance */
        $instance = $this->newRelatedInstance($passkeyModel);
        $instance->setTable($targetTable);

        $connection = $instance->getConnectionName();
        $hasUserType = PasskeyGuardResolver::tableHasColumn($targetTable, 'user_type', $connection);
        $hasGuardName = PasskeyGuardResolver::tableHasColumn($targetTable, 'guard_name', $connection);

        return new IsolatedPasskeyHasMany(
            query: $instance->newQuery(),
            parent: $this,
            foreignKey: $instance->qualifyColumn('user_id'),
            localKey: $this->getKeyName(),
            morphTypeColumn: $hasUserType ? 'user_type' : null,
            morphClass: $hasUserType ? $this->getMorphClass() : null,
            guardColumn: $hasGuardName ? 'guard_name' : null,
            defaultGuardName: $hasGuardName ? $guardName : null,
        );
    }

    public function passkeyGuardName(): string
    {
        if (property_exists($this, 'guard_name') && is_string($this->guard_name) && trim($this->guard_name) !== '') {
            return trim($this->guard_name);
        }

        return PasskeyGuardResolver::resolveGuardForUser($this);
    }

    public function getPasskeyUserHandle(): string
    {
        $secret = config('passkeys.user_handle_secret') ?? config('app.key') ?? 'filament-kit-passkey-handle';

        return hash_hmac(
            'sha256',
            $this->getTable().'|'.$this->getKey(),
            is_string($secret) && $secret !== '' ? $secret : 'filament-kit-passkey-handle',
        );
    }
}
