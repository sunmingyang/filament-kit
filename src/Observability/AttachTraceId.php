<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Observability;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AttachTraceId
{
    public const string HEADER = 'X-Trace-Id';

    public const string CONTEXT_KEY = 'trace_id';

    public const string VALID_PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    public function handle(Request $request, Closure $next): Response
    {
        $traceId = self::resolveTraceId($request);

        // Always overwrite on request entry so stale Octane worker state can never leak.
        // Do not clear in handle() finally so TerminableMiddleware::terminate() still reads it.
        Context::add(self::CONTEXT_KEY, $traceId);
        $request->attributes->set(self::CONTEXT_KEY, $traceId);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set(self::HEADER, $traceId);

        return $response;
    }

    public static function resolveTraceId(Request $request): string
    {
        $incoming = $request->headers->get(self::HEADER);
        if (is_string($incoming)) {
            $trimmed = trim($incoming);
            if ($trimmed !== '' && preg_match(self::VALID_PATTERN, $trimmed) === 1) {
                return $trimmed;
            }
        }

        return (string) Str::ulid();
    }

    public static function resetContext(): void
    {
        Context::forget(self::CONTEXT_KEY);
    }
}
