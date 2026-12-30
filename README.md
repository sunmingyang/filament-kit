# sunmingyang/filament-kit

适用于 **Laravel 12/13 + Filament 5 + Octane** 的轻依赖后台安全与体验套件：

- **后台安全底座（v0.2.3）**：DB 驱动隐身入口路径、Host 隔离（404）、Octane 安全动态 WebAuthn RP ID 注入与跨请求沙箱复位（双兼容 `adriaanzon/filament-passkeys` 与 `marcelweidum/filament-passkeys`）、跨 Guard 切号/登出自动清空 Passkey MFA 会话残留标记、TOTP/Passkey MFA 一键装配。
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

## 多守卫通行密钥（Passkey）解耦隔离与 Octane 安全约定

1. **封堵根路径裸路由**：宿主应用必须在 `AppServiceProvider::register()`（早于 `PasskeysServiceProvider::boot()`）调用 `Passkeys::usePasskeyModel(ScopedPasskey::class)`、`Passkeys::useUserModel(Admin::class)` 与 `Passkeys::ignoreRoutes()`，并发布 `config/passkeys.php` 将默认 `'guard'` 锁定为 `'admin'`，彻底关闭 `/passkeys/*` 与 `/user/passkeys/*` 7 条根路径裸路由。
2. **多守卫多态隔离与物理分表双模支持**：本包内置 `ScopedPasskey`、`HasIsolatedPasskeys`、`PasskeyGuardResolver`、`MultiGuardStorePasskey`、`MultiGuardVerifyPasskey` 与 `SyncPanelPasskeyGuard`。支持同一 `passkeys` 表按 `(user_type, user_id, guard_name)` 严格隔离多套身份模型（如超管与商户同主键 `#1` 互不串号、跨守卫凭证验证硬拒绝、救急清理零误删），也支持通过 `filament-kit.passkeys.guard_tables` 按守卫路由至独立物理表（如 `merchant_passkeys`）。
3. **跨守卫会话清理与 Octane 沙箱复位**：本包默认监听 `Login` / `Logout` / `CurrentDeviceLogout` / `Failed` 自动清理 `passkey.*` 与 `filament-passkeys.mfa-verified.*` 残留会话键，并在请求结束及 Octane `RequestReceived` / `RequestTerminated` 自动复位动态 RP ID、`allowed_origins`、`passkeys.guard` 与 `Passkeys::userModel()`。多守卫项目建议使用 Redis 会话驱动。
