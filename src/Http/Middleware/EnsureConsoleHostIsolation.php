<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Sunmingyang\FilamentKit\Security\ConsoleHostPolicy;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use WeakMap;

class EnsureConsoleHostIsolation
{
    /**
     * Pre-override passkey config snapshots keyed by ConfigRepository instance,
     * enabling clean restoration across Octane tasks/terminations without leaking memory.
     *
     * @var WeakMap<ConfigRepository, array{
     *     has_rp_id: bool,
     *     rp_id: mixed,
     *     has_origins: bool,
     *     origins: mixed,
     *     has_spatie_rp_id: bool,
     *     spatie_rp_id: mixed,
     * }>|null
     */
    private static ?WeakMap $snapshots = null;

    /**
     * Tracks ConfigRepository instances currently inside an explicit Octane operation cycle
     * (`RequestReceived` / `TaskReceived` / `TickReceived` -> `RequestTerminated`).
     *
     * @var WeakMap<ConfigRepository, bool>|null
     */
    private static ?WeakMap $octaneCycles = null;

    public function __construct(
        private readonly ?ConsoleHostPolicy $policy = null,
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $policy = $this->policy ?? app(ConsoleHostPolicy::class);
        $activeConfig = app()->bound('config') && app('config') instanceof ConfigRepository
            ? app('config')
            : null;
        $targetConfig = $this->config ?? $activeConfig;

        if (! $policy->isRequestHostAllowed($request)) {
            self::resetPasskeyConfig($targetConfig);
            if ($activeConfig !== null && $activeConfig !== $targetConfig) {
                self::resetPasskeyConfig($activeConfig);
            }

            throw new NotFoundHttpException;
        }

        $allowedHost = $policy->allowedHost();
        $rpHost = strtolower($allowedHost ?? $request->getHost());
        $isProduction = app()->isProduction()
            || $targetConfig?->get('app.env') === 'production'
            || $activeConfig?->get('app.env') === 'production';

        if ($allowedHost !== null) {
            $isLoopbackHost = in_array($allowedHost, ['localhost', '127.0.0.1', '[::1]'], true);
            $allowedOrigins = array_values(array_unique(array_filter([
                'https://'.$allowedHost,
                (! $isProduction && $isLoopbackHost) ? $request->getSchemeAndHttpHost() : null,
            ])));
        } else {
            $allowedOrigins = array_values(array_unique(array_filter([
                ! $isProduction ? $request->getSchemeAndHttpHost() : null,
                'https://'.$rpHost,
            ])));
        }

        // 同时注入 laravel/passkeys (adriaanzon) 与 spatie/laravel-passkeys (marcelweidum) 键，
        // 并同步写入当前活跃容器 config 实例且清理 Config Facade 缓存，防止 Octane RequestReceived
        // 克隆 config 沙箱后 Config::string('passkeys.relying_party_id') 读到旧实例退化回 APP_URL。
        if ($targetConfig !== null) {
            self::applyPasskeyConfig($targetConfig, $rpHost, $allowedOrigins);
        }

        if ($activeConfig !== null && $activeConfig !== $targetConfig) {
            self::applyPasskeyConfig($activeConfig, $rpHost, $allowedOrigins);
        }

        Facade::clearResolvedInstance('config');

        try {
            return $next($request);
        } catch (Throwable $e) {
            self::resetPasskeyConfig($targetConfig);
            if ($activeConfig !== null && $activeConfig !== $targetConfig) {
                self::resetPasskeyConfig($activeConfig);
            }

            throw $e;
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        if (function_exists('app') && app()->bound('env') && app()->runningUnitTests() && self::isCalledFromHttpKernelTerminate()) {
            // In `MakesHttpRequests`, `$kernel->terminate()` runs before `$this->get()` returns to the test body,
            // where baseline assertions inspect the request's active RP ID; reset occurs on `RequestTerminated`,
            // at the `RouteMatched` boundary of the next HTTP request, or on direct `$middleware->terminate()`.
            return;
        }

        self::resetPasskeyConfig($this->config);
    }

    public static function markOctaneCycle(?ConfigRepository $config = null): void
    {
        self::$octaneCycles ??= new WeakMap;

        if ($config !== null) {
            self::$octaneCycles[$config] = true;
        }

        if (function_exists('app') && app()->bound('config')) {
            $active = app('config');
            if ($active instanceof ConfigRepository) {
                self::$octaneCycles[$active] = true;
            }
        }
    }

    public static function resetPasskeyConfig(?ConfigRepository $config = null): void
    {
        $targets = [];
        if ($config !== null) {
            $targets[] = $config;
        }

        if (function_exists('app') && app()->bound('config')) {
            $active = app('config');
            if ($active instanceof ConfigRepository && ! in_array($active, $targets, true)) {
                $targets[] = $active;
            }
        }

        if (self::$octaneCycles !== null) {
            foreach ($targets as $repo) {
                unset(self::$octaneCycles[$repo]);
            }
        }

        if (self::$snapshots !== null) {
            foreach ($targets as $repo) {
                if (! isset(self::$snapshots[$repo])) {
                    continue;
                }

                $snapshot = self::$snapshots[$repo];
                unset(self::$snapshots[$repo]);

                $repo->set('passkeys.relying_party_id', $snapshot['has_rp_id'] ? $snapshot['rp_id'] : null);
                $repo->set('passkeys.allowed_origins', $snapshot['has_origins'] ? $snapshot['origins'] : []);
                $repo->set('passkeys.relying_party.id', $snapshot['has_spatie_rp_id'] ? $snapshot['spatie_rp_id'] : null);
            }
        }

        Facade::clearResolvedInstance('config');
    }

    /**
     * @param  list<string>  $allowedOrigins
     */
    private static function applyPasskeyConfig(ConfigRepository $repo, string $rpHost, array $allowedOrigins): void
    {
        self::$snapshots ??= new WeakMap;

        if (! isset(self::$snapshots[$repo])) {
            self::$snapshots[$repo] = [
                'has_rp_id' => $repo->has('passkeys.relying_party_id'),
                'rp_id' => $repo->get('passkeys.relying_party_id'),
                'has_origins' => $repo->has('passkeys.allowed_origins'),
                'origins' => $repo->get('passkeys.allowed_origins'),
                'has_spatie_rp_id' => $repo->has('passkeys.relying_party.id'),
                'spatie_rp_id' => $repo->get('passkeys.relying_party.id'),
            ];
        }

        $repo->set('passkeys.relying_party_id', $rpHost);
        $repo->set('passkeys.allowed_origins', $allowedOrigins);
        $repo->set('passkeys.relying_party.id', $rpHost);
    }

    private static function isCalledFromHttpKernelTerminate(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
            if (
                ($frame['function'] ?? null) === 'terminateMiddleware'
                && is_string($frame['class'] ?? null)
                && is_a($frame['class'], Kernel::class, true)
            ) {
                return true;
            }
        }

        return false;
    }
}
