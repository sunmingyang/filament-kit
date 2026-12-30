<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Passkeys\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Sunmingyang\FilamentKit\Passkeys\PasskeyGuardResolver;

class ScopedPasskey extends Passkey
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'credential_id',
        'credential',
        'user_type',
        'user_id',
        'guard_name',
    ];

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return PasskeyGuardResolver::resolveTableForGuard(PasskeyGuardResolver::activeGuard());
    }

    protected static function booted(): void
    {
        static::saving(static function (self $model): void {
            $table = $model->getTable();
            $connection = $model->getConnectionName();

            if (PasskeyGuardResolver::tableHasColumn($table, 'user_type', $connection)) {
                $currentType = $model->getAttribute('user_type');
                if (! $model->exists && ($currentType === null || $currentType === '')) {
                    $userModel = Passkeys::userModel();
                    $morph = (class_exists($userModel) && is_subclass_of($userModel, Model::class))
                        ? (new $userModel)->getMorphClass()
                        : $userModel;
                    $model->setAttribute('user_type', $morph);
                }
            } else {
                unset($model->attributes['user_type']);
            }

            if (PasskeyGuardResolver::tableHasColumn($table, 'guard_name', $connection)) {
                $currentGuard = $model->getAttribute('guard_name');
                if (! $model->exists && ($currentGuard === null || $currentGuard === '')) {
                    $model->setAttribute('guard_name', PasskeyGuardResolver::activeGuard());
                }
            } else {
                unset($model->attributes['guard_name']);
            }
        });
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        $userType = $this->getAttribute('user_type');

        if (is_string($userType) && trim($userType) !== '') {
            $resolved = PasskeyGuardResolver::resolveMorphClass($userType);
            if ($resolved !== null) {
                return $this->belongsTo($resolved, 'user_id');
            }

            // Forged or non-PasskeyUser morph type: fail closed without falling back to default userModel.
            $fallback = Passkeys::userModel();
            /** @var class-string<Model> $safeFallback */
            $safeFallback = (class_exists($fallback) && is_subclass_of($fallback, Model::class))
                ? $fallback
                : self::class;

            return $this->belongsTo($safeFallback, 'user_id')->whereRaw('1 = 0');
        }

        if ($userType !== null && $userType !== '') {
            return $this->belongsTo(self::class, 'user_id')->whereRaw('1 = 0');
        }

        return parent::user();
    }

    public function matchesAuthenticatable(Authenticatable $user, ?string $expectedGuard = null): bool
    {
        if (! $user instanceof PasskeyUser) {
            return false;
        }

        $storedId = PasskeyGuardResolver::normalizeIdentifier($this->getAttribute('user_id'));
        $userId = PasskeyGuardResolver::normalizeIdentifier($user->getAuthIdentifier());

        if ($storedId === null || $userId === null || ! hash_equals($storedId, $userId)) {
            return false;
        }

        $expectedMorph = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $storedType = $this->getAttribute('user_type');

        if ($storedType !== null && $storedType !== '') {
            if (! is_string($storedType)) {
                return false;
            }

            $resolvedClass = PasskeyGuardResolver::resolveMorphClass($storedType);
            if ($resolvedClass === null) {
                return false;
            }

            $matchesType = ($user::class === $resolvedClass)
                || (trim($storedType) === $expectedMorph && $user instanceof $resolvedClass);

            if (! $matchesType) {
                return false;
            }
        } else {
            $trimmedGuard = ($expectedGuard !== null && trim($expectedGuard) !== '') ? trim($expectedGuard) : null;
            $expectedModel = ($trimmedGuard !== null ? PasskeyGuardResolver::resolveModelForGuard($trimmedGuard) : null)
                ?? Passkeys::userModel();

            if (
                ! is_string($expectedModel)
                || ! class_exists($expectedModel)
                || ! is_subclass_of($expectedModel, PasskeyUser::class)
                || ! ($user instanceof $expectedModel)
            ) {
                return false;
            }
        }

        if ($expectedGuard !== null && trim($expectedGuard) !== '') {
            $trimmedGuard = trim($expectedGuard);
            $storedGuard = $this->getAttribute('guard_name');

            if ($storedGuard !== null && $storedGuard !== '') {
                if (! is_string($storedGuard) || trim($storedGuard) !== $trimmedGuard) {
                    return false;
                }
            }

            $guardModel = PasskeyGuardResolver::resolveModelForGuard($trimmedGuard);
            if ($guardModel !== null && ! ($user instanceof $guardModel)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForAuthenticatable(Builder $query, Authenticatable $user, ?string $guard = null): Builder
    {
        $normalizedId = PasskeyGuardResolver::normalizeIdentifier($user->getAuthIdentifier());
        if (! $user instanceof PasskeyUser || $normalizedId === null) {
            return $query->whereRaw('1 = 0');
        }

        $table = $this->getTable();
        $connection = $this->getConnectionName();

        $query->where($this->qualifyColumn('user_id'), $user->getAuthIdentifier());

        if (PasskeyGuardResolver::tableHasColumn($table, 'user_type', $connection)) {
            $morph = $user instanceof Model ? $user->getMorphClass() : $user::class;
            $query->where($this->qualifyColumn('user_type'), $morph);
        }

        if ($guard !== null && trim($guard) !== '' && PasskeyGuardResolver::tableHasColumn($table, 'guard_name', $connection)) {
            $query->where($this->qualifyColumn('guard_name'), trim($guard));
        }

        return $query;
    }
}
