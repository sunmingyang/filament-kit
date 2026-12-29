<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Security\Listeners;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

final class ClearPasskeyMfaSessionState
{
    /**
     * Transient WebAuthn / Passkey MFA session keys written by laravel/passkeys
     * and adriaanzon/filament-passkeys that lack guard/model namespacing.
     *
     * @var list<string>
     */
    public const array EXACT_KEYS = [
        'passkey.mfa_user',
        'passkey.verification_options',
        'passkey.registration_options',
        'filament-passkeys.mfa-verified',
    ];

    public const string MFA_VERIFIED_PREFIX = 'filament-passkeys.mfa-verified.';

    public function __construct(
        private readonly ?Application $app = null,
    ) {}

    public function handle(object $event): void
    {
        $container = $this->app ?? (function_exists('app') ? app() : null);
        if (! $container instanceof Application) {
            return;
        }

        $requestSession = null;
        if ($container->bound('request')) {
            $request = $container->make('request');
            if ($request instanceof Request && $request->hasSession()) {
                $requestSession = $request->session();
                self::purgeSession($requestSession);
            }
        }

        if ($container->resolved('session.store')) {
            $store = $container->make('session.store');
            if ($store instanceof Session && $store !== $requestSession && ($store->isStarted() || $store->all() !== [])) {
                self::purgeSession($store);
            }
        }

        if ($container->resolved('session')) {
            $manager = $container->make('session');
            if (is_object($manager) && method_exists($manager, 'driver')) {
                $driver = $manager->driver();
                if ($driver instanceof Session && $driver !== $requestSession && $driver !== ($store ?? null) && ($driver->isStarted() || $driver->all() !== [])) {
                    self::purgeSession($driver);
                }
            }
        }
    }

    public static function purgeSession(Session $session): void
    {
        $keysToForget = self::EXACT_KEYS;

        foreach (array_keys($session->all()) as $key) {
            if (is_string($key) && str_starts_with($key, self::MFA_VERIFIED_PREFIX)) {
                $keysToForget[] = $key;
            }
        }

        $session->forget($keysToForget);

        foreach (['passkey', 'filament-passkeys'] as $bucket) {
            if ($session->get($bucket) === []) {
                $session->forget($bucket);
            }
        }
    }
}
