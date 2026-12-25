<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Sunmingyang\FilamentKit\AdminRescue\AdminCredentialRescueService;
use Sunmingyang\FilamentKit\AdminRescue\Events\AdminPasskeysWereCleared;
use Sunmingyang\FilamentKit\AdminRescue\Events\AdminPasswordWasReset;
use Sunmingyang\FilamentKit\AdminRescue\Events\AdminTotpWasReset;
use Sunmingyang\FilamentKit\AdminRescue\PasskeysClearResult;
use Sunmingyang\FilamentKit\AdminRescue\PasswordResetResult;
use Sunmingyang\FilamentKit\AdminRescue\TotpResetResult;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\AdminRescueTestCase;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueAppAuthAdmin;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueHashedCastAdmin;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueHasManyPasskey;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueMerchantUser;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueMinimalAdmin;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueMorphPasskey;
use Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue\RescueOrdinaryUser;

class AdminRescueServiceBlindTest extends AdminRescueTestCase
{
    public function test_generate_password_enforces_length_character_classes_and_excludes_ambiguous_chars(): void
    {
        $service = app(AdminCredentialRescueService::class);

        $this->assertSame('generated', AdminCredentialRescueService::MODE_GENERATED);
        $this->assertSame('manual', AdminCredentialRescueService::MODE_MANUAL);

        $generatedSet = [];
        for ($i = 0; $i < 40; $i++) {
            $pw = $service->generatePassword();
            $this->assertSame(16, strlen($pw));
            $this->assertMatchesRegularExpression('/[A-Z]/', $pw);
            $this->assertMatchesRegularExpression('/[a-z]/', $pw);
            $this->assertMatchesRegularExpression('/[0-9]/', $pw);
            $this->assertDoesNotMatchRegularExpression('/[IOl01]/', $pw);
            $generatedSet[$pw] = true;
        }
        $this->assertGreaterThan(35, count($generatedSet), 'Generated passwords must be random.');

        // Boundary length 8 works and still satisfies all character class & ambiguity constraints
        for ($i = 0; $i < 20; $i++) {
            $pw8 = $service->generatePassword(8);
            $this->assertSame(8, strlen($pw8));
            $this->assertMatchesRegularExpression('/[A-Z]/', $pw8);
            $this->assertMatchesRegularExpression('/[a-z]/', $pw8);
            $this->assertMatchesRegularExpression('/[0-9]/', $pw8);
            $this->assertDoesNotMatchRegularExpression('/[IOl01]/', $pw8);
        }

        // Custom config password_length respected
        config()->set('filament-kit.admin_rescue.password_length', 24);
        $this->assertSame(24, strlen($service->generatePassword()));
    }

    public function test_generate_password_rejects_lengths_below_eight(): void
    {
        $service = app(AdminCredentialRescueService::class);

        foreach ([7, 1, 0, -5] as $badLength) {
            try {
                $service->generatePassword($badLength);
                $this->fail("Expected InvalidArgumentException for password length {$badLength}.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        config()->set('filament-kit.admin_rescue.password_length', 7);
        $this->expectException(InvalidArgumentException::class);
        $service->generatePassword();
    }

    public function test_reset_password_works_without_double_hashing_for_plain_and_hashed_cast_models(): void
    {
        Event::fake([AdminPasswordWasReset::class]);
        $service = app(AdminCredentialRescueService::class);

        $actor = RescueAppAuthAdmin::query()->create([
            'name' => 'Super Admin',
            'email' => 'actor-hash@example.test',
            'password' => Hash::make('ActorPass1234!'),
            'is_super_admin' => true,
        ]);

        // 1. Model WITHOUT 'password' => 'hashed' cast (generated + manual)
        $plainModel = RescueAppAuthAdmin::query()->create([
            'name' => 'Plain Model',
            'email' => 'plain-model@example.test',
            'password' => Hash::make('InitialPlain123!'),
            'remember_token' => 'plain-remember-token',
        ]);

        $genPlain = $service->resetPassword($plainModel, null, $actor, ipAddress: '10.0.0.1');
        $this->assertInstanceOf(PasswordResetResult::class, $genPlain);
        $this->assertSame(AdminCredentialRescueService::MODE_GENERATED, $genPlain->mode);
        $this->assertTrue($genPlain->rememberTokenCleared);

        $rawGenPlain = (string) $plainModel->fresh()->getRawOriginal('password');
        $this->assertNotSame($genPlain->plainPassword, $rawGenPlain);
        $this->assertTrue(Hash::check($genPlain->plainPassword, $rawGenPlain), 'Plain model generated password failed Hash::check.');
        $this->assertNull($plainModel->fresh()->remember_token);

        $manualPlain = $service->resetPassword($plainModel->fresh(), '', $actor);
        $this->assertSame(AdminCredentialRescueService::MODE_GENERATED, $manualPlain->mode, 'Empty string must trigger generated mode.');
        $this->assertTrue(Hash::check($manualPlain->plainPassword, (string) $plainModel->fresh()->getRawOriginal('password')));

        $explicitPlain = $service->resetPassword($plainModel->fresh(), 'ManualStrongPass#2026', $actor);
        $this->assertSame(AdminCredentialRescueService::MODE_MANUAL, $explicitPlain->mode);
        $this->assertSame('ManualStrongPass#2026', $explicitPlain->plainPassword);
        $this->assertTrue(Hash::check('ManualStrongPass#2026', (string) $plainModel->fresh()->getRawOriginal('password')));

        // 2. Model WITH 'password' => 'hashed' cast (CRITICAL: must NOT double-hash!)
        $hashedModel = RescueHashedCastAdmin::query()->create([
            'name' => 'Hashed Cast Model',
            'email' => 'hashed-model@example.test',
            'password' => 'InitialHashed123!',
            'remember_token' => 'hashed-remember-token',
        ]);

        $genHashed = $service->resetPassword($hashedModel, null, $actor, ipAddress: '10.0.0.2');
        $this->assertSame(AdminCredentialRescueService::MODE_GENERATED, $genHashed->mode);
        $rawGenHashed = (string) $hashedModel->fresh()->getRawOriginal('password');
        $this->assertNotSame($genHashed->plainPassword, $rawGenHashed);
        $this->assertTrue(
            Hash::check($genHashed->plainPassword, $rawGenHashed),
            'Model with hashed cast failed Hash::check (suspected double-hashing!).',
        );
        $this->assertNull($hashedModel->fresh()->remember_token);

        $manualHashed = $service->resetPassword($hashedModel->fresh(), 'HashedManualPass#2026', $actor);
        $this->assertSame(AdminCredentialRescueService::MODE_MANUAL, $manualHashed->mode);
        $rawManualHashed = (string) $hashedModel->fresh()->getRawOriginal('password');
        $this->assertTrue(
            Hash::check('HashedManualPass#2026', $rawManualHashed),
            'Model with hashed cast failed manual Hash::check (suspected double-hashing!).',
        );

        // Verify previous password no longer works
        $this->assertFalse(Hash::check($genHashed->plainPassword, $rawManualHashed));

        Event::assertDispatchedTimes(AdminPasswordWasReset::class, 5);
    }

    public function test_reset_password_validates_manual_password_boundaries_including_whitespace_and_multibyte_mb_strlen(): void
    {
        $service = app(AdminCredentialRescueService::class);
        $originalHash = Hash::make('OriginalSafePass123!');

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Boundary Target',
            'email' => 'boundary@example.test',
            'password' => $originalHash,
        ]);

        // Pure whitespace >= 12 chars MUST fail
        try {
            $service->resetPassword($target, str_repeat(' ', 16));
            $this->fail('Expected InvalidArgumentException for whitespace-only password.');
        } catch (InvalidArgumentException) {
            $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));
        }

        // Tabs and newlines >= 12 chars MUST fail
        try {
            $service->resetPassword($target, " \t\n \t\n \t\n \t\n ");
            $this->fail('Expected InvalidArgumentException for whitespace/control-only password.');
        } catch (InvalidArgumentException) {
            $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));
        }

        // 11 ASCII chars (< 12 default min_password_length) MUST fail
        try {
            $service->resetPassword($target, 'Abcdef12345');
            $this->fail('Expected InvalidArgumentException for 11-char password.');
        } catch (InvalidArgumentException) {
            $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));
        }

        // 11 multibyte CJK chars (33 bytes in UTF-8, but mb_strlen === 11 < 12) MUST fail
        try {
            $service->resetPassword($target, '测试密码长度边界十一个');
            $this->fail('Expected InvalidArgumentException for 11-char multibyte password (mb_strlen < 12).');
        } catch (InvalidArgumentException) {
            $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));
        }

        // 12 multibyte CJK chars (mb_strlen === 12) MUST succeed
        $okMb = $service->resetPassword($target, '测试密码长度边界十二个字');
        $this->assertSame(AdminCredentialRescueService::MODE_MANUAL, $okMb->mode);
        $this->assertTrue(Hash::check('测试密码长度边界十二个字', (string) $target->fresh()->getRawOriginal('password')));

        // Custom min_password_length=16 rejects 14-char password
        config()->set('filament-kit.admin_rescue.min_password_length', 16);
        $hashBeforeCustomMin = (string) $target->fresh()->getRawOriginal('password');
        try {
            $service->resetPassword($target, 'FourteenChars1');
            $this->fail('Expected InvalidArgumentException when password length < configured min_password_length (16).');
        } catch (InvalidArgumentException) {
            $this->assertSame($hashBeforeCustomMin, $target->fresh()->getRawOriginal('password'));
        }
    }

    public function test_reset_password_clears_only_target_database_sessions_and_skips_missing_remember_token_safely(): void
    {
        $service = app(AdminCredentialRescueService::class);
        config()->set('session.driver', 'database');
        config()->set('filament-kit.admin_rescue.clear_database_sessions', true);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Target Sessions',
            'email' => 'sess-target@example.test',
            'password' => Hash::make('OldPassword123!'),
            'remember_token' => 'tok-target',
        ]);

        $other = RescueAppAuthAdmin::query()->create([
            'name' => 'Other Sessions',
            'email' => 'sess-other@example.test',
            'password' => Hash::make('OldPassword123!'),
            'remember_token' => 'tok-other',
        ]);

        DB::table('sessions')->insert([
            ['id' => 'sess-t-1', 'user_id' => $target->getKey(), 'payload' => 'a', 'last_activity' => time()],
            ['id' => 'sess-t-2', 'user_id' => $target->getKey(), 'payload' => 'b', 'last_activity' => time()],
            ['id' => 'sess-o-1', 'user_id' => $other->getKey(), 'payload' => 'c', 'last_activity' => time()],
            ['id' => 'sess-o-2', 'user_id' => $other->getKey(), 'payload' => 'd', 'last_activity' => time()],
            ['id' => 'sess-guest', 'user_id' => null, 'payload' => 'e', 'last_activity' => time()],
        ]);

        $callbackSawPersistedHash = false;
        $result = $service->resetPassword(
            target: $target,
            plainPassword: 'SessionClearPass#1',
            afterReset: function () use ($target, &$callbackSawPersistedHash): void {
                $callbackSawPersistedHash = Hash::check(
                    'SessionClearPass#1',
                    (string) $target->fresh()->getRawOriginal('password'),
                );
            },
        );

        $this->assertTrue($callbackSawPersistedHash);
        $this->assertSame(2, $result->sessionsCleared);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->getKey())->count());
        $this->assertSame(2, DB::table('sessions')->where('user_id', $other->getKey())->count());
        $this->assertSame(1, DB::table('sessions')->whereNull('user_id')->count());
        $this->assertSame('tok-other', $other->fresh()->remember_token);

        // Explicit clearSessions=false preserves sessions
        DB::table('sessions')->insert([
            ['id' => 'sess-t-keep', 'user_id' => $target->getKey(), 'payload' => 'f', 'last_activity' => time()],
        ]);
        $keptResult = $service->resetPassword($target, 'SessionKeepPass#2', clearSessions: false);
        $this->assertSame(0, $keptResult->sessionsCleared);
        $this->assertSame(1, DB::table('sessions')->where('id', 'sess-t-keep')->count());

        // Config clear_database_sessions=false also preserves sessions when parameter is null
        config()->set('filament-kit.admin_rescue.clear_database_sessions', false);
        $configKeptResult = $service->resetPassword($target, 'SessionKeepPass#3');
        $this->assertSame(0, $configKeptResult->sessionsCleared);
        $this->assertSame(1, DB::table('sessions')->where('id', 'sess-t-keep')->count());
        config()->set('filament-kit.admin_rescue.clear_database_sessions', true);

        // Model without remember_token column succeeds safely
        $minimal = RescueMinimalAdmin::query()->create([
            'name' => 'Minimal',
            'email' => 'minimal@example.test',
            'password' => Hash::make('OldMinimal123!'),
        ]);
        $minResult = $service->resetPassword($minimal, 'MinimalNewPass#2026');
        $this->assertFalse($minResult->rememberTokenCleared);
        $this->assertTrue(Hash::check('MinimalNewPass#2026', (string) $minimal->fresh()->getRawOriginal('password')));
    }

    public function test_password_reset_result_redacts_secret_and_audit_log_never_leaks_plaintext_or_hash(): void
    {
        $service = app(AdminCredentialRescueService::class);
        $secretManualPassword = 'TopSecretManual#9988';

        $actor = RescueAppAuthAdmin::query()->create([
            'name' => 'Auditor',
            'email' => 'auditor@example.test',
            'password' => Hash::make('AuditorPass123!'),
            'is_super_admin' => true,
        ]);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Audited Target',
            'email' => 'audited@example.test',
            'password' => Hash::make('OldAudited123!'),
        ]);

        $result = $service->resetPassword($target, $secretManualPassword, $actor, ipAddress: '192.0.2.55');
        $newHash = (string) $target->fresh()->getRawOriginal('password');

        // __debugInfo and print_r MUST redact plainPassword to '[REDACTED]'
        $debugInfo = $result->__debugInfo();
        $this->assertSame('[REDACTED]', $debugInfo['plainPassword'] ?? null);
        $printed = print_r($result, true);
        $this->assertStringContainsString('[REDACTED]', $printed);
        $this->assertStringNotContainsString($secretManualPassword, $printed);

        // Audit log MUST record event name and MUST NOT contain plaintext or hash
        $logs = $this->dumpAuditLogs();
        $this->assertStringContainsString('filament_kit.admin_rescue.password_reset', $logs);
        $this->assertStringNotContainsString($secretManualPassword, $logs);
        $this->assertStringNotContainsString($newHash, $logs);

        // Default audit_log_channel=null works cleanly without throwing
        config()->set('filament-kit.admin_rescue.audit_log_channel', null);
        $defaultChannelResult = $service->resetPassword($target, 'NullChannelPass#2026', $actor);
        $this->assertTrue(Hash::check('NullChannelPass#2026', (string) $target->fresh()->getRawOriginal('password')));
        $this->assertSame('NullChannelPass#2026', $defaultChannelResult->plainPassword);
    }

    public function test_reset_password_with_enforce_authorization_blocks_unauthorized_with_zero_mutations(): void
    {
        Event::fake([AdminPasswordWasReset::class]);
        config()->set('session.driver', 'database');

        $service = app(AdminCredentialRescueService::class);
        $originalHash = Hash::make('UntouchedPass123!');

        $ordinary = RescueOrdinaryUser::query()->create([
            'name' => 'Ordinary',
            'email' => 'ord-pw@example.test',
            'password' => Hash::make('OrdPass123!'),
        ]);

        $target = RescueAppAuthAdmin::query()->create([
            'name' => 'Protected Target',
            'email' => 'prot-pw@example.test',
            'password' => $originalHash,
            'remember_token' => 'keep-me',
        ]);

        DB::table('sessions')->insert([
            ['id' => 'sess-prot-1', 'user_id' => $target->getKey(), 'payload' => 'x', 'last_activity' => time()],
        ]);

        $callbackCalled = false;

        try {
            $service->resetPassword(
                target: $target,
                plainPassword: 'AttackerPassword#99',
                actor: $ordinary,
                afterReset: function () use (&$callbackCalled): void {
                    $callbackCalled = true;
                },
                enforceAuthorization: true,
            );
            $this->fail('Expected AuthorizationException for unauthorized password reset.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertFalse($callbackCalled);
        $this->assertSame($originalHash, $target->fresh()->getRawOriginal('password'));
        $this->assertSame('keep-me', $target->fresh()->remember_token);
        $this->assertSame(1, DB::table('sessions')->where('id', 'sess-prot-1')->count());
        Event::assertNotDispatched(AdminPasswordWasReset::class);
    }

    public function test_reset_totp_handles_filament_app_auth_interface_and_column_models_with_zero_secret_leak(): void
    {
        Event::fake([AdminTotpWasReset::class]);
        $service = app(AdminCredentialRescueService::class);

        $actor = RescueAppAuthAdmin::query()->create([
            'name' => 'Super',
            'email' => 'totp-super@example.test',
            'password' => Hash::make('SuperPass123!'),
            'is_super_admin' => true,
        ]);

        // 1. Model implementing HasAppAuthentication + HasAppAuthenticationRecovery
        $appAuthTarget = RescueAppAuthAdmin::query()->create([
            'name' => 'AppAuth Target',
            'email' => 'totp-appauth@example.test',
            'password' => Hash::make('TargetPass123!'),
            'app_authentication_secret' => 'SUPERSECRET-APP-TOTP-KEY-123',
            'app_authentication_recovery_codes' => ['REC-CODE-AAA', 'REC-CODE-BBB'],
        ]);

        $bystander = RescueAppAuthAdmin::query()->create([
            'name' => 'Bystander',
            'email' => 'totp-bystander@example.test',
            'password' => Hash::make('TargetPass123!'),
            'app_authentication_secret' => 'BYSTANDER-SECRET-STAY',
            'app_authentication_recovery_codes' => ['STAY-CODE-1'],
        ]);

        $this->assertTrue($service->hasTotpEnabled($appAuthTarget));
        $afterResetCalled = false;
        $res1 = $service->resetTotp(
            target: $appAuthTarget,
            actor: $actor,
            afterReset: function () use (&$afterResetCalled): void {
                $afterResetCalled = true;
            },
            ipAddress: '198.51.100.10',
        );
        $this->assertTrue($afterResetCalled);
        $this->assertInstanceOf(TotpResetResult::class, $res1);
        $this->assertTrue($res1->hadTotp);

        $freshAppAuth = $appAuthTarget->fresh();
        $this->assertNull($freshAppAuth->getAppAuthenticationSecret());
        $this->assertNull($freshAppAuth->getAppAuthenticationRecoveryCodes());
        $this->assertFalse($service->hasTotpEnabled($freshAppAuth));
        $this->assertSame('BYSTANDER-SECRET-STAY', $bystander->fresh()->getAppAuthenticationSecret());

        // Idempotent second call when already unbound
        $resIdempotent = $service->resetTotp($freshAppAuth, $actor);
        $this->assertFalse($resIdempotent->hadTotp);

        // 2. Model using two_factor_* columns
        $twoFactorTarget = RescueHashedCastAdmin::query()->create([
            'name' => 'TwoFactor Target',
            'email' => 'totp-2fa@example.test',
            'password' => 'TargetPass123!',
            'two_factor_secret' => 'SECRET-2FA-KEY-XYZ',
            'two_factor_recovery_codes' => json_encode(['2FA-REC-1', '2FA-REC-2']),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->assertTrue($service->hasTotpEnabled($twoFactorTarget));
        $res2 = $service->resetTotp($twoFactorTarget, $actor);
        $this->assertTrue($res2->hadTotp);
        $fresh2fa = $twoFactorTarget->fresh();
        $this->assertNull($fresh2fa->two_factor_secret);
        $this->assertNull($fresh2fa->two_factor_recovery_codes);
        $this->assertNull($fresh2fa->two_factor_confirmed_at);
        $this->assertFalse($service->hasTotpEnabled($fresh2fa));

        // 3. Model using totp_* columns
        $totpColTarget = RescueMinimalAdmin::query()->create([
            'name' => 'TotpCol Target',
            'email' => 'totp-col@example.test',
            'password' => Hash::make('TargetPass123!'),
            'totp_secret' => 'SECRET-TOTP-COL-999',
            'totp_recovery_codes' => 'TOTP-REC-999',
            'totp_confirmed_at' => now(),
        ]);

        $this->assertTrue($service->hasTotpEnabled($totpColTarget));
        $res3 = $service->resetTotp($totpColTarget, $actor);
        $this->assertTrue($res3->hadTotp);
        $freshTotpCol = $totpColTarget->fresh();
        $this->assertNull($freshTotpCol->totp_secret);
        $this->assertNull($freshTotpCol->totp_recovery_codes);
        $this->assertNull($freshTotpCol->totp_confirmed_at);
        $this->assertFalse($service->hasTotpEnabled($freshTotpCol));

        // Audit log contains event and leaks ZERO secrets or recovery codes
        $logs = $this->dumpAuditLogs();
        $this->assertStringContainsString('filament_kit.admin_rescue.totp_reset', $logs);
        foreach ([
            'SUPERSECRET-APP-TOTP-KEY-123',
            'REC-CODE-AAA',
            'REC-CODE-BBB',
            'SECRET-2FA-KEY-XYZ',
            '2FA-REC-1',
            'SECRET-TOTP-COL-999',
            'TOTP-REC-999',
        ] as $leakedSecret) {
            $this->assertStringNotContainsString($leakedSecret, $logs);
        }

        Event::assertDispatchedTimes(AdminTotpWasReset::class, 4);

        // Unauthorized attempt with enforceAuthorization=true leaves TOTP untouched
        $ordinary = RescueOrdinaryUser::query()->create([
            'name' => 'Ord',
            'email' => 'ord-totp@example.test',
            'password' => Hash::make('OrdPass123!'),
        ]);
        try {
            $service->resetTotp($bystander, $ordinary, enforceAuthorization: true);
            $this->fail('Expected AuthorizationException for unauthorized TOTP reset.');
        } catch (AuthorizationException) {
            $this->assertSame('BYSTANDER-SECRET-STAY', $bystander->fresh()->getAppAuthenticationSecret());
        }
    }

    public function test_clear_passkeys_isolates_has_many_and_polymorphic_same_id_cross_model_records(): void
    {
        Event::fake([AdminPasskeysWereCleared::class]);
        $service = app(AdminCredentialRescueService::class);

        $actor = RescueAppAuthAdmin::query()->create([
            'name' => 'Admin 1 (Target)',
            'email' => 'pk-admin1@example.test',
            'password' => Hash::make('Pass12345678!'),
            'is_super_admin' => false,
        ]);

        $admin2 = RescueAppAuthAdmin::query()->create([
            'name' => 'Admin 2 (Bystander & Super)',
            'email' => 'pk-admin2@example.test',
            'password' => Hash::make('Pass12345678!'),
            'is_super_admin' => true,
        ]);

        $merchant1 = RescueMerchantUser::query()->create([
            'name' => 'Merchant 1 (Same ID=1 Cross-Model)',
            'email' => 'pk-merchant1@example.test',
            'password' => Hash::make('Pass12345678!'),
        ]);

        $this->assertSame(1, $actor->getKey());
        $this->assertSame(2, $admin2->getKey());
        $this->assertSame(1, $merchant1->getKey());

        // Seed Polymorphic MorphMany passkeys:
        // Admin(id=1): 2 passkeys, Admin(id=2): 2 passkeys, MerchantUser(id=1): 1 passkey
        $actor->passkeys()->createMany([
            ['name' => 'Admin1 Key A', 'credential_id' => 'cred-a1-1'],
            ['name' => 'Admin1 Key B', 'credential_id' => 'cred-a1-2'],
        ]);
        $admin2->passkeys()->createMany([
            ['name' => 'Admin2 Key A', 'credential_id' => 'cred-a2-1'],
            ['name' => 'Admin2 Key B', 'credential_id' => 'cred-a2-2'],
        ]);
        $merchant1->passkeys()->create([
            'name' => 'Merchant1 Key A',
            'credential_id' => 'cred-m1-1',
        ]);

        $this->assertTrue($service->supportsPasskeys($actor));
        $this->assertSame(2, $service->countPasskeys($actor));
        $this->assertSame(2, $service->countPasskeys($admin2));
        $this->assertSame(1, $service->countPasskeys($merchant1));

        // Clear Admin(id=1) passkeys -> MUST NOT delete Admin(id=2) OR MerchantUser(id=1)!
        $afterClearCalled = false;
        $morphRes = $service->clearPasskeys(
            target: $actor,
            actor: $admin2,
            afterClear: function () use (&$afterClearCalled): void {
                $afterClearCalled = true;
            },
            enforceAuthorization: true,
        );
        $this->assertTrue($afterClearCalled);
        $this->assertInstanceOf(PasskeysClearResult::class, $morphRes);
        $this->assertTrue($morphRes->supported);
        $this->assertSame(2, $morphRes->deletedCount);

        $this->assertSame(0, $service->countPasskeys($actor));
        $this->assertSame(2, $service->countPasskeys($admin2), 'Other admin passkeys must remain intact.');
        $this->assertSame(1, $service->countPasskeys($merchant1), 'Same-ID different-model polymorphic passkey must remain intact.');
        $this->assertSame(3, RescueMorphPasskey::query()->count());

        // Idempotent second clear when 0 passkeys
        $morphResAgain = $service->clearPasskeys($actor, $admin2, enforceAuthorization: true);
        $this->assertTrue($morphResAgain->supported);
        $this->assertSame(0, $morphResAgain->deletedCount);

        // HasMany (user_id) isolation test
        $hasManyA = RescueHashedCastAdmin::query()->create([
            'name' => 'HasMany A',
            'email' => 'hm-a@example.test',
            'password' => 'Pass12345678!',
        ]);
        $hasManyB = RescueHashedCastAdmin::query()->create([
            'name' => 'HasMany B',
            'email' => 'hm-b@example.test',
            'password' => 'Pass12345678!',
        ]);
        $hasManyA->passkeys()->createMany([
            ['name' => 'HM A1', 'credential_id' => 'hm-a1'],
            ['name' => 'HM A2', 'credential_id' => 'hm-a2'],
        ]);
        $hasManyB->passkeys()->createMany([
            ['name' => 'HM B1', 'credential_id' => 'hm-b1'],
            ['name' => 'HM B2', 'credential_id' => 'hm-b2'],
        ]);

        $this->assertTrue($service->supportsPasskeys($hasManyA));
        $this->assertSame(2, $service->countPasskeys($hasManyA));

        $hmRes = $service->clearPasskeys($hasManyA, $admin2, enforceAuthorization: true);
        $this->assertTrue($hmRes->supported);
        $this->assertSame(2, $hmRes->deletedCount);
        $this->assertSame(0, $service->countPasskeys($hasManyA));
        $this->assertSame(2, $service->countPasskeys($hasManyB));
        $this->assertSame(2, RescueHasManyPasskey::query()->count());

        // Model without passkeys() method does not crash
        $minimal = RescueMinimalAdmin::query()->create([
            'name' => 'No Passkeys Model',
            'email' => 'no-pk@example.test',
            'password' => Hash::make('Pass12345678!'),
        ]);
        $this->assertFalse($service->supportsPasskeys($minimal));
        $this->assertSame(0, $service->countPasskeys($minimal));

        $unsupportedRes = $service->clearPasskeys($minimal, $admin2);
        $this->assertFalse($unsupportedRes->supported);
        $this->assertSame(0, $unsupportedRes->deletedCount);

        Event::assertDispatchedTimes(AdminPasskeysWereCleared::class, 4);

        // Unauthorized attempt leaves passkeys untouched
        $ordinary = RescueOrdinaryUser::query()->create([
            'name' => 'Ord',
            'email' => 'ord-pk@example.test',
            'password' => Hash::make('Pass12345678!'),
        ]);
        try {
            $service->clearPasskeys($admin2, $ordinary, enforceAuthorization: true);
            $this->fail('Expected AuthorizationException for unauthorized passkeys clear.');
        } catch (AuthorizationException) {
            $this->assertSame(2, $service->countPasskeys($admin2));
        }
    }
}
