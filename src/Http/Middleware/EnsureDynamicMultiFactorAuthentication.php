<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Http\Middleware;

use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Sunmingyang\FilamentKit\Filament\FilamentKitPlugin;

class EnsureDynamicMultiFactorAuthentication extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel?->hasPlugin(FilamentKitPlugin::ID)) {
            $plugin = $panel->getPlugin(FilamentKitPlugin::ID);

            if ($plugin instanceof FilamentKitPlugin && ! $plugin->shouldRequireMfa()) {
                return $next($request);
            }
        }

        return parent::handle($request, $next);
    }
}
