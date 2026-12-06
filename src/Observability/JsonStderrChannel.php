<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Observability;

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

final class JsonStderrChannel
{
    /**
     * Build a Laravel Monolog stderr channel configuration emitting single-line JSON.
     *
     * @return array<string, mixed>
     */
    public static function config(string $level = 'debug'): array
    {
        return [
            'driver' => 'monolog',
            'level' => $level,
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => JsonFormatter::class,
            'formatter_with' => [
                'batchMode' => JsonFormatter::BATCH_MODE_NEWLINES,
                'appendNewline' => true,
                'includeStacktraces' => true,
            ],
            'processors' => [
                PsrLogMessageProcessor::class,
            ],
        ];
    }
}
