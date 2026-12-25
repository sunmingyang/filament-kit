<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class RescueAppAuthAdmin extends Authenticatable implements HasAppAuthentication, HasAppAuthenticationRecovery
{
    protected $table = 'rescue_app_auth_admins';

    protected $guarded = [];

    protected $hidden = [
        'password',
        'remember_token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'is_super_admin' => 'boolean',
            'is_platform' => 'boolean',
            'app_authentication_recovery_codes' => 'array',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }

    public function isPlatform(): bool
    {
        return (bool) $this->is_platform;
    }

    public function hasRole(string $role): bool
    {
        return $this->role !== null && $this->role === $role;
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(?string $secret): void
    {
        $this->app_authentication_secret = $secret;
        $this->save();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return (string) $this->email;
    }

    /**
     * @return ?array<string>
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    /**
     * @param  ?array<string>  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(?array $codes): void
    {
        $this->app_authentication_recovery_codes = $codes;
        $this->save();
    }

    public function passkeys(): MorphMany
    {
        return $this->morphMany(RescueMorphPasskey::class, 'authenticatable');
    }
}
