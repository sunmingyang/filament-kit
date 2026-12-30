<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Sunmingyang\FilamentKit\Passkeys\PasskeyGuardResolver;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakMap;

class SyncPanelPasskeyGuard
{
    /**
     * Pre-override `passkeys.guard` snapshots keyed by ConfigRepository instance.
     *
     * @var WeakMap<ConfigRepository, array{has_guard: bool, guard: mixed}>|null
     */
    private static ?WeakMap $guardSnapshots = null;

    /**
     * Pre-override `Passkeys::$userModel` baseline captured before request mutation.
     *
     * @var class-string<PasskeyUser>|null
     */
    private static ?string $baselineUserModel = null;

    public function __construct(
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function handle(Request $request, Closure $next, ?string $guard = null): Response
    {
        $activeConfig = function_exists('app') && app()->bound('config') && app('config') instanceof ConfigRepository
            ? app('config')
            : null;
        $targetConfig = $this->config ?? $activeConfig;

        $resolvedGuard = $this->resolveTargetGuard($guard);

        if ($resolvedGuard !== null) {
            if ($targetConfig !== null) {
                self::applyGuard($targetConfig, $resolvedGuard);
            }

            if ($activeConfig !== null && $activeConfig !== $targetConfig) {
                self::applyGuard($activeConfig, $resolvedGuard);
            }

            Facade::clearResolvedInstance('config');

            if (class_exists(Passkeys::class)) {
                $resolvedModel = PasskeyGuardResolver::resolveModelForGuard($resolvedGuard, $targetConfig ?? $activeConfig);
                if ($resolvedModel !== null && is_subclass_of($resolvedModel, PasskeyUser::class)) {
                    if (self::$baselineUserModel === null) {
                        self::$baselineUserModel = Passkeys::userModel();
                    }

                    Passkeys::useUserModel($resolvedModel);
                }
            }
        }

        try {
            return $next($request);
        } catch (Throwable $e) {
            self::resetState($targetConfig);
            if ($activeConfig !== null && $activeConfig !== $targetConfig) {
                self::resetState($activeConfig);
            }

            throw $e;
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        self::resetState($this->config);
    }

    public static function resetState(?ConfigRepository $config = null): void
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

        if (self::$guardSnapshots !== null) {
            foreach ($targets as $repo) {
                if (! isset(self::$guardSnapshots[$repo])) {
                    continue;
                }

                $snapshot = self::$guardSnapshots[$repo];
                unset(self::$guardSnapshots[$repo]);

                $repo->set('passkeys.guard', $snapshot['has_guard'] ? $snapshot['guard'] : null);
            }
        }

        if (self::$baselineUserModel !== null && class_exists(Passkeys::class)) {
            Passkeys::useUserModel(self::$baselineUserModel);
            self::$baselineUserModel = null;
        }

        Facade::clearResolvedInstance('config');
    }

    private function resolveTargetGuard(?string $explicitGuard): ?string
    {
        if ($explicitGuard !== null && trim($explicitGuard) !== '') {
            return trim($explicitGuard);
        }

        if (class_exists(Filament::class)) {
            $panel = Filament::getCurrentPanel();
            if ($panel !== null) {
                $panelGuard = $panel->getAuthGuard();
                if (is_string($panelGuard) && trim($panelGuard) !== '') {
                    return trim($panelGuard);
                }
            }
        }

        return null;
    }

    private static function applyGuard(ConfigRepository $repo, string $guard): void
    {
        self::$guardSnapshots ??= new WeakMap;

        if (! isset(self::$guardSnapshots[$repo])) {
            self::$guardSnapshots[$repo] = [
                'has_guard' => $repo->has('passkeys.guard'),
                'guard' => $repo->get('passkeys.guard'),
            ];
        }

        $repo->set('passkeys.guard', $guard);
    }
}
