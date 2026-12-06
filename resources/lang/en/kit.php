<?php

declare(strict_types=1);

return [
    'nav_search' => [
        'trigger' => 'Search menu',
        'placeholder' => 'Search pages, groups, or keywords...',
        'empty' => 'No matching menu items found',
        'hint_navigate' => 'Navigate',
        'hint_open' => 'Open',
        'hint_close' => 'Close',
    ],
    'env' => [
        'local' => 'Local',
        'staging' => 'Staging',
        'production' => 'Production',
    ],
    'observability' => [
        'group' => 'Operations',
        'horizon' => 'Queues (Horizon)',
        'telescope' => 'Debugging (Telescope)',
        'log_viewer' => 'Logs (Log Viewer)',
    ],
    'settings' => [
        'security_section' => 'Console Security & Stealth Entry',
        'security_description' => 'All security settings are persisted in the database rather than .env.',
        'entry_path' => 'Console Entry Path',
        'entry_path_help' => 'Alphanumeric, dashes, or underscores (2–64 chars). Defaults to admin.',
        'allowed_host' => 'Allowed Console Hostname',
        'allowed_host_help' => 'Hostname only (e.g. admin.example.com). Requests from other hosts return 404.',
        'require_mfa' => 'Require Multi-Factor Authentication (TOTP / Passkey)',
        'require_mfa_help' => 'All console operators must enroll and verify MFA.',
        'observability_section' => 'Environment Indicator & Observability',
        'observability_description' => 'Control visual environment warnings and temporary production Telescope capture.',
        'environment_indicator_enabled' => 'Show Environment Badge & Warning Frame',
        'environment_indicator_enabled_help' => 'Highlights the active environment in the topbar, viewport edge, and tab title.',
        'telescope_window_status' => 'Production Telescope Capture Window',
        'telescope_closed' => 'Disabled (off by default in production; enable temporarily from header actions)',
        'telescope_open_until' => 'Temporarily active until :time',
    ],
    'validation' => [
        'ip_allowlist_invalid' => 'Invalid IP address or CIDR range: :value',
        'ip_allowlist_wildcard_mixed' => 'Wildcard * cannot be mixed with explicit IP addresses or CIDR ranges.',
    ],
];
