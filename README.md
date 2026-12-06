# sunmingyang/filament-kit

适用于 **Laravel 12/13 + Filament 5 + Octane** 的轻依赖后台安全与体验套件：

- **后台安全底座**：DB 驱动隐身入口路径、Host 隔离（404）、Octane 安全动态 WebAuthn RP ID 注入（双兼容 `adriaanzon/filament-passkeys` 与 `marcelweidum/filament-passkeys`）、TOTP/Passkey MFA 一键装配。
- **⌘K / Ctrl+K 菜单搜索命令面板**：自动索引当前 Panel 可见菜单项（天然权限隔离）、支持自定义同义词、自包含样式（零 Tailwind 配置）。
- **环境标识防误操作套件**：顶栏徽章 + 生产/测试顶部警示边框 + 浏览器 `<title>` 自动前缀（SPA 兼容）。
- **侧边栏手风琴 & 面板默认配置**：默认收起并自动展开激活组、`Table` 默认 `id desc`、`Select`/`SelectFilter` 默认 `native(false)`。
- **防坑表单组件**：`LineListInput` 与 `IpAllowlistInput`（支持 IPv4/IPv6/CIDR 及可选 `*` 通配符）。
- **运维观测套件**：`TelescopeGate`（生产环境默认关闭、支持 DB 临时开启窗口自动过期）、`SentryEventScrubber`（敏感路径与字段脱敏）、`ObservabilitySchedule`、`ConsoleSettingsSchema`、`AttachTraceId`（零 Filament 依赖 `X-Trace-Id` 透传/生成 + Octane 防串号）与 `JsonStderrChannel`（Monolog 原生单行 JSON `stderr` 日志通道）。

## 安装

```bash
composer require sunmingyang/filament-kit
```

## 快速启用

```php
use Sunmingyang\FilamentKit\Filament\FilamentKitPlugin;
use Sunmingyang\FilamentKit\Filament\PanelDefaults;

public function boot(): void
{
    PanelDefaults::configure();
}

public function panel(Panel $panel): Panel
{
    return $panel
        ->id('admin')
        ->path(app(\Sunmingyang\FilamentKit\Security\ConsoleHostPolicy::class)->resolveEntryPath())
        ->plugin(
            FilamentKitPlugin::make()
                ->defaults()
                ->mfa(totp: true, passkeys: 'auto', required: true)
                ->hostIsolation()
                ->navigationSearch()
                ->environmentIndicator()
                ->sidebarAccordion()
                ->observabilityNavigation(),
        );
}
```
