<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Sunmingyang\FilamentKit\Contracts\ConsoleGuardSettings;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureConsoleHostIsolation;
use Sunmingyang\FilamentKit\Security\ConsoleHostPolicy;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ConsoleGuardTest extends TestCase
{
    public function test_entry_path_sanitizes_invalid_values(): void
    {
        $valid = new ConsoleHostPolicy($this->makeSettings(entryPath: 'ops-secret_9'));
        $this->assertSame('ops-secret_9', $valid->resolveEntryPath());

        $withSlash = new ConsoleHostPolicy($this->makeSettings(entryPath: 'admin/../../etc'));
        $this->assertSame('admin', $withSlash->resolveEntryPath());

        $tooLong = new ConsoleHostPolicy($this->makeSettings(entryPath: str_repeat('a', 80)));
        $this->assertSame('admin', $tooLong->resolveEntryPath());
    }

    public function test_middleware_aborts_404_on_disallowed_host_and_fail_closes_in_production(): void
    {
        $middleware = new EnsureConsoleHostIsolation(
            new ConsoleHostPolicy($this->makeSettings(allowedHost: 'ops.example.com')),
            $this->app->make('config'),
        );

        $this->expectException(NotFoundHttpException::class);
        $middleware->handle(Request::create('https://evil.example.com/admin', 'GET'), static fn (): Response => new Response('ok'));
    }

    public function test_production_unconfigured_host_fail_closes_by_default(): void
    {
        $policy = new ConsoleHostPolicy($this->makeSettings(allowedHost: null), allowUnconfiguredHostInLocal: true);

        $this->assertFalse($policy->isRequestHostAllowed(Request::create('https://any.example.com/admin', 'GET'), isLocalOrTesting: false));
        $this->assertTrue($policy->isRequestHostAllowed(Request::create('https://any.example.com/admin', 'GET'), isLocalOrTesting: true));
    }

    public function test_middleware_injects_both_passkey_driver_configs_without_cross_request_leak(): void
    {
        $config = $this->app->make('config');
        $policyA = new ConsoleHostPolicy($this->makeSettings(allowedHost: 'a.example.com'));
        $middlewareA = new EnsureConsoleHostIsolation($policyA, $config);

        $responseA = $middlewareA->handle(
            Request::create('https://a.example.com/admin', 'GET'),
            static fn (): Response => new Response('ok'),
        );
        $this->assertSame(200, $responseA->getStatusCode());
        $this->assertSame('a.example.com', $config->get('passkeys.relying_party_id'));
        $this->assertSame(['https://a.example.com'], $config->get('passkeys.allowed_origins'));
        $this->assertSame('a.example.com', $config->get('passkeys.relying_party.id'));

        $policyB = new ConsoleHostPolicy($this->makeSettings(allowedHost: 'b.example.com'));
        $middlewareB = new EnsureConsoleHostIsolation($policyB, $config);

        $middlewareB->handle(
            Request::create('https://b.example.com/admin', 'GET'),
            static fn (): Response => new Response('ok'),
        );
        $this->assertSame('b.example.com', $config->get('passkeys.relying_party_id'));
        $this->assertSame(['https://b.example.com'], $config->get('passkeys.allowed_origins'));
        $this->assertSame('b.example.com', $config->get('passkeys.relying_party.id'));
    }

    public function test_describe_device_parses_common_user_agents(): void
    {
        $this->assertSame('macOS · Chrome', ConsoleHostPolicy::describeDevice('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/130.0.0.0 Safari/537.36'));
        $this->assertSame('iPhone · Safari', ConsoleHostPolicy::describeDevice('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1'));
    }

    private function makeSettings(string $entryPath = 'admin', ?string $allowedHost = null): ConsoleGuardSettings
    {
        return new class($entryPath, $allowedHost) implements ConsoleGuardSettings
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
        };
    }
}
