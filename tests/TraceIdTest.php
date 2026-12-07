<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Events\RequestTerminated;
use RuntimeException;
use Sunmingyang\FilamentKit\FilamentKitServiceProvider;
use Sunmingyang\FilamentKit\Observability\AttachTraceId;
use Sunmingyang\FilamentKit\Observability\JsonStderrChannel;
use Symfony\Component\HttpFoundation\Response;

class TraceIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Context::flush();
    }

    public function test_valid_inbound_trace_id_is_preserved_in_context_attribute_and_response_header(): void
    {
        $captured = [];

        Route::middleware([AttachTraceId::class])->get('/trace-echo', function (Request $request) use (&$captured) {
            $captured['context'] = Context::get(AttachTraceId::CONTEXT_KEY);
            $captured['attribute'] = $request->attributes->get(AttachTraceId::CONTEXT_KEY);

            return response()->json(['ok' => true]);
        });

        $response = $this->withHeaders([
            AttachTraceId::HEADER => '  trace_abc-123.XYZ  ',
        ])->get('/trace-echo');

        $response->assertOk();
        $response->assertHeader(AttachTraceId::HEADER, 'trace_abc-123.XYZ');
        $this->assertSame('trace_abc-123.XYZ', $captured['context']);
        $this->assertSame('trace_abc-123.XYZ', $captured['attribute']);
    }

    public function test_invalid_or_missing_inbound_trace_id_generates_valid_ulid(): void
    {
        Route::middleware([AttachTraceId::class])->get('/trace-gen', function () {
            return response()->json(['trace_id' => Context::get(AttachTraceId::CONTEXT_KEY)]);
        });

        $cases = [
            null,
            '',
            'short',
            str_repeat('a', 65),
            "valid-id-123\r\nX-Injected: 1",
            'bad id with spaces',
            'bad/slash/id-123',
        ];

        foreach ($cases as $badHeader) {
            Context::flush();
            $req = $badHeader === null
                ? $this->get('/trace-gen')
                : $this->withHeaders([AttachTraceId::HEADER => $badHeader])->get('/trace-gen');

            $req->assertOk();
            $headerVal = $req->headers->get(AttachTraceId::HEADER);
            $this->assertIsString($headerVal);
            $this->assertMatchesRegularExpression(AttachTraceId::VALID_PATTERN, $headerVal);
            if ($badHeader !== null) {
                $this->assertNotSame(trim($badHeader), $headerVal);
            }
            $this->assertSame($headerVal, $req->json('trace_id'));
        }
    }

    public function test_octane_sequential_requests_do_not_leak_trace_id(): void
    {
        $middleware = new AttachTraceId;

        // Request 1 with explicit inbound X-Trace-Id
        $req1 = Request::create('/one', 'GET', [], [], [], ['HTTP_X_TRACE_ID' => 'trace-req-0001']);
        $res1 = $middleware->handle($req1, static fn (): Response => new Response('ok1'));
        $this->assertSame('trace-req-0001', $res1->headers->get(AttachTraceId::HEADER));
        $this->assertSame('trace-req-0001', Context::get(AttachTraceId::CONTEXT_KEY));

        // Request 2 WITHOUT clearing Context manually (simulating stale Octane worker)
        $req2 = Request::create('/two', 'GET');
        $res2 = $middleware->handle($req2, static fn (): Response => new Response('ok2'));
        $trace2 = $res2->headers->get(AttachTraceId::HEADER);

        $this->assertIsString($trace2);
        $this->assertMatchesRegularExpression(AttachTraceId::VALID_PATTERN, $trace2);
        $this->assertNotSame('trace-req-0001', $trace2);
        $this->assertSame($trace2, Context::get(AttachTraceId::CONTEXT_KEY));

        // Request 3 throws exception, then Octane RequestTerminated calls resetContext()
        $req3 = Request::create('/boom', 'GET', [], [], [], ['HTTP_X_TRACE_ID' => 'trace-boom-0003']);
        try {
            $middleware->handle($req3, static function (): Response {
                throw new RuntimeException('simulated failure');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // expected
        }

        AttachTraceId::resetContext();
        $this->assertNull(Context::get(AttachTraceId::CONTEXT_KEY));
    }

    public function test_trace_id_remains_available_during_terminable_middleware_terminate(): void
    {
        $terminatedTraceId = null;

        $terminable = new class($terminatedTraceId)
        {
            public function __construct(private mixed &$captured) {}

            public function handle(Request $request, Closure $next): Response
            {
                return $next($request);
            }

            public function terminate(Request $request, Response $response): void
            {
                $this->captured = Context::get(AttachTraceId::CONTEXT_KEY);
            }
        };

        $this->app->instance('test.terminable.trace', $terminable);

        Route::middleware([AttachTraceId::class, 'test.terminable.trace'])
            ->get('/trace-term', static fn () => response()->json(['ok' => true]));

        $response = $this->withHeaders([
            AttachTraceId::HEADER => 'trace-term-12345',
        ])->get('/trace-term');

        $response->assertOk();
        $this->assertSame('trace-term-12345', $terminatedTraceId);
    }

    public function test_trace_id_propagates_through_laravel_context_for_queues(): void
    {
        $middleware = new AttachTraceId;
        $req = Request::create('/queue', 'POST', [], [], [], ['HTTP_X_TRACE_ID' => 'trace-queue-9999']);

        $dehydrated = null;
        $middleware->handle($req, static function () use (&$dehydrated): Response {
            $dehydrated = Context::dehydrate();

            return new Response('queued');
        });

        Context::flush();
        $this->assertNull(Context::get(AttachTraceId::CONTEXT_KEY));

        Context::hydrate($dehydrated);
        $this->assertSame('trace-queue-9999', Context::get(AttachTraceId::CONTEXT_KEY));
    }

    public function test_json_stderr_channel_outputs_single_line_json_with_trace_id(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'fk-json-log-');
        $this->assertNotFalse($tmpFile);

        try {
            $channelConfig = JsonStderrChannel::config('info');
            $this->assertSame('monolog', $channelConfig['driver']);
            $this->assertSame('php://stderr', $channelConfig['handler_with']['stream']);

            // Redirect stream to temp file in test to inspect exact serialized bytes
            $channelConfig['handler_with']['stream'] = $tmpFile;
            config(['logging.channels.test_json_stderr' => $channelConfig]);

            $middleware = new AttachTraceId;
            $req = Request::create('/log', 'GET', [], [], [], ['HTTP_X_TRACE_ID' => 'trace-log-778899']);
            $middleware->handle($req, static function (): Response {
                Log::channel('test_json_stderr')->info('order paid', ['order_id' => 42]);

                return new Response('logged');
            });

            $raw = trim((string) file_get_contents($tmpFile));
            $lines = explode("\n", $raw);
            $this->assertCount(1, $lines, 'JSON stderr log must be a single line');

            $decoded = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('order paid', $decoded['message']);
            $this->assertSame('INFO', $decoded['level_name']);
            $this->assertSame('trace-log-778899', $decoded['extra']['trace_id'] ?? null);
            $this->assertSame(42, $decoded['context']['order_id'] ?? null);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_observability_namespace_has_zero_filament_dependency(): void
    {
        $files = glob(dirname(__DIR__).'/src/Observability/*.php');
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression(
                '/\bFilament\\\\/',
                $contents,
                basename($file).' must not depend on Filament'
            );
        }
    }

    public function test_request_terminated_event_clears_only_trace_id_from_context(): void
    {
        if (! class_exists(RequestTerminated::class)) {
            require_once __DIR__.'/Stubs/OctaneRequestTerminated.php';
        }

        (new FilamentKitServiceProvider($this->app))->boot();

        Context::add(AttachTraceId::CONTEXT_KEY, 'trace-octane-term-01');
        Context::add('other_key', 'keep-me');

        Event::dispatch(new RequestTerminated);

        $this->assertNull(Context::get(AttachTraceId::CONTEXT_KEY));
        $this->assertSame('keep-me', Context::get('other_key'));
    }

    public function test_composer_json_explicitly_declares_monolog_dependency(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__).'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame('^3.0', $composer['require']['monolog/monolog'] ?? null);
    }
}
