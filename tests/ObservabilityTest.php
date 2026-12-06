<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use DateTimeImmutable;
use Sunmingyang\FilamentKit\Observability\SentryEventScrubber;
use Sunmingyang\FilamentKit\Observability\TelescopeGate;

class ObservabilityTest extends TestCase
{
    public function test_telescope_gate_blocks_production_unless_window_is_active(): void
    {
        $now = new DateTimeImmutable('2026-12-06 12:00:00');
        $future = new DateTimeImmutable('2026-12-06 12:30:00');
        $past = new DateTimeImmutable('2026-12-06 11:59:59');

        $this->assertTrue(TelescopeGate::shouldEnableRecording('local', null, $now));
        $this->assertTrue(TelescopeGate::shouldEnableRecording('staging', null, $now));
        $this->assertFalse(TelescopeGate::shouldEnableRecording('production', null, $now));
        $this->assertTrue(TelescopeGate::shouldEnableRecording('production', $future, $now));
        $this->assertFalse(TelescopeGate::shouldEnableRecording('production', $past, $now));
    }

    public function test_sentry_scrubber_drops_paths_strips_bodies_and_filters_sensitive_keys(): void
    {
        $makeEvent = static fn (array $request): object => new class($request)
        {
            /** @param array<string, mixed> $request */
            public function __construct(private array $request) {}

            /** @return array<string, mixed> */
            public function getRequest(): array
            {
                return $this->request;
            }

            /** @param array<string, mixed> $request */
            public function setRequest(array $request): void
            {
                $this->request = $request;
            }
        };

        // 1. dropPaths 直接丢弃事件
        $dropped = SentryEventScrubber::scrub(
            $makeEvent(['url' => 'https://api.example.com/hooks/sms/inbound']),
            dropPaths: ['hooks/sms/'],
        );
        $this->assertNull($dropped);

        // 2. stripRequestBodyPaths 清空请求体/头部/query，同时仍清洗 env 敏感键
        $stripped = SentryEventScrubber::scrub(
            $makeEvent([
                'url' => 'https://api.example.com/auth/callback?code=secret123',
                'data' => ['code' => 'secret123'],
                'headers' => ['Authorization' => 'Bearer abc'],
                'cookies' => ['sid' => 'xyz'],
                'env' => ['APP_KEY' => 'base64:very-secret', 'APP_ENV' => 'production'],
            ]),
            stripRequestBodyPaths: ['auth/callback'],
        );
        $this->assertSame('https://api.example.com/auth/callback', $stripped->getRequest()['url']);
        $this->assertArrayNotHasKey('data', $stripped->getRequest());
        $this->assertArrayNotHasKey('headers', $stripped->getRequest());
        $this->assertSame('[Filtered]', $stripped->getRequest()['env']['APP_KEY']);
        $this->assertSame('production', $stripped->getRequest()['env']['APP_ENV']);

        // 3. beforeSend 兼容 Sentry 真实两参回调 ($event, $hint)
        $viaCallback = SentryEventScrubber::beforeSend(
            $makeEvent([
                'url' => 'https://api.example.com/api/v1/login',
                'data' => ['password' => 'TopSecret!', 'email' => 'ops@example.com'],
            ]),
            new \stdClass,
        );
        $this->assertSame('[Filtered]', $viaCallback->getRequest()['data']['password']);
        $this->assertSame('ops@example.com', $viaCallback->getRequest()['data']['email']);

        // 3. 默认敏感键递归脱敏，业务普通字段保留
        $scrubbed = SentryEventScrubber::scrub(
            $makeEvent([
                'url' => 'https://api.example.com/api/v1/login',
                'data' => [
                    'email' => 'ops@example.com',
                    'password' => 'SuperSecret!',
                    'nested' => ['api_secret' => 'sk_live_123', 'order_id' => 42],
                ],
                'headers' => ['Authorization' => 'Bearer xyz', 'Accept' => 'application/json'],
            ]),
        );
        $req = $scrubbed->getRequest();
        $this->assertSame('ops@example.com', $req['data']['email']);
        $this->assertSame('[Filtered]', $req['data']['password']);
        $this->assertSame('[Filtered]', $req['data']['nested']['api_secret']);
        $this->assertSame(42, $req['data']['nested']['order_id']);
        $this->assertSame('[Filtered]', $req['headers']['Authorization']);
        $this->assertSame('application/json', $req['headers']['Accept']);
    }
}
