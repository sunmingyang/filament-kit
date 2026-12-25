<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
use Sunmingyang\FilamentKit\AdminRescue\AdminRescueAuthorization;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\AdminRescueTestCase;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueAppAuthAdmin;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueMerchantUser;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueOrdinaryUser;

class AdminRescueAuthorizationBlindTest extends AdminRescueTestCase
{
    public function test_default_configuration_matches_public_contract(): void
    {
        // Re-check raw defaults (setUp overrides audit_log_channel, so verify all other defaults)
        $this->assertSame(16, config('filament-kit.admin_rescue.password_length'));
        $this->assertSame(12, config('filament-kit.admin_rescue.min_password_length'));
        $this->assertSame('password', config('filament-kit.admin_rescue.password_column'));
        $this->assertSame('remember_token', config('filament-kit.admin_rescue.remember_token_column'));
        $this->assertTrue(config('filament-kit.admin_rescue.clear_database_sessions'));
        $this->assertSame(
            ['app_authentication_secret', 'two_factor_secret', 'totp_secret'],
            config('filament-kit.admin_rescue.totp_secret_columns'),
        );
        $this->assertSame(
            ['app_authentication_recovery_codes', 'two_factor_recovery_codes', 'totp_recovery_codes'],
            config('filament-kit.admin_rescue.totp_recovery_columns'),
        );
        $this->assertSame(
            ['two_factor_confirmed_at', 'totp_confirmed_at'],
            config('filament-kit.admin_rescue.totp_confirmed_columns'),
        );
        $this->assertSame('passkeys', config('filament-kit.admin_rescue.passkeys_relation'));
        $this->assertFalse(config('filament-kit.admin_rescue.allow_self_rescue'));
        $this->assertNull(config('filament-kit.admin_rescue.super_admin_role'));
    }

    public function test_action_constants_match_contract(): void
    {
        $this->assertSame('reset_password', AdminRescueAuthorization::ACTION_RESET_PASSWORD);
        $this->assertSame('reset_totp', AdminRescueAuthorization::ACTION_RESET_TOTP);
        $this->assertSame('clear_passkeys', AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS);
    }

    public function test_null_actor_is_always_denied_even_with_permissive_callback_and_allow_self(): void
    {
        $auth = app(AdminRescueAuthorization::class);
        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target',
            'email' => 'target@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $this->assertFalse($auth->canRescue(null, $target));
        $this->assertFalse($auth->canRescue(null, $target, fn () => true, true, AdminRescueAuthorization::ACTION_RESET_PASSWORD));
        $this->assertFalse($auth->isSameAccount(null, $target));

        $this->expectException(AuthorizationException::class);
        $auth->assertAuthorized(null, $target, fn () => true, true, AdminRescueAuthorization::ACTION_RESET_PASSWORD);
    }

    public function test_is_same_account_handles_int_vs_string_keys_and_cross_model_isolation(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $admin1 = RescueAppAuthAdmin::query()->create([
            'name' => 'Admin One',
            'email' => 'admin1@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_super_admin' => true,
        ]);

        $admin2 = RescueAppAuthAdmin::query()->create([
            'name' => 'Admin Two',
            'email' => 'admin2@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $merchant1 = RescueMerchantUser::query()->create([
            'name' => 'Merchant One',
            'email' => 'merchant1@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        // Ensure primary keys collide numerically (both id=1)
        $this->assertSame(1, $admin1->getKey());
        $this->assertSame(1, $merchant1->getKey());

        // Same model class + same int key
        $this->assertTrue($auth->isSameAccount($admin1, $admin1->fresh()));

        // Same model class + int vs string key ('1' vs 1)
        $admin1StringKey = clone $admin1;
        $admin1StringKey->setAttribute($admin1StringKey->getKeyName(), (string) $admin1->getKey());
        $this->assertTrue($auth->isSameAccount($admin1, $admin1StringKey));
        $this->assertTrue($auth->isSameAccount($admin1StringKey, $admin1));

        // Same model class + different key
        $this->assertFalse($auth->isSameAccount($admin1, $admin2));

        // Different model classes with identical primary key MUST NOT be treated as same account
        $this->assertFalse($auth->isSameAccount($admin1, $merchant1));

        // Unsaved models (null keys) MUST NOT collide as same account
        $unsavedA = new RescueAppAuthAdmin(['name' => 'Unsaved A']);
        $unsavedB = new RescueAppAuthAdmin(['name' => 'Unsaved B']);
        $this->assertFalse($auth->isSameAccount($unsavedA, $unsavedB));
    }

    public function test_self_rescue_is_denied_by_default_even_for_super_admin_and_true_callback(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super',
            'email' => 'super@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_super_admin' => true,
        ]);

        $merchantSameId = RescueMerchantUser::query()->create([
            'name' => 'Merchant Same ID',
            'email' => 'merchant-same-id@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $this->assertSame($superAdmin->getKey(), $merchantSameId->getKey());

        // Default allow_self_rescue=false blocks self even with isSuperAdmin and callback returning true
        $this->assertFalse($auth->canRescue($superAdmin, $superAdmin));
        $this->assertFalse($auth->canRescue($superAdmin, $superAdmin, fn () => true));

        // String-key representation of self is also blocked
        $selfWithStringId = clone $superAdmin;
        $selfWithStringId->setAttribute('id', (string) $superAdmin->getKey());
        $this->assertFalse($auth->canRescue($superAdmin, $selfWithStringId, fn () => true));

        // Cross-model same ID is NOT self and MUST be allowed for super admin
        $this->assertTrue($auth->canRescue($superAdmin, $merchantSameId));

        // Explicit allowSelf=true allows self when authorized
        $this->assertTrue($auth->canRescue($superAdmin, $superAdmin, null, true));
        $this->assertTrue($auth->canRescue($superAdmin, $superAdmin, fn () => true, true));

        // Config allow_self_rescue=true allows self unless explicitly overridden with allowSelf=false
        config()->set('filament-kit.admin_rescue.allow_self_rescue', true);
        $this->assertTrue($auth->canRescue($superAdmin, $superAdmin));
        $this->assertFalse($auth->canRescue($superAdmin, $superAdmin, fn () => true, false));

        // Reset config and assert exception thrown for self
        config()->set('filament-kit.admin_rescue.allow_self_rescue', false);
        $this->expectException(AuthorizationException::class);
        $auth->assertAuthorized($superAdmin, $superAdmin, fn () => true);
    }

    public function test_security_by_default_allows_super_admin_role_and_platform_and_denies_ordinary_users(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target',
            'email' => 'target-sec@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $byIsSuperAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'By isSuperAdmin',
            'email' => 'super-flag@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_super_admin' => true,
        ]);

        $byDefaultRole = RescueAppAuthAdmin::query()->create([
            'name' => 'By Default Role',
            'email' => 'super-role@example.test',
            'password' => Hash::make('OldPassword123!'),
            'role' => 'super_admin',
        ]);

        $byShieldRole = RescueAppAuthAdmin::query()->create([
            'name' => 'By Shield Role',
            'email' => 'shield-role@example.test',
            'password' => Hash::make('OldPassword123!'),
            'role' => 'shield_root',
        ]);

        $byCustomConfigRole = RescueAppAuthAdmin::query()->create([
            'name' => 'By Custom Config Role',
            'email' => 'custom-role@example.test',
            'password' => Hash::make('OldPassword123!'),
            'role' => 'ops_commander',
        ]);

        $byPlatform = RescueAppAuthAdmin::query()->create([
            'name' => 'By Platform',
            'email' => 'platform@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_platform' => true,
        ]);

        $regularAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Regular Admin',
            'email' => 'regular@example.test',
            'password' => Hash::make('OldPassword123!'),
            'role' => 'editor',
        ]);

        $ordinaryWithoutMethods = RescueOrdinaryUser::query()->create([
            'name' => 'Ordinary Without Methods',
            'email' => 'ordinary@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        // Default: super_admin_role=null, filament-shield unset -> falls back to 'super_admin'
        $this->assertTrue($auth->canRescue($byIsSuperAdmin, $target));
        $this->assertTrue($auth->canRescue($byDefaultRole, $target));
        $this->assertTrue($auth->canRescue($byPlatform, $target));
        $this->assertFalse($auth->canRescue($byShieldRole, $target));
        $this->assertFalse($auth->canRescue($regularAdmin, $target));
        $this->assertFalse($auth->canRescue($ordinaryWithoutMethods, $target));

        // Fallback to filament-shield.super_admin.name when admin_rescue.super_admin_role is null
        config()->set('filament-shield.super_admin.name', 'shield_root');
        $this->assertTrue($auth->canRescue($byShieldRole, $target));
        $this->assertFalse($auth->canRescue($byDefaultRole, $target));

        // Explicit admin_rescue.super_admin_role takes precedence over filament-shield
        config()->set('filament-kit.admin_rescue.super_admin_role', 'ops_commander');
        $this->assertTrue($auth->canRescue($byCustomConfigRole, $target));
        $this->assertFalse($auth->canRescue($byShieldRole, $target));
    }

    public function test_role_only_and_platform_only_models_without_is_super_admin_method(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target',
            'email' => 'target-isolated@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $roleOnlySuper = new class extends RescueOrdinaryUser
        {
            public function hasRole(string $role): bool
            {
                return $role === 'super_admin';
            }
        };
        $roleOnlySuper->id = 901;

        $platformOnlyAdmin = new class extends RescueOrdinaryUser
        {
            public function isPlatform(): bool
            {
                return true;
            }
        };
        $platformOnlyAdmin->id = 902;

        $this->assertTrue($auth->canRescue($roleOnlySuper, $target));
        $this->assertTrue($auth->canRescue($platformOnlyAdmin, $target));

        // Verify super_admin_role and filament-shield.super_admin.name fallback on role-only model
        $roleOnlyShield = new class extends RescueOrdinaryUser
        {
            public function hasRole(string $role): bool
            {
                return $role === 'shield_root';
            }
        };
        $roleOnlyShield->id = 903;

        $roleOnlyCustom = new class extends RescueOrdinaryUser
        {
            public function hasRole(string $role): bool
            {
                return $role === 'ops_commander';
            }
        };
        $roleOnlyCustom->id = 904;

        $this->assertFalse($auth->canRescue($roleOnlyShield, $target));
        config()->set('filament-shield.super_admin.name', 'shield_root');
        $this->assertTrue($auth->canRescue($roleOnlyShield, $target));
        $this->assertFalse($auth->canRescue($roleOnlySuper, $target));

        config()->set('filament-kit.admin_rescue.super_admin_role', 'ops_commander');
        $this->assertTrue($auth->canRescue($roleOnlyCustom, $target));
        $this->assertFalse($auth->canRescue($roleOnlyShield, $target));
    }

    public function test_default_authorization_falls_through_from_false_is_super_admin_to_has_role(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Fallthrough Target 1',
            'email' => 'fallthrough-target-1@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        // Model has isSuperAdmin() === false AND hasRole('super_admin') === true
        $isSuperFalseButHasRole = RescueAppAuthAdmin::query()->create([
            'name' => 'SuperFalse RoleTrue',
            'email' => 'ft-role@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_super_admin' => false,
            'role' => 'super_admin',
            'is_platform' => false,
        ]);

        $this->assertTrue(
            $auth->canRescue($isSuperFalseButHasRole, $target),
            'When isSuperAdmin() returns false, authorization must still check hasRole($superAdminRole).',
        );
    }

    public function test_default_authorization_falls_through_from_false_is_super_admin_to_is_platform(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Fallthrough Target 2',
            'email' => 'fallthrough-target-2@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        // Model has isSuperAdmin() === false, hasRole('super_admin') === false, AND isPlatform() === true
        $isSuperFalseButPlatform = RescueAppAuthAdmin::query()->create([
            'name' => 'SuperFalse PlatformTrue',
            'email' => 'ft-platform@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_super_admin' => false,
            'role' => 'operator',
            'is_platform' => true,
        ]);

        $this->assertTrue(
            $auth->canRescue($isSuperFalseButPlatform, $target),
            'When isSuperAdmin() returns false, authorization must still check isPlatform().',
        );
    }

    public function test_default_authorization_falls_through_from_false_has_role_to_is_platform(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Fallthrough Target 3',
            'email' => 'fallthrough-target-3@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        // Model has NO isSuperAdmin(), hasRole('super_admin') === false, AND isPlatform() === true (Spatie HasRoles + platform model)
        $hasRoleFalseButPlatform = new class extends RescueOrdinaryUser
        {
            public function hasRole(string $role): bool
            {
                return false;
            }

            public function isPlatform(): bool
            {
                return true;
            }
        };
        $hasRoleFalseButPlatform->id = 910;

        $this->assertTrue(
            $auth->canRescue($hasRoleFalseButPlatform, $target),
            'When hasRole($superAdminRole) returns false, authorization must still check isPlatform().',
        );
    }

    public function test_custom_authorize_using_callback_receives_actor_target_action_and_controls_decision(): void
    {
        $auth = app(AdminRescueAuthorization::class);

        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super',
            'email' => 'cb-super@example.test',
            'password' => Hash::make('OldPassword123!'),
            'is_super_admin' => true,
        ]);

        $ordinary = RescueOrdinaryUser::query()->create([
            'name' => 'Ordinary',
            'email' => 'cb-ordinary@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target',
            'email' => 'cb-target@example.test',
            'password' => Hash::make('OldPassword123!'),
        ]);

        $captured = null;
        $callback = function ($actor, $record, $action) use (&$captured): bool {
            $captured = [$actor, $record, $action];

            return $action === AdminRescueAuthorization::ACTION_RESET_TOTP;
        };

        // Ordinary user granted by custom callback for specific action
        $this->assertTrue($auth->canRescue($ordinary, $target, $callback, null, AdminRescueAuthorization::ACTION_RESET_TOTP));
        $this->assertSame($ordinary, $captured[0]);
        $this->assertSame($target, $captured[1]);
        $this->assertSame(AdminRescueAuthorization::ACTION_RESET_TOTP, $captured[2]);

        // Super admin denied by custom callback for disallowed action
        $this->assertFalse($auth->canRescue($superAdmin, $target, $callback, null, AdminRescueAuthorization::ACTION_RESET_PASSWORD));

        // assertAuthorized succeeds when allowed and throws when denied
        $auth->assertAuthorized($ordinary, $target, $callback, null, AdminRescueAuthorization::ACTION_RESET_TOTP);

        $this->expectException(AuthorizationException::class);
        $auth->assertAuthorized($superAdmin, $target, $callback, null, AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS);
    }
}
