<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Sunmingyang\FilamentKit\Security\ConsoleHostPolicy;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EnsureConsoleHostIsolation
{
    public function __construct(
        private readonly ConsoleHostPolicy $policy,
        private readonly ConfigRepository $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->policy->isRequestHostAllowed($request)) {
            throw new NotFoundHttpException;
        }

        $allowedHost = $this->policy->allowedHost();
        $rpHost = $allowedHost ?? $request->getHost();
        $allowedOrigins = array_values(array_unique(array_filter([
            $request->getSchemeAndHttpHost(),
            $allowedHost !== null ? 'https://'.$allowedHost : null,
        ])));

        // 同时注入 laravel/passkeys (adriaanzon) 与 spatie/laravel-passkeys (marcelweidum) 键。
        $this->config->set('passkeys.relying_party_id', $rpHost);
        $this->config->set('passkeys.allowed_origins', $allowedOrigins);
        $this->config->set('passkeys.relying_party.id', $rpHost);

        return $next($request);
    }
}
