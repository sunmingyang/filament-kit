<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Policies;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;
use Sunmingyang\FilamentKit\Filament\Resources\LanguageLines\LanguageLineResource;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Throwable;

class LanguageLinePolicy
{
    use HandlesAuthorization;

    public function viewAny(Authorizable $user): bool
    {
        return $this->allows($user, 'viewAny');
    }

    public function view(Authorizable $user, LanguageLine $languageLine): bool
    {
        return $this->allows($user, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->allows($user, 'create');
    }

    public function update(Authorizable $user, LanguageLine $languageLine): bool
    {
        return $this->allows($user, 'update');
    }

    public function delete(Authorizable $user, LanguageLine $languageLine): bool
    {
        return $this->allows($user, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->allows($user, 'deleteAny');
    }

    public function restore(Authorizable $user, LanguageLine $languageLine): bool
    {
        return $this->allows($user, 'restore');
    }

    public function forceDelete(Authorizable $user, LanguageLine $languageLine): bool
    {
        return $this->allows($user, 'forceDelete');
    }

    public function forceDeleteAny(Authorizable $user): bool
    {
        return $this->allows($user, 'forceDeleteAny');
    }

    public function restoreAny(Authorizable $user): bool
    {
        return $this->allows($user, 'restoreAny');
    }

    public function replicate(Authorizable $user, LanguageLine $languageLine): bool
    {
        return $this->allows($user, 'replicate');
    }

    public function reorder(Authorizable $user): bool
    {
        return $this->allows($user, 'reorder');
    }

    private function allows(Authorizable $user, string $action): bool
    {
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin() === true) {
            return true;
        }

        if (method_exists($user, 'hasRole')) {
            $superAdminRole = (string) config('filament-shield.super_admin.name', 'super_admin');
            try {
                if ($superAdminRole !== '' && $user->hasRole($superAdminRole)) {
                    return true;
                }
            } catch (Throwable) {
                // Guard mismatch or unseeded role should fall through cleanly.
            }
        }

        $permissionKey = self::permissionKeyFor($action);

        try {
            return $user->can($permissionKey);
        } catch (Throwable) {
            return false;
        }
    }

    public static function permissionKeyFor(string $action): string
    {
        if (class_exists(FilamentShield::class) && app()->bound('filament-shield')) {
            try {
                $map = FilamentShield::getResourcePolicyActionsWithPermissions(LanguageLineResource::class);
                if (is_array($map) && isset($map[$action]) && is_string($map[$action]) && $map[$action] !== '') {
                    return $map[$action];
                }
            } catch (Throwable) {
                // Fall back to default Shield v4 PascalCase format.
            }
        }

        return Str::studly($action).':LanguageLine';
    }
}
