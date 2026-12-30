<?php

declare(strict_types=1);

return [
    'entry_path_fallback' => 'admin',
    'allow_unconfigured_host_in_local' => true,

    'passkeys' => [
        'enforce_multi_guard_isolation' => true,
        'table' => 'passkeys',
        'guard_tables' => [
            // Optional per-guard physical table mapping, e.g. 'admin' => 'passkeys', 'merchant' => 'merchant_passkeys'
        ],
    ],

    'translations' => [
        'enabled' => true,
        'load_migrations' => true,
        'cache_store' => null,
        'cache_ttl' => 86400,
        'base_locale' => 'zh_CN',
        'target_locales' => ['en'],
        'default_driver' => 'google',
        'scan_paths' => null,
    ],

    'observability' => [
        'horizon_path' => '/horizon',
        'telescope_path' => '/telescope',
        'log_viewer_path' => '/log-viewer',
        'telescope_prune_hours' => 48,
    ],

    'admin_rescue' => [
        'password_length' => 16,
        'min_password_length' => 12,
        'password_column' => 'password',
        'remember_token_column' => 'remember_token',
        // 注意：Laravel 默认 database session 表仅含 user_id 无 guard 列，多 Guard 共用 database 驱动时可能连带踢出同 ID 其他 Guard 会话（推荐使用 Redis 驱动）。
        'clear_database_sessions' => true,
        'totp_secret_columns' => [
            'app_authentication_secret',
            'two_factor_secret',
            'totp_secret',
        ],
        'totp_recovery_columns' => [
            'app_authentication_recovery_codes',
            'two_factor_recovery_codes',
            'totp_recovery_codes',
        ],
        'totp_confirmed_columns' => [
            'two_factor_confirmed_at',
            'totp_confirmed_at',
        ],
        'passkeys_relation' => 'passkeys',
        'allow_self_rescue' => false,
        'audit_log_channel' => null,
        'super_admin_role' => null,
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
