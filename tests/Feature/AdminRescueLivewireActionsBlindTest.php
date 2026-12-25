<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Feature;

use Filament\Actions\Testing\TestAction;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Sunmingyang\FilamentKit\AdminRescue\AdminCredentialRescueService;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\AdminRescueTestCase;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueAdminsTable;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueAppAuthAdmin;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueHashedCastAdmin;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueHashedCastAdminsTable;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueMerchantUser;

class AdminRescueLivewireActionsBlindTest extends AdminRescueTestCase
{
    public function test_super_admin_can_reset_password_manually_and_closes_modal_via_action_group(): void
    {
        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super Operator',
            'email' => 'lw-super@example.test',
            'password' => Hash::make('SuperPass1234!'),
            'is_super_admin' => true,
        ]);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target Admin',
            'email' => 'lw-target@example.test',
            'password' => Hash::make('OldTargetPass123!'),
            'remember_token' => 'old-remember-tok',
        ]);

        Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionVisible('resetAdminPassword', $target)
            ->callTableAction('resetAdminPassword', $target, [
                'password_mode' => 'manual',
                'new_password' => 'ManualLivewirePass#2026',
                'new_password_confirmation' => 'ManualLivewirePass#2026',
            ])
            ->assertHasNoTableActionErrors()
            ->assertTableActionNotMounted('resetAdminPassword');

        $fresh = $target->fresh();
        $this->assertTrue(Hash::check('ManualLivewirePass#2026', (string) $fresh->getRawOriginal('password')));
        $this->assertNull($fresh->remember_token);
    }

    public function test_manual_password_mode_rejects_short_or_mismatched_confirmation_without_mutating_db(): void
    {
        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super',
            'email' => 'lw-val-super@example.test',
            'password' => Hash::make('SuperPass1234!'),
            'is_super_admin' => true,
        ]);

        $originalHash = Hash::make('KeepThisHash123!');
        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target',
            'email' => 'lw-val-target@example.test',
            'password' => $originalHash,
        ]);

        $mismatchComponent = Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->callTableAction('resetAdminPassword', $target, [
                'password_mode' => 'manual',
                'new_password' => 'ValidLongPass#2026',
                'new_password_confirmation' => 'DifferentPass#2026',
            ]);

        $errorKeys = $mismatchComponent->errors()->keys();
        $this->assertTrue(
            in_array('mountedActions.0.data.new_password', $errorKeys, true)
                || in_array('mountedActions.0.data.new_password_confirmation', $errorKeys, true),
            'Expected validation error on new_password or new_password_confirmation when confirmation mismatches. Actual errors: '.json_encode($errorKeys),
        );

        $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));

        Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->callTableAction('resetAdminPassword', $target, [
                'password_mode' => 'manual',
                'new_password' => 'TooShort1',
                'new_password_confirmation' => 'TooShort1',
            ])
            ->assertHasTableActionErrors(['new_password']);

        $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));
    }

    public function test_generated_password_mode_persists_hash_displays_password_in_modal_and_keeps_notifications_secret_free(): void
    {
        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super Gen',
            'email' => 'lw-gen-super@example.test',
            'password' => Hash::make('SuperPass1234!'),
            'is_super_admin' => true,
        ]);

        $oldHash = Hash::make('OldBeforeGen123!');
        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target Gen',
            'email' => 'lw-gen-target@example.test',
            'password' => $oldHash,
            'remember_token' => 'gen-remember-tok',
        ]);

        $component = Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->callTableAction('resetAdminPassword', $target, [
                'password_mode' => 'generated',
            ])
            ->assertHasNoTableActionErrors()
            ->assertActionHalted(TestAction::make('resetAdminPassword')->table($target));

        $fresh = $target->fresh();
        $newHash = (string) $fresh->getRawOriginal('password');
        $this->assertNotSame($oldHash, $newHash);
        $this->assertNull($fresh->remember_token);

        // Rendered modal HTML (Filament 5 action-modals partial) MUST contain the newly generated 16-char password matching DB hash
        $decodedHtml = html_entity_decode($component->getMountedActionModalHtml(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tokens = preg_split('/[\s"\'<>\\\\]+/', $decodedHtml) ?: [];
        $matchedPlainPassword = null;
        foreach (array_unique($tokens) as $candidate) {
            if (strlen($candidate) === 16 && Hash::check($candidate, $newHash)) {
                $matchedPlainPassword = $candidate;

                break;
            }
        }
        $this->assertNotNull(
            $matchedPlainPassword,
            'Generated password modal HTML must display the newly generated plaintext password matching the stored DB hash.',
        );

        // System notifications MUST NOT contain the plaintext password
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $notificationsPayload = json_encode($mailbox->pull(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        $sessionPayload = json_encode(session()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

        $this->assertStringNotContainsString($matchedPlainPassword, $notificationsPayload);
        $this->assertStringNotContainsString($matchedPlainPassword, $sessionPayload);
        $this->assertStringNotContainsString($matchedPlainPassword, $this->dumpAuditLogs());
    }

    public function test_livewire_reset_password_works_with_hashed_cast_model_without_double_hashing(): void
    {
        config()->set('auth.providers.users.model', RescueHashedCastAdmin::class);

        $superAdmin = RescueHashedCastAdmin::query()->create([
            'name' => 'Hashed Super',
            'email' => 'lw-hc-super@example.test',
            'password' => 'SuperPass1234!',
            'is_super_admin' => true,
        ]);

        $target = RescueHashedCastAdmin::query()->create([
            'name' => 'Hashed Target',
            'email' => 'lw-hc-target@example.test',
            'password' => 'InitialPass1234!',
        ]);

        Livewire::actingAs($superAdmin)
            ->test(RescueHashedCastAdminsTable::class)
            ->callTableAction('resetAdminPassword', $target, [
                'password_mode' => 'manual',
                'new_password' => 'LivewireHashedCast#2026',
                'new_password_confirmation' => 'LivewireHashedCast#2026',
            ])
            ->assertHasNoTableActionErrors()
            ->assertTableActionNotMounted('resetAdminPassword');

        $this->assertTrue(
            Hash::check('LivewireHashedCast#2026', (string) $target->fresh()->getRawOriginal('password')),
            'Livewire ResetAdminPasswordAction must not double-hash models with hashed cast.',
        );
    }

    public function test_super_admin_can_reset_totp_and_clear_passkeys_and_actions_disable_when_empty(): void
    {
        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super MFA',
            'email' => 'lw-mfa-super@example.test',
            'password' => Hash::make('SuperPass1234!'),
            'is_super_admin' => true,
        ]);

        $boundTarget = RescueAppAuthAdmin::query()->create([
            'name' => 'Bound Target',
            'email' => 'lw-mfa-bound@example.test',
            'password' => Hash::make('TargetPass1234!'),
            'app_authentication_secret' => 'BOUND-TOTP-SECRET',
            'app_authentication_recovery_codes' => ['BOUND-REC-1'],
        ]);

        $unboundTarget = RescueAppAuthAdmin::query()->create([
            'name' => 'Unbound Target',
            'email' => 'lw-mfa-unbound@example.test',
            'password' => Hash::make('TargetPass1234!'),
        ]);

        $merchantCollision = RescueMerchantUser::query()->create([
            'id' => $boundTarget->getKey(),
            'name' => 'Merchant Collision',
            'email' => 'lw-merchant-collision@example.test',
            'password' => Hash::make('MerchantPass1234!'),
        ]);

        $boundTarget->passkeys()->createMany([
            ['name' => 'Target Key 1', 'credential_id' => 'lw-t-1'],
            ['name' => 'Target Key 2', 'credential_id' => 'lw-t-2'],
        ]);
        $merchantCollision->passkeys()->create([
            'name' => 'Merchant Key 1',
            'credential_id' => 'lw-m-1',
        ]);

        $service = app(AdminCredentialRescueService::class);

        Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionVisible('resetAdminTotp', $boundTarget)
            ->assertTableActionEnabled('resetAdminTotp', $boundTarget)
            ->assertTableActionDisabled('resetAdminTotp', $unboundTarget)
            ->assertTableActionVisible('clearAdminPasskeys', $boundTarget)
            ->assertTableActionEnabled('clearAdminPasskeys', $boundTarget)
            ->assertTableActionDisabled('clearAdminPasskeys', $unboundTarget)
            ->callTableAction('resetAdminTotp', $boundTarget)
            ->assertHasNoTableActionErrors()
            ->callTableAction('clearAdminPasskeys', $boundTarget)
            ->assertHasNoTableActionErrors();

        $this->assertFalse($service->hasTotpEnabled($boundTarget->fresh()));
        $this->assertNull($boundTarget->fresh()->getAppAuthenticationSecret());
        $this->assertNull($boundTarget->fresh()->getAppAuthenticationRecoveryCodes());
        $this->assertSame(0, $service->countPasskeys($boundTarget));
        $this->assertSame(1, $service->countPasskeys($merchantCollision), 'Cross-model passkey must not be touched by Livewire action.');
    }

    public function test_unauthorized_user_and_self_rescue_are_hidden_and_blocked_even_on_forced_livewire_call(): void
    {
        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super Self',
            'email' => 'lw-self-super@example.test',
            'password' => Hash::make('SuperOwnPass123!'),
            'is_super_admin' => true,
            'app_authentication_secret' => 'SUPER-OWN-TOTP',
            'app_authentication_recovery_codes' => ['SUPER-REC-1'],
        ]);
        $superAdmin->passkeys()->create([
            'name' => 'Super Own Key',
            'credential_id' => 'super-own-cred',
        ]);
        $superOldHash = (string) $superAdmin->getRawOriginal('password');

        $regularUser = RescueAppAuthAdmin::query()->create([
            'name' => 'Regular Non-Super',
            'email' => 'lw-regular@example.test',
            'password' => Hash::make('RegularPass123!'),
            'is_super_admin' => false,
            'role' => 'viewer',
        ]);

        $victim = RescueAppAuthAdmin::query()->create([
            'name' => 'Victim Admin',
            'email' => 'lw-victim@example.test',
            'password' => Hash::make('VictimPass123!'),
            'app_authentication_secret' => 'VICTIM-TOTP-SECRET',
            'app_authentication_recovery_codes' => ['VICTIM-REC-1'],
        ]);
        $victim->passkeys()->create([
            'name' => 'Victim Key',
            'credential_id' => 'victim-cred',
        ]);
        $victimOldHash = (string) $victim->getRawOriginal('password');

        // 1. Ordinary non-super admin sees all 3 actions hidden AND forced calls mutate 0 rows
        $regularTest = Livewire::actingAs($regularUser)
            ->test(RescueAdminsTable::class)
            ->assertTableActionHidden('resetAdminPassword', $victim)
            ->assertTableActionHidden('resetAdminTotp', $victim)
            ->assertTableActionHidden('clearAdminPasskeys', $victim);

        foreach (['resetAdminPassword', 'resetAdminTotp', 'clearAdminPasskeys'] as $actionName) {
            try {
                $regularTest->callTableAction($actionName, $victim, [
                    'password_mode' => 'manual',
                    'new_password' => 'HackedPassword#2026',
                    'new_password_confirmation' => 'HackedPassword#2026',
                ]);
            } catch (\Throwable) {
                // Hidden/unauthorized action may throw or halt; both are acceptable as long as DB is untouched.
            }
        }

        $this->assertSame($victimOldHash, $victim->fresh()->getRawOriginal('password'));
        $this->assertSame('VICTIM-TOTP-SECRET', $victim->fresh()->getAppAuthenticationSecret());
        $this->assertSame(1, $victim->passkeys()->count());

        // 2. Super admin targeting SELF sees all 3 actions hidden AND forced calls mutate 0 rows
        $selfTest = Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionHidden('resetAdminPassword', $superAdmin)
            ->assertTableActionHidden('resetAdminTotp', $superAdmin)
            ->assertTableActionHidden('clearAdminPasskeys', $superAdmin);

        foreach (['resetAdminPassword', 'resetAdminTotp', 'clearAdminPasskeys'] as $actionName) {
            try {
                $selfTest->callTableAction($actionName, $superAdmin, [
                    'password_mode' => 'manual',
                    'new_password' => 'SelfHackedPass#2026',
                    'new_password_confirmation' => 'SelfHackedPass#2026',
                ]);
            } catch (\Throwable) {
                // Blocked self-rescue
            }
        }

        $this->assertSame($superOldHash, $superAdmin->fresh()->getRawOriginal('password'));
        $this->assertSame('SUPER-OWN-TOTP', $superAdmin->fresh()->getAppAuthenticationSecret());
        $this->assertSame(1, $superAdmin->passkeys()->count());
    }

    public function test_same_process_multi_request_actor_and_config_switching_has_zero_state_bleed(): void
    {
        $superAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Super Octane',
            'email' => 'lw-oct-super@example.test',
            'password' => Hash::make('SuperPass1234!'),
            'is_super_admin' => true,
        ]);

        $ordinaryAdmin = RescueAppAuthAdmin::query()->create([
            'name' => 'Ordinary Octane',
            'email' => 'lw-oct-ord@example.test',
            'password' => Hash::make('OrdPass1234!'),
        ]);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target Octane',
            'email' => 'lw-oct-target@example.test',
            'password' => Hash::make('TargetPass1234!'),
        ]);

        // Request 1: SuperAdmin -> actions visible on target, hidden on self
        Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionVisible('resetAdminPassword', $target)
            ->assertTableActionHidden('resetAdminPassword', $superAdmin);

        // Request 2: Switch actor to OrdinaryAdmin in same PHP process -> must NOT inherit SuperAdmin authorization
        Livewire::actingAs($ordinaryAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionHidden('resetAdminPassword', $target);

        // Request 3: Toggle allow_self_rescue=true -> SuperAdmin sees self action; toggle back to false -> hidden again
        config()->set('filament-kit.admin_rescue.allow_self_rescue', true);
        Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionVisible('resetAdminPassword', $superAdmin);

        config()->set('filament-kit.admin_rescue.allow_self_rescue', false);
        Livewire::actingAs($superAdmin)
            ->test(RescueAdminsTable::class)
            ->assertTableActionHidden('resetAdminPassword', $superAdmin);
    }
}
