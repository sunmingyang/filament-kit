<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Feature;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository as ConcreteConfigRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\PasskeysServiceProvider;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;
use Sunmingyang\FilamentKit\AdminRescue\AdminCredentialRescueService;
use Sunmingyang\FilamentKit\Contracts\ConsoleGuardSettings;
use Sunmingyang\FilamentKit\FilamentKitServiceProvider;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureConsoleHostIsolation;
use Sunmingyang\FilamentKit\Http\Middleware\SyncPanelPasskeyGuard;
use Sunmingyang\FilamentKit\Passkeys\Actions\MultiGuardStorePasskey;
use Sunmingyang\FilamentKit\Passkeys\Actions\MultiGuardVerifyPasskey;
use Sunmingyang\FilamentKit\Passkeys\Concerns\HasIsolatedPasskeys;
use Sunmingyang\FilamentKit\Passkeys\Models\ScopedPasskey;
use Sunmingyang\FilamentKit\Passkeys\PasskeyGuardResolver;
use Sunmingyang\FilamentKit\Security\Listeners\ClearPasskeyMfaSessionState;
use Sunmingyang\FilamentKit\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

final class MultiGuardPasskeyAndOctaneBlindTest extends TestCase
{
    private string $originalPasskeyModel;

    private string $originalUserModel;

    protected function getPackageProviders($app): array
    {
        return array_merge([
            PasskeysServiceProvider::class,
        ], parent::getPackageProviders($app));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));
        $app['config']->set('app.url', 'https://public.worker.test');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('session.driver', 'array');

        $app['config']->set('auth.defaults.guard', 'web');
        $app['config']->set('auth.guards.web', [
            'driver' => 'session',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.guards.admin', [
            'driver' => 'session',
            'provider' => 'admins',
        ]);
        $app['config']->set('auth.guards.merchant', [
            'driver' => 'session',
            'provider' => 'merchants',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model' => BlindKitNonPasskeyUser::class,
        ]);
        $app['config']->set('auth.providers.admins', [
            'driver' => 'eloquent',
            'model' => BlindKitAdminUser::class,
        ]);
        $app['config']->set('auth.providers.merchants', [
            'driver' => 'eloquent',
            'model' => BlindKitMerchantUser::class,
        ]);

        $app['config']->set('passkeys.guard', 'admin');
        $app['config']->set('passkeys.relying_party_id', 'public.worker.test');
        $app['config']->set('passkeys.allowed_origins', ['https://public.worker.test']);
        $app['config']->set('passkeys.relying_party.id', 'public.worker.test');
        $app['config']->set('passkeys.user_handle_secret', 'blind-test-handle-secret-key-2026');
        $app['config']->set('filament-kit.passkeys.enforce_multi_guard_isolation', true);
        $app['config']->set('filament-kit.passkeys.table', 'passkeys');
        $app['config']->set('filament-kit.passkeys.guard_tables', []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalPasskeyModel = Passkeys::passkeyModel();
        $this->originalUserModel = Passkeys::userModel();

        if (! class_exists(RequestReceived::class)) {
            require_once dirname(__DIR__).'/Stubs/OctaneOperationEvents.php';
        }

        if (! class_exists(RequestTerminated::class)) {
            require_once dirname(__DIR__).'/Stubs/OctaneRequestTerminated.php';
        }

        $this->createTestTables();

        PasskeyGuardResolver::flushSchemaCache();
        EnsureConsoleHostIsolation::resetPasskeyConfig($this->app->make('config'));
        SyncPanelPasskeyGuard::resetState($this->app->make('config'));
        WebAuthn::flush();
    }

    protected function tearDown(): void
    {
        Passkeys::usePasskeyModel($this->originalPasskeyModel);
        Passkeys::useUserModel($this->originalUserModel);
        PasskeyGuardResolver::flushSchemaCache();
        EnsureConsoleHostIsolation::resetPasskeyConfig($this->app->make('config'));
        SyncPanelPasskeyGuard::resetState($this->app->make('config'));
        WebAuthn::flush();

        parent::tearDown();
    }

    public function test_public_contract_version_bindings_and_guard_resolver_signatures(): void
    {
        $this->assertSame('0.2.3', FilamentKitServiceProvider::VERSION);
        $this->assertInstanceOf(MultiGuardStorePasskey::class, $this->app->make(StorePasskey::class));
        $this->assertInstanceOf(MultiGuardVerifyPasskey::class, $this->app->make(VerifyPasskey::class));
        $this->assertSame(ScopedPasskey::class, Passkeys::passkeyModel());

        $this->assertSame('admin', PasskeyGuardResolver::activeGuard());
        $this->assertSame(BlindKitAdminUser::class, PasskeyGuardResolver::resolveModelForGuard('admin'));
        $this->assertSame(BlindKitMerchantUser::class, PasskeyGuardResolver::resolveModelForGuard('merchant'));
        $this->assertNull(PasskeyGuardResolver::resolveModelForGuard('ghost_guard'));
        $this->assertSame('passkeys', PasskeyGuardResolver::resolveTableForGuard('admin'));
        $this->assertTrue(PasskeyGuardResolver::tableHasColumn('passkeys', 'user_type'));
        $this->assertTrue(PasskeyGuardResolver::tableHasColumn('passkeys', 'guard_name'));
        $this->assertFalse(PasskeyGuardResolver::tableHasColumn('passkeys', 'non_existent_col'));
    }

    /**
     * Matrix 1: Cross-guard same-ID (Admin #1 vs Merchant #1) 0-byte isolation,
     * real ES256 WebAuthn credential impersonation blocking, and AdminRescue collateral protection.
     */
    public function test_matrix1_cross_guard_same_id_passkey_isolation_blocks_real_signed_impersonation_and_protects_rescue(): void
    {
        $admin1 = BlindKitAdminUser::query()->create([
            'id' => 1,
            'name' => 'Admin One',
            'email' => 'admin1@worker.test',
            'password' => Hash::make('AdminPass!2026'),
            'is_super_admin' => true,
        ]);
        $admin2 = BlindKitAdminUser::query()->create([
            'id' => 2,
            'name' => 'Super Rescue Actor',
            'email' => 'admin2@worker.test',
            'password' => Hash::make('AdminPass!2026'),
            'is_super_admin' => true,
        ]);
        $merchant1 = BlindKitMerchantUser::query()->create([
            'id' => 1,
            'name' => 'Merchant One',
            'email' => 'merchant1@worker.test',
            'password' => Hash::make('MerchantPass!2026'),
        ]);

        $this->assertSame(1, $admin1->getKey());
        $this->assertSame(1, $merchant1->getKey());

        $storeAction = $this->app->make(StorePasskey::class);
        $verifyAction = $this->app->make(VerifyPasskey::class);

        // Register real ES256 passkey for Admin #1 under admin guard
        $this->activatePasskeyGuard('admin', BlindKitAdminUser::class);
        $adminAuth = $this->createVirtualAuthenticator('cred-kit-admin-1');
        $adminRegOptions = ($this->app->make(GenerateRegistrationOptions::class))($admin1);
        $adminPasskey = $storeAction(
            $admin1,
            'Admin TouchID',
            $this->buildAttestationCredential($adminAuth, $adminRegOptions, 'https://public.worker.test', 'public.worker.test'),
            $adminRegOptions,
        );

        // Register real ES256 passkey for Merchant #1 under merchant guard
        $this->activatePasskeyGuard('merchant', BlindKitMerchantUser::class);
        $merchantAuth = $this->createVirtualAuthenticator('cred-kit-merchant-1');
        $merchantRegOptions = ($this->app->make(GenerateRegistrationOptions::class))($merchant1);
        $merchantPasskey = $storeAction(
            $merchant1,
            'Merchant YubiKey',
            $this->buildAttestationCredential($merchantAuth, $merchantRegOptions, 'https://public.worker.test', 'public.worker.test'),
            $merchantRegOptions,
        );

        // Persisted metadata must stamp polymorphic user_type + guard_name strictly
        $this->assertSame(BlindKitAdminUser::class, $adminPasskey->user_type);
        $this->assertSame('admin', $adminPasskey->guard_name);
        $this->assertSame(BlindKitMerchantUser::class, $merchantPasskey->user_type);
        $this->assertSame('merchant', $merchantPasskey->guard_name);

        // Relation & query scope isolation for identical primary key id=1
        $this->assertSame([$adminPasskey->getKey()], $admin1->passkeys()->pluck('id')->all());
        $this->assertSame([$merchantPasskey->getKey()], $merchant1->passkeys()->pluck('id')->all());
        $this->assertSame([$adminPasskey->getKey()], ScopedPasskey::query()->forAuthenticatable($admin1, 'admin')->pluck('id')->all());
        $this->assertSame([$merchantPasskey->getKey()], ScopedPasskey::query()->forAuthenticatable($merchant1, 'merchant')->pluck('id')->all());

        $this->assertTrue($adminPasskey->matchesAuthenticatable($admin1, 'admin'));
        $this->assertFalse($adminPasskey->matchesAuthenticatable($merchant1, 'admin'));
        $this->assertFalse($adminPasskey->matchesAuthenticatable($admin1, 'merchant'));
        $this->assertTrue($merchantPasskey->matchesAuthenticatable($merchant1, 'merchant'));
        $this->assertFalse($merchantPasskey->matchesAuthenticatable($admin1, 'admin'));

        // Attack 1: Under admin guard, Merchant #1's REAL cryptographically signed assertion MUST be rejected
        // in BOTH confirmation mode ($user = $admin1) AND passwordless mode ($user = null).
        $this->activatePasskeyGuard('admin', BlindKitAdminUser::class);
        $verifyOptsAdmin = ($this->app->make(GenerateVerificationOptions::class))($admin1);
        $merchantForgedAssertionForAdmin = $this->buildAssertionCredential(
            $merchantAuth,
            $verifyOptsAdmin,
            'https://public.worker.test',
            'public.worker.test',
            $merchant1->getPasskeyUserHandle(),
        );

        try {
            $verifyAction($merchantForgedAssertionForAdmin, $verifyOptsAdmin, $admin1);
            $this->fail('Merchant #1 credential must NEVER verify as Admin #1 in confirmation mode.');
        } catch (InvalidPasskeyException) {
            $this->addToAssertionCount(1);
        }

        $verifyOptsAdminPasswordless = ($this->app->make(GenerateVerificationOptions::class))(null);
        $merchantPasswordlessOnAdminGuard = $this->buildAssertionCredential(
            $merchantAuth,
            $verifyOptsAdminPasswordless,
            'https://public.worker.test',
            'public.worker.test',
            $merchant1->getPasskeyUserHandle(),
        );

        try {
            $verifyAction($merchantPasswordlessOnAdminGuard, $verifyOptsAdminPasswordless, null);
            $this->fail('Merchant #1 credential must NEVER pass passwordless verification under admin guard.');
        } catch (InvalidPasskeyException) {
            $this->addToAssertionCount(1);
        }

        // Control 1: Admin #1's legitimate real signed assertion MUST succeed in both modes under admin guard
        $adminValidOpts = ($this->app->make(GenerateVerificationOptions::class))($admin1);
        $verifiedAdminConfirm = $verifyAction(
            $this->buildAssertionCredential($adminAuth, $adminValidOpts, 'https://public.worker.test', 'public.worker.test', $admin1->getPasskeyUserHandle()),
            $adminValidOpts,
            $admin1,
        );
        $this->assertSame($adminPasskey->getKey(), $verifiedAdminConfirm->getKey());

        $adminPasswordlessOpts = ($this->app->make(GenerateVerificationOptions::class))(null);
        $verifiedAdminPasswordless = $verifyAction(
            $this->buildAssertionCredential($adminAuth, $adminPasswordlessOpts, 'https://public.worker.test', 'public.worker.test', $admin1->getPasskeyUserHandle()),
            $adminPasswordlessOpts,
            null,
        );
        $this->assertSame($adminPasskey->getKey(), $verifiedAdminPasswordless->getKey());

        // Attack 2: Under merchant guard, Admin #1's REAL cryptographically signed assertion MUST be rejected
        $this->activatePasskeyGuard('merchant', BlindKitMerchantUser::class);
        $verifyOptsMerchant = ($this->app->make(GenerateVerificationOptions::class))($merchant1);
        try {
            $verifyAction(
                $this->buildAssertionCredential($adminAuth, $verifyOptsMerchant, 'https://public.worker.test', 'public.worker.test', $admin1->getPasskeyUserHandle()),
                $verifyOptsMerchant,
                $merchant1,
            );
            $this->fail('Admin #1 credential must NEVER verify as Merchant #1.');
        } catch (InvalidPasskeyException) {
            $this->addToAssertionCount(1);
        }

        $verifyOptsMerchantPasswordless = ($this->app->make(GenerateVerificationOptions::class))(null);
        try {
            $verifyAction(
                $this->buildAssertionCredential($adminAuth, $verifyOptsMerchantPasswordless, 'https://public.worker.test', 'public.worker.test', $admin1->getPasskeyUserHandle()),
                $verifyOptsMerchantPasswordless,
                null,
            );
            $this->fail('Admin #1 credential must NEVER pass passwordless verification under merchant guard.');
        } catch (InvalidPasskeyException) {
            $this->addToAssertionCount(1);
        }

        // Control 2: Merchant #1's legitimate real signed assertion MUST succeed under merchant guard
        $merchantValidOpts = ($this->app->make(GenerateVerificationOptions::class))(null);
        $verifiedMerchant = $verifyAction(
            $this->buildAssertionCredential($merchantAuth, $merchantValidOpts, 'https://public.worker.test', 'public.worker.test', $merchant1->getPasskeyUserHandle()),
            $merchantValidOpts,
            null,
        );
        $this->assertSame($merchantPasskey->getKey(), $verifiedMerchant->getKey());

        // AdminCredentialRescueService clearing Admin #1 passkeys MUST NOT delete Merchant #1 passkey!
        $this->activatePasskeyGuard('admin', BlindKitAdminUser::class);
        $rescueResult = $this->app->make(AdminCredentialRescueService::class)
            ->clearPasskeys($admin1, $admin2, enforceAuthorization: true);

        $this->assertTrue($rescueResult->supported);
        $this->assertSame(1, $rescueResult->deletedCount);
        $this->assertSame(0, $admin1->passkeys()->count());
        $this->assertSame(1, $merchant1->passkeys()->count(), 'Clearing Admin #1 passkeys must NEVER delete Merchant #1 passkeys.');
    }

    /**
     * Matrix 2: Duplicate credential_id rejection across distinct guards + auth lifecycle session scrubbing.
     */
    public function test_matrix2_duplicate_credential_across_guards_rejected_and_auth_events_scrub_mfa_markers(): void
    {
        $admin1 = BlindKitAdminUser::query()->create([
            'id' => 1,
            'name' => 'Admin Dup',
            'email' => 'admin-dup@worker.test',
            'password' => Hash::make('AdminPass!2026'),
            'is_super_admin' => true,
        ]);
        $merchant1 = BlindKitMerchantUser::query()->create([
            'id' => 1,
            'name' => 'Merchant Dup',
            'email' => 'merchant-dup@worker.test',
            'password' => Hash::make('MerchantPass!2026'),
        ]);

        $storeAction = $this->app->make(StorePasskey::class);
        $sharedAuthenticator = $this->createVirtualAuthenticator('shared-hardware-key-raw-id');

        $this->activatePasskeyGuard('admin', BlindKitAdminUser::class);
        $adminRegOpts = ($this->app->make(GenerateRegistrationOptions::class))($admin1);
        $storeAction(
            $admin1,
            'Admin Hardware Key',
            $this->buildAttestationCredential($sharedAuthenticator, $adminRegOpts, 'https://public.worker.test', 'public.worker.test'),
            $adminRegOpts,
        );

        // Attempting to register the exact same credential_id on Merchant #1 MUST fail cleanly
        $this->activatePasskeyGuard('merchant', BlindKitMerchantUser::class);
        $merchantRegOpts = ($this->app->make(GenerateRegistrationOptions::class))($merchant1);

        try {
            $storeAction(
                $merchant1,
                'Replayed Hardware Key',
                $this->buildAttestationCredential($sharedAuthenticator, $merchantRegOpts, 'https://public.worker.test', 'public.worker.test'),
                $merchantRegOpts,
            );
            $this->fail('Duplicate credential_id across different guards MUST throw InvalidPasskeyException.');
        } catch (InvalidPasskeyException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $admin1->passkeys()->count());
        $this->assertSame(0, $merchant1->passkeys()->count());

        // Session MFA state scrubbing on all 4 auth lifecycle events with same ID=1 across guards
        $session = $this->app['session']->driver();
        $session->start();
        $request = Request::create('https://public.worker.test/login', 'POST');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $events = [
            new Login('merchant', $merchant1, false),
            new Logout('admin', $admin1),
            new CurrentDeviceLogout('merchant', $merchant1),
            new Failed('admin', $admin1, ['email' => $admin1->email]),
        ];

        foreach ($events as $event) {
            $session->put([
                ClearPasskeyMfaSessionState::MFA_VERIFIED_PREFIX.'1' => true,
                ClearPasskeyMfaSessionState::MFA_VERIFIED_PREFIX.'42' => true,
                'passkey.mfa_user' => 'encrypted-stale',
                'passkey.verification_options' => '{"challenge":"stale-v"}',
                'passkey.registration_options' => '{"challenge":"stale-r"}',
                'unrelated.business_key' => 'must-survive',
            ]);

            Event::dispatch($event);

            $this->assertFalse($session->has(ClearPasskeyMfaSessionState::MFA_VERIFIED_PREFIX.'1'));
            $this->assertFalse($session->has(ClearPasskeyMfaSessionState::MFA_VERIFIED_PREFIX.'42'));
            $this->assertFalse($session->has('passkey.mfa_user'));
            $this->assertFalse($session->has('passkey.verification_options'));
            $this->assertFalse($session->has('passkey.registration_options'));
            $this->assertSame('must-survive', $session->get('unrelated.business_key'));
        }
    }

    /**
     * Matrix 3: Extreme & malformed boundaries:
     * - Loose PHP key comparison bypass resistance ('1abc', '01', 0, '', null)
     * - Tampered user_type (non-existent class / non-PasskeyUser) & tampered guard_name
     * - Reverse-proxy plain HTTP request never leaks http:// into allowed_origins
     * - Per-guard physical table routing via filament-kit.passkeys.guard_tables
     */
    public function test_matrix3_malformed_boundaries_loose_key_tampered_types_https_origin_and_physical_guard_tables(): void
    {
        $admin1 = BlindKitAdminUser::query()->create([
            'id' => 1,
            'name' => 'Admin Boundary',
            'email' => 'admin-boundary@worker.test',
            'password' => Hash::make('AdminPass!2026'),
            'is_super_admin' => true,
        ]);

        // 1. Loose typing primary key bypass checks ('1abc' == 1, '01' == 1, 0, '', null)
        $scoped = new ScopedPasskey([
            'name' => 'Key One',
            'credential_id' => 'cred-boundary-1',
            'credential' => ['id' => 'cred-boundary-1'],
            'user_type' => BlindKitAdminUser::class,
            'user_id' => 1,
            'guard_name' => 'admin',
        ]);

        $this->assertTrue($scoped->matchesAuthenticatable($admin1, 'admin'));

        foreach (['1abc', '01', '1 ', '', null] as $malformedKey) {
            $forgedUser = new BlindKitAdminUser;
            $forgedUser->setKeyType('string');
            $forgedUser->setRawAttributes(['id' => $malformedKey]);

            $this->assertSame($malformedKey, $forgedUser->getAuthIdentifier());
            $this->assertFalse(
                $scoped->matchesAuthenticatable($forgedUser, 'admin'),
                'Malformed primary key ['.var_export($malformedKey, true).'] must NEVER loosely match user_id=1.',
            );
        }

        $zeroIntUser = new BlindKitAdminUser;
        $zeroIntUser->setRawAttributes(['id' => 0]);
        $this->assertSame(0, $zeroIntUser->getAuthIdentifier());
        $this->assertFalse($scoped->matchesAuthenticatable($zeroIntUser, 'admin'));

        $zeroIdPasskey = new ScopedPasskey([
            'name' => 'Key Zero',
            'credential_id' => 'cred-boundary-0',
            'credential' => ['id' => 'cred-boundary-0'],
            'user_type' => BlindKitAdminUser::class,
            'user_id' => 0,
            'guard_name' => 'admin',
        ]);

        foreach (['', null, '0abc', false] as $zeroAdjacentKey) {
            $generic = new GenericUser(['id' => $zeroAdjacentKey]);
            $this->assertFalse($zeroIdPasskey->matchesAuthenticatable($generic, 'admin'));
        }

        // 2. Tampered user_type (non-existent class / non-PasskeyUser) and tampered guard_name MUST fail VerifyPasskey
        $this->activatePasskeyGuard('admin', BlindKitAdminUser::class);
        $verifyAction = $this->app->make(VerifyPasskey::class);
        $storeAction = $this->app->make(StorePasskey::class);

        $tamperAuthA = $this->createVirtualAuthenticator('tamper-ghost-class-cred');
        $regOptsA = ($this->app->make(GenerateRegistrationOptions::class))($admin1);
        $pkGhost = $storeAction(
            $admin1,
            'Ghost Candidate',
            $this->buildAttestationCredential($tamperAuthA, $regOptsA, 'https://public.worker.test', 'public.worker.test'),
            $regOptsA,
        );
        DB::table('passkeys')->where('id', $pkGhost->getKey())->update([
            'user_type' => 'App\\Models\\NonExistentGhostModel',
        ]);

        $tamperAuthB = $this->createVirtualAuthenticator('tamper-non-passkey-user-cred');
        $regOptsB = ($this->app->make(GenerateRegistrationOptions::class))($admin1);
        $pkNonPasskey = $storeAction(
            $admin1,
            'NonPasskey Candidate',
            $this->buildAttestationCredential($tamperAuthB, $regOptsB, 'https://public.worker.test', 'public.worker.test'),
            $regOptsB,
        );
        DB::table('passkeys')->where('id', $pkNonPasskey->getKey())->update([
            'user_type' => BlindKitNonPasskeyUser::class,
        ]);

        $tamperAuthC = $this->createVirtualAuthenticator('tamper-wrong-guard-cred');
        $regOptsC = ($this->app->make(GenerateRegistrationOptions::class))($admin1);
        $pkWrongGuard = $storeAction(
            $admin1,
            'WrongGuard Candidate',
            $this->buildAttestationCredential($tamperAuthC, $regOptsC, 'https://public.worker.test', 'public.worker.test'),
            $regOptsC,
        );
        DB::table('passkeys')->where('id', $pkWrongGuard->getKey())->update([
            'guard_name' => 'merchant',
        ]);

        foreach ([$tamperAuthA, $tamperAuthB, $tamperAuthC] as $label => $tamperedAuth) {
            $opts = ($this->app->make(GenerateVerificationOptions::class))(null);
            $assertion = $this->buildAssertionCredential($tamperedAuth, $opts, 'https://public.worker.test', 'public.worker.test', $admin1->getPasskeyUserHandle());

            try {
                $verifyAction($assertion, $opts, null);
                $this->fail("Tampered passkey case [{$label}] must throw InvalidPasskeyException in passwordless mode.");
            } catch (InvalidPasskeyException) {
                $this->addToAssertionCount(1);
            }

            try {
                $verifyAction($assertion, $opts, $admin1);
                $this->fail("Tampered passkey case [{$label}] must throw InvalidPasskeyException in user-bound mode.");
            } catch (InvalidPasskeyException) {
                $this->addToAssertionCount(1);
            }
        }

        // 3. Plain HTTP behind reverse proxy with configured non-loopback allowedHost MUST NOT include http:// origin
        $this->bindConsoleSettings(allowedHost: 'ops.prod.test');
        $hostMiddleware = $this->app->make(EnsureConsoleHostIsolation::class);
        $httpProxyRequest = Request::create('http://ops.prod.test/admin/passkeys/login/options', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_HOST' => 'evil.attacker.test',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]);

        $capturedOrigins = null;
        $capturedRpId = null;
        $hostMiddleware->handle($httpProxyRequest, static function () use (&$capturedOrigins, &$capturedRpId): Response {
            $capturedRpId = Passkeys::relyingPartyId();
            $capturedOrigins = Passkeys::allowedOrigins();

            return new Response('ok');
        });
        $hostMiddleware->terminate($httpProxyRequest, new Response('ok'));

        $this->assertSame('ops.prod.test', $capturedRpId);
        $this->assertSame(['https://ops.prod.test'], $capturedOrigins);

        // 4. Per-guard physical table routing via filament-kit.passkeys.guard_tables
        config()->set('filament-kit.passkeys.guard_tables', [
            'admin' => 'passkeys',
            'merchant' => 'merchant_passkeys',
        ]);
        PasskeyGuardResolver::flushSchemaCache();

        $this->assertSame('passkeys', PasskeyGuardResolver::resolveTableForGuard('admin'));
        $this->assertSame('merchant_passkeys', PasskeyGuardResolver::resolveTableForGuard('merchant'));

        $merchant1 = BlindKitMerchantUser::query()->create([
            'id' => 1,
            'name' => 'Merchant Sharded',
            'email' => 'merchant-shard@worker.test',
            'password' => Hash::make('MerchantPass!2026'),
        ]);

        $this->activatePasskeyGuard('merchant', BlindKitMerchantUser::class);
        $shardMerchantAuth = $this->createVirtualAuthenticator('cred-merchant-physical-table');
        $shardRegOpts = ($this->app->make(GenerateRegistrationOptions::class))($merchant1);
        $shardPasskey = $storeAction(
            $merchant1,
            'Sharded Merchant Key',
            $this->buildAttestationCredential($shardMerchantAuth, $shardRegOpts, 'https://public.worker.test', 'public.worker.test'),
            $shardRegOpts,
        );

        $this->assertSame('merchant_passkeys', $shardPasskey->getTable());
        $this->assertSame(1, DB::table('merchant_passkeys')->where('credential_id', $shardPasskey->credential_id)->count());
        $this->assertSame(0, DB::table('passkeys')->where('credential_id', $shardPasskey->credential_id)->count());

        // Under merchant guard, verification succeeds from merchant_passkeys
        $shardVerifyOpts = ($this->app->make(GenerateVerificationOptions::class))(null);
        $verifiedShard = $verifyAction(
            $this->buildAssertionCredential($shardMerchantAuth, $shardVerifyOpts, 'https://public.worker.test', 'public.worker.test', $merchant1->getPasskeyUserHandle()),
            $shardVerifyOpts,
            null,
        );
        $this->assertSame($shardPasskey->credential_id, $verifiedShard->credential_id);

        // Under admin guard, merchant_passkeys credential is invisible & strictly rejected
        $this->activatePasskeyGuard('admin', BlindKitAdminUser::class);
        $adminCrossTableOpts = ($this->app->make(GenerateVerificationOptions::class))(null);
        try {
            $verifyAction(
                $this->buildAssertionCredential($shardMerchantAuth, $adminCrossTableOpts, 'https://public.worker.test', 'public.worker.test', $merchant1->getPasskeyUserHandle()),
                $adminCrossTableOpts,
                null,
            );
            $this->fail('Merchant physical table credential must NEVER resolve under admin guard.');
        } catch (InvalidPasskeyException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Matrix 4: Octane RequestReceived sandbox clone + interleaved SyncPanelPasskeyGuard
     * (Guard A -> exception -> Guard B -> disallowed host 404 -> RequestTerminated) zero state bleed.
     */
    public function test_matrix4_octane_sandbox_clone_and_sync_panel_passkey_guard_interleaved_zero_bleed(): void
    {
        $baseConfig = $this->app->make('config');
        $baseConfig->set('app.url', 'https://public.worker.test');
        $baseConfig->set('passkeys.relying_party_id', 'public.worker.test');
        $baseConfig->set('passkeys.allowed_origins', ['https://public.worker.test']);
        $baseConfig->set('passkeys.relying_party.id', 'public.worker.test');
        $baseConfig->set('passkeys.guard', 'web');
        Passkeys::useUserModel(BlindKitNonPasskeyUser::class);

        // Prime Config Facade cache on worker boot
        $this->assertSame('public.worker.test', Config::get('passkeys.relying_party_id'));

        $this->bindConsoleSettings(allowedHost: 'ops-a.worker.test');

        // Simulate Octane cloning configuration sandbox on RequestReceived
        $sandboxConfig = new ConcreteConfigRepository($baseConfig->all());
        $this->app->instance('config', $sandboxConfig);
        Event::dispatch(new RequestReceived($this->app, $this->app));

        $hostMiddleware = $this->app->make(EnsureConsoleHostIsolation::class);
        $guardMiddleware = $this->app->make(SyncPanelPasskeyGuard::class);

        // 1. Request A (admin guard + allowed console host)
        $reqA = Request::create('http://ops-a.worker.test/admin/passkeys/login/options', 'GET');
        $snapA = [];
        $resA = $hostMiddleware->handle($reqA, static function (Request $req) use ($guardMiddleware, &$snapA): Response {
            return $guardMiddleware->handle($req, static function () use (&$snapA): Response {
                $snapA = [
                    'rp_id' => Passkeys::relyingPartyId(),
                    'origins' => Passkeys::allowedOrigins(),
                    'guard' => Config::get('passkeys.guard'),
                    'model' => Passkeys::userModel(),
                ];

                return new Response('ok-a');
            }, 'admin');
        });
        $guardMiddleware->terminate($reqA, $resA);
        $hostMiddleware->terminate($reqA, $resA);

        $this->assertSame('ops-a.worker.test', $snapA['rp_id']);
        $this->assertSame(['https://ops-a.worker.test'], $snapA['origins']);
        $this->assertSame('admin', $snapA['guard']);
        $this->assertSame(BlindKitAdminUser::class, $snapA['model']);

        // Immediately after terminate -> baseline restored
        $this->assertSame('public.worker.test', Config::get('passkeys.relying_party_id'));
        $this->assertSame(['https://public.worker.test'], Config::get('passkeys.allowed_origins'));
        $this->assertSame('web', Config::get('passkeys.guard'));
        $this->assertSame(BlindKitNonPasskeyUser::class, Passkeys::userModel());

        // 2. Request B (merchant guard) throws uncaught exception -> MUST restore immediately even without terminate()
        $reqB = Request::create('https://public.worker.test/merchant/passkeys', 'GET');
        $snapB = [];
        try {
            $guardMiddleware->handle($reqB, static function () use (&$snapB): Response {
                $snapB = [
                    'guard' => Config::get('passkeys.guard'),
                    'model' => Passkeys::userModel(),
                ];

                throw new RuntimeException('simulated merchant crash');
            }, 'merchant');
            $this->fail('Expected RuntimeException from merchant request.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame('merchant', $snapB['guard']);
        $this->assertSame(BlindKitMerchantUser::class, $snapB['model']);
        $this->assertSame('web', Config::get('passkeys.guard'));
        $this->assertSame(BlindKitNonPasskeyUser::class, Passkeys::userModel());

        // 3. Rapid alternating Guard A -> Guard B -> Guard A -> Guard B sequence
        foreach (['admin' => BlindKitAdminUser::class, 'merchant' => BlindKitMerchantUser::class] as $guardName => $expectedModel) {
            $req = Request::create("https://public.worker.test/{$guardName}", 'GET');
            $seen = [];
            $resp = $guardMiddleware->handle($req, static function () use (&$seen): Response {
                $seen = [
                    'guard' => Config::get('passkeys.guard'),
                    'model' => Passkeys::userModel(),
                ];

                return new Response('ok');
            }, $guardName);
            $guardMiddleware->terminate($req, $resp);

            $this->assertSame($guardName, $seen['guard']);
            $this->assertSame($expectedModel, $seen['model']);
            $this->assertSame('web', Config::get('passkeys.guard'));
            $this->assertSame(BlindKitNonPasskeyUser::class, Passkeys::userModel());
        }

        // 4. Disallowed host with forged X-Forwarded-Host -> 404 AND zero config bleed
        $evilReq = Request::create('https://evil.worker.test/admin', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_HOST' => 'ops-a.worker.test',
            'HTTP_X_ORIGINAL_HOST' => 'ops-a.worker.test',
        ]);
        try {
            $hostMiddleware->handle($evilReq, static fn (): Response => new Response('never'));
            $this->fail('Disallowed host with forged X-Forwarded-Host must throw NotFoundHttpException.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        // 5. Octane RequestTerminated leaves both sandbox & base worker config pristine
        Event::dispatch(new RequestTerminated);

        $this->assertSame('public.worker.test', Config::get('passkeys.relying_party_id'));
        $this->assertSame(['https://public.worker.test'], Config::get('passkeys.allowed_origins'));
        $this->assertSame('public.worker.test', Config::get('passkeys.relying_party.id'));
        $this->assertSame('web', Config::get('passkeys.guard'));
        $this->assertSame(BlindKitNonPasskeyUser::class, Passkeys::userModel());
        $this->assertSame('public.worker.test', $baseConfig->get('passkeys.relying_party_id'));
        $this->assertSame(['https://public.worker.test'], $baseConfig->get('passkeys.allowed_origins'));
    }

    private function createTestTables(): void
    {
        Schema::dropIfExists('merchant_passkeys');
        Schema::dropIfExists('passkeys');
        Schema::dropIfExists('blind_kit_admins');
        Schema::dropIfExists('blind_kit_merchants');

        Schema::create('blind_kit_admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_super_admin')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('blind_kit_merchants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        foreach (['passkeys', 'merchant_passkeys'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->string('user_type', 191)->nullable();
                $table->unsignedBigInteger('user_id');
                $table->string('guard_name', 64)->nullable();
                $table->string('name');
                $table->string('credential_id')->unique();
                $table->json('credential');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * @param  class-string<PasskeyUser>  $userModel
     */
    private function activatePasskeyGuard(string $guard, string $userModel): void
    {
        config()->set('passkeys.guard', $guard);
        Passkeys::useUserModel($userModel);
    }

    private function bindConsoleSettings(?string $allowedHost, string $entryPath = 'admin'): void
    {
        $this->app->bind(ConsoleGuardSettings::class, static fn (): ConsoleGuardSettings => new class($entryPath, $allowedHost) implements ConsoleGuardSettings
        {
            public function __construct(
                private readonly string $path,
                private readonly ?string $host,
            ) {}

            public function entryPath(): string
            {
                return $this->path;
            }

            public function allowedHost(): ?string
            {
                return $this->host;
            }

            public function isMfaRequired(): bool
            {
                return true;
            }
        });
    }

    /**
     * @return array{rawId: string, privateKey: \OpenSSLAsymmetricKey, cosePublicKey: string, counter: int}
     */
    private function createVirtualAuthenticator(string $rawId): array
    {
        $privateKey = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($privateKey === false) {
            throw new RuntimeException('Failed to generate P-256 keypair for virtual WebAuthn authenticator.');
        }

        $details = openssl_pkey_get_details($privateKey);
        if (! is_array($details) || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Failed to extract EC coordinates.');
        }

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        // RFC 8949 CBOR COSE_Key map: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        $cosePublicKey = "\xa5"
            ."\x01\x02"
            ."\x03\x26"
            ."\x20\x01"
            ."\x21\x58\x20".$x
            ."\x22\x58\x20".$y;

        return [
            'rawId' => $rawId,
            'privateKey' => $privateKey,
            'cosePublicKey' => $cosePublicKey,
            'counter' => 0,
        ];
    }

    /**
     * @param  array{rawId: string, privateKey: \OpenSSLAsymmetricKey, cosePublicKey: string, counter: int}  $authenticator
     */
    private function buildAttestationCredential(
        array $authenticator,
        PublicKeyCredentialCreationOptions $options,
        string $origin,
        string $rpId,
    ): PublicKeyCredential {
        $rpIdHash = hash('sha256', $rpId, true);
        $flags = chr(0x45); // UP | UV | AT
        $signCount = pack('N', 0);
        $aaguid = str_repeat("\0", 16);
        $rawId = $authenticator['rawId'];
        $authData = $rpIdHash.$flags.$signCount.$aaguid.pack('n', strlen($rawId)).$rawId.$authenticator['cosePublicKey'];

        $attestationObject = "\xa3"
            ."\x63fmt\x64none"
            ."\x67attStmt\xa0"
            ."\x68authData".$this->cborByteString($authData);

        $clientDataJson = json_encode([
            'type' => 'webauthn.create',
            'challenge' => Base64UrlSafe::encodeUnpadded($options->challenge),
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $payload = json_encode([
            'id' => Base64UrlSafe::encodeUnpadded($rawId),
            'rawId' => Base64UrlSafe::encodeUnpadded($rawId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJson),
                'attestationObject' => Base64UrlSafe::encodeUnpadded($attestationObject),
                'transports' => ['internal'],
            ],
        ], JSON_THROW_ON_ERROR);

        return WebAuthn::fromJson($payload, PublicKeyCredential::class);
    }

    /**
     * @param  array{rawId: string, privateKey: \OpenSSLAsymmetricKey, cosePublicKey: string, counter: int}  $authenticator
     */
    private function buildAssertionCredential(
        array &$authenticator,
        PublicKeyCredentialRequestOptions $options,
        string $origin,
        string $rpId,
        string $userHandle,
    ): PublicKeyCredential {
        $authenticator['counter']++;
        $rpIdHash = hash('sha256', $rpId, true);
        $flags = chr(0x05); // UP | UV
        $signCount = pack('N', $authenticator['counter']);
        $authData = $rpIdHash.$flags.$signCount;

        $clientDataJson = json_encode([
            'type' => 'webauthn.get',
            'challenge' => Base64UrlSafe::encodeUnpadded($options->challenge),
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $signature = '';
        $signed = openssl_sign(
            $authData.hash('sha256', $clientDataJson, true),
            $signature,
            $authenticator['privateKey'],
            OPENSSL_ALGO_SHA256,
        );

        if (! $signed) {
            throw new RuntimeException('Failed to sign WebAuthn assertion.');
        }

        $rawId = $authenticator['rawId'];
        $payload = json_encode([
            'id' => Base64UrlSafe::encodeUnpadded($rawId),
            'rawId' => Base64UrlSafe::encodeUnpadded($rawId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJson),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($userHandle),
            ],
        ], JSON_THROW_ON_ERROR);

        return WebAuthn::fromJson($payload, PublicKeyCredential::class);
    }

    private function cborByteString(string $bytes): string
    {
        $len = strlen($bytes);
        if ($len < 24) {
            return chr(0x40 | $len).$bytes;
        }
        if ($len < 256) {
            return "\x58".chr($len).$bytes;
        }

        return "\x59".pack('n', $len).$bytes;
    }
}

final class BlindKitAdminUser extends Authenticatable implements PasskeyUser
{
    use HasIsolatedPasskeys;

    protected $table = 'blind_kit_admins';

    protected $guarded = [];

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }

    public function passkeyGuardName(): string
    {
        return 'admin';
    }
}

final class BlindKitMerchantUser extends Authenticatable implements PasskeyUser
{
    use HasIsolatedPasskeys;

    protected $table = 'blind_kit_merchants';

    protected $guarded = [];

    public function passkeyGuardName(): string
    {
        return 'merchant';
    }
}

final class BlindKitNonPasskeyUser extends Authenticatable
{
    protected $table = 'blind_kit_merchants';

    protected $guarded = [];
}
