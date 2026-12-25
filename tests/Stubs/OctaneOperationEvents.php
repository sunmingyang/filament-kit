<?php

declare(strict_types=1);

namespace Laravel\Octane\Events;

use Illuminate\Foundation\Application;

if (! class_exists(RequestReceived::class)) {
    class RequestReceived
    {
        public function __construct(
            public Application $app,
            public Application $sandbox,
        ) {}
    }
}

if (! class_exists(TaskReceived::class)) {
    class TaskReceived
    {
        public function __construct(
            public Application $app,
            public Application $sandbox,
        ) {}
    }
}

if (! class_exists(TickReceived::class)) {
    class TickReceived
    {
        public function __construct(
            public Application $app,
            public Application $sandbox,
        ) {}
    }
}
