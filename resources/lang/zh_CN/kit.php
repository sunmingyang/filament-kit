<?php

declare(strict_types=1);

return [
    'nav_search' => [
        'trigger' => '搜索菜单',
        'placeholder' => '输入菜单名称、分组或英文关键词…',
        'empty' => '没有找到匹配的菜单项',
        'hint_navigate' => '选择',
        'hint_open' => '打开',
        'hint_close' => '关闭',
    ],
    'env' => [
        'local' => '本地环境',
        'staging' => '测试环境',
        'production' => '正式环境',
    ],
    'observability' => [
        'group' => '开发与运维',
        'horizon' => '队列监控 (Horizon)',
        'telescope' => '调试观测 (Telescope)',
        'log_viewer' => '系统日志 (Log Viewer)',
    ],
    'settings' => [
        'security_section' => '后台安全与隐身入口',
        'security_description' => '所有安全参数入库控制，严禁写入 .env；修改入口路径后请从新地址登录。',
        'entry_path' => '后台入口路径',
        'entry_path_help' => '仅允许字母、数字、连字符或下划线（2–64 位），默认 admin。',
        'allowed_host' => '允许访问的后台域名',
        'allowed_host_help' => '填写纯域名（如 admin.example.com）；非匹配域名访问后台将直接返回 404。',
        'require_mfa' => '强制启用双因素认证（TOTP / Passkey）',
        'require_mfa_help' => '开启后所有后台操作员必须完成 MFA 绑定与校验。',
        'observability_section' => '环境提示与调试观测',
        'observability_description' => '控制顶栏环境警示与生产环境 Telescope 临时采集窗口。',
        'environment_indicator_enabled' => '显示环境标识徽章与告警边框',
        'environment_indicator_enabled_help' => '在顶栏、页面顶部与浏览器标题明确标识当前环境，防止误操作生产。',
        'telescope_window_status' => '生产 Telescope 采集窗口',
        'telescope_closed' => '已关闭（生产环境默认关闭，可通过右上角按钮临时开启 30 分钟）',
        'telescope_open_until' => '临时开启中，将在 :time 自动关闭',
    ],
    'validation' => [
        'ip_allowlist_invalid' => '无效的 IP 或 CIDR 网段：:value',
        'ip_allowlist_wildcard_mixed' => '通配符 * 不能与具体 IP 或 CIDR 网段混用。',
    ],
];
