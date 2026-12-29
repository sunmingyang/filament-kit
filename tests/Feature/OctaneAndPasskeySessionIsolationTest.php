<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Feature;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository as ConcreteConfigRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use RuntimeException;
use Sunmingyang\FilamentKit\Contracts\ConsoleGuardSettings;
use Sunmingyang\FilamentKit\FilamentKitServiceProvider;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureConsoleHostIsolation;
use Sunmingyang\FilamentKit\Security\Listeners\ClearPasskeyMfaSessionState;
use Sunmingyang\FilamentKit\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class OctaneAndPasskeySessionIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(RequestReceived::class)) {
            require_once dirname(__DIR__).'/Stubs/OctaneOperationEvents.php';
        }

        if (! class_exists(RequestTerminated::class)) {
            require_once dirname(__DIR__).'/Stubs/OctaneRequestTerminated.php';
        }

        (new FilamentKitServiceProvider($this->app))->boot();
    }

    public function test_package_version_metadata_is_0_2_3(): void
    {
        $this->assertSame('0.2.3', FilamentKitServiceProvider::VERSION);
    }

    public function test_octane_config_sandbox_clone_does_not_regress_passkey_rpid_to_app_url_or_leak_http_origin(): void
    {
        $baseConfig = $this->app->make('config');
        $baseConfig->set('app.url', 'https://public.example.com');
        $baseConfig->set('passkeys.relying_party_id', 'public.example.com');
        $baseConfig->set('passkeys.allowed_origins', ['https://public.example.com']);
        $baseConfig->set('passkeys.relying_party.id', 'public.example.com');

        // Prime Config Facade static cache on pre-clone base config instance.
        $this->assertSame('public.example.com', Config::get('passkeys.relying_party_id'));

        $this->bindConsoleSettings(allowedHost: 'ops.example.com');

        // Simulate Octane CreateConfigurationSandbox cloning $app['config'] for a new request.
        $sandboxConfig = new ConcreteConfigRepository($baseConfig->all());
        $this->app->instance('config', $sandboxConfig);
        Event::dispatch(new RequestReceived($this->app, $this->app));

        $middleware = $this->app->make(EnsureConsoleHostIsolation::class);

        // Simulate reverse proxy forwarding plain http:// internally when allowedHost is configured.
        $capturedDuringRequest = [];
        $response = $middleware->handle(
            Request::create('http://ops.example.com/admin/passkeys/login/options', 'GET'),
            static function () use (&$capturedDuringRequest): Response {
                $capturedDuringRequest['facade_rp_id'] = Config::get('passkeys.relying_party_id');
                $capturedDuringRequest['facade_spatie_rp_id'] = Config::get('passkeys.relying_party.id');
                $capturedDuringRequest['facade_origins'] = Config::get('passkeys.allowed_origins');

                return new Response('ok');
            },
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ops.example.com', $capturedDuringRequest['facade_rp_id']);
        $this->assertSame('ops.example.com', $capturedDuringRequest['facade_spatie_rp_id']);
        $this->assertSame(['https://ops.example.com'], $capturedDuringRequest['facade_origins']);

        // Base worker config MUST remain untouched.
        $this->assertSame('public.example.com', $baseConfig->get('passkeys.relying_party_id'));
        $this->assertSame(['https://public.example.com'], $baseConfig->get('passkeys.allowed_origins'));

        // Dispatching RequestTerminated restores sandbox config back to baseline for subsequent non-admin tasks.
        Event::dispatch(new RequestTerminated);

        $this->assertSame('public.example.com', Config::get('passkeys.relying_party_id'));
        $this->assertSame(['https://public.example.com'], Config::get('passkeys.allowed_origins'));
        $this->assertSame('public.example.com', Config::get('passkeys.relying_party.id'));
    }

    public function test_octane_interleaved_hosts_disallowed_host_and_downstream_exception_leave_zero_passkey_bleed(): void
    {
        config()->set('passkeys.relying_party_id', 'portal.example.com');
        config()->set('passkeys.allowed_origins', ['https://portal.example.com']);
        config()->set('passkeys.relying_party.id', 'portal.example.com');

        // Reusing a single middleware instance across dynamically rotated DB settings must still read fresh policy.
        $middleware = $this->app->make(EnsureConsoleHostIsolation::class);

        $this->bindConsoleSettings(allowedHost: 'ops-primary.example.com');
        $middleware->handle(
            Request::create('https://ops-primary.example.com/admin', 'GET'),
            static fn (): Response => new Response('ok-1'),
        );
        $this->assertSame('ops-primary.example.com', Config::get('passkeys.relying_party_id'));

        // Rotate allowed host in DB settings without re-instantiating middleware.
        $this->bindConsoleSettings(allowedHost: 'ops-secondary.example.com');
        $middleware->handle(
            Request::create('https://ops-secondary.example.com/admin', 'GET'),
            static fn (): Response => new Response('ok-2'),
        );
        $this->assertSame('ops-secondary.example.com', Config::get('passkeys.relying_party_id'));
        $this->assertSame(['https://ops-secondary.example.com'], Config::get('passkeys.allowed_origins'));

        // Disallowed host request resets previous console RP ID back to baseline before aborting 404.
        try {
            $middleware->handle(
                Request::create('https://evil.example.com/admin', 'GET'),
                static fn (): Response => new Response('never'),
            );
            $this->fail('Expected NotFoundHttpException on disallowed host.');
        } catch (NotFoundHttpException) {
            // expected
        }

        $this->assertSame('portal.example.com', Config::get('passkeys.relying_party_id'));
        $this->assertSame(['https://portal.example.com'], Config::get('passkeys.allowed_origins'));

        // Uncaught exception inside downstream handler also restores baseline config immediately.
        try {
            $middleware->handle(
                Request::create('https://ops-secondary.example.com/admin', 'GET'),
                static function (): Response {
                    throw new RuntimeException('downstream failure');
                },
            );
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame('portal.example.com', Config::get('passkeys.relying_party_id'));
        $this->assertSame(['https://portal.example.com'], Config::get('passkeys.allowed_origins'));
    }

    public function test_auth_lifecycle_events_purge_cross_guard_same_id_passkey_mfa_session_markers(): void
    {
        $session = $this->app['session']->driver();
        $session->start();

        $request = Request::create('https://ops.example.com/login', 'POST');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $webCustomerId1 = new GenericUser(['id' => 1, 'email' => 'customer1@example.com']);
        $adminId1 = new GenericUser(['id' => 1, 'email' => 'admin1@example.com']);

        $events = [
            'cross_guard_web_login_same_id_1' => new Login('web', $webCustomerId1, false),
            'admin_logout_same_id_1' => new Logout('admin', $adminId1),
            'current_device_logout' => new CurrentDeviceLogout('web', $webCustomerId1),
            'failed_login_attempt' => new Failed('admin', $adminId1, ['email' => 'admin1@example.com']),
        ];

        foreach ($events as $scenario => $event) {
            $session->put([
                'passkey.mfa_user' => 'encrypted-admin-1',
                'passkey.verification_options' => '{"challenge":"verify-1"}',
                'passkey.registration_options' => '{"challenge":"register-1"}',
                ClearPasskeyMfaSessionState::MFA_VERIFIED_PREFIX.'1' => true,
                ClearPasskeyMfaSessionState::MFA_VERIFIED_PREFIX.'99' => true,
                'business.cart_id' => 'keep-intact',
            ]);

            Event::dispatch($event);

            $this->assertFalse($session->has('passkey.mfa_user'), "Scenario [{$scenario}] leaked passkey.mfa_user");
            $this->assertFalse($session->has('passkey.verification_options'), "Scenario [{$scenario}] leaked passkey.verification_options");
            $this->assertFalse($session->has('passkey.registration_options'), "Scenario [{$scenario}] leaked passkey.registration_options");
            $this->assertFalse($session->has('filament-passkeys.mfa-verified.1'), "Scenario [{$scenario}] leaked mfa-verified.1");
            $this->assertFalse($session->has('filament-passkeys.mfa-verified.99'), "Scenario [{$scenario}] leaked mfa-verified.99");
            $this->assertSame('keep-intact', $session->get('business.cart_id'), "Scenario [{$scenario}] clobbered unrelated session state");
        }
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
}
