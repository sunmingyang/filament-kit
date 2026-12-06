<?php

declare(strict_types=1);

return [
    'entry_path_fallback' => 'admin',
    'allow_unconfigured_host_in_local' => true,

    'observability' => [
        'horizon_path' => '/horizon',
        'telescope_path' => '/telescope',
        'log_viewer_path' => '/log-viewer',
        'telescope_prune_hours' => 48,
    ],

    'sentry' => [
        'drop_paths' => [],
        'strip_request_body_paths' => [],
        'scrub_keys' => [
            'password',
            'password_confirmation',
            'current_password',
            'token',
            'access_token',
            'refresh_token',
            'secret',
            'api_secret',
            'api_key',
            'app_key',
            'private_key',
            'authorization',
            'cookie',
            'set-cookie',
            'otp',
            'totp',
            'recovery_code',
            'card_number',
            'cvv',
        ],
    ],
];
