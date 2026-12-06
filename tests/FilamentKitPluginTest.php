<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use Filament\Panel;
use Sunmingyang\FilamentKit\Environment\EnvironmentIndicator;
use Sunmingyang\FilamentKit\Filament\FilamentKitPlugin;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureConsoleHostIsolation;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureDynamicMultiFactorAuthentication;

class FilamentKitPluginTest extends TestCase
{
    public function test_plugin_registers_security_ux_hooks_and_disables_global_search(): void
    {
        $panel = Panel::make()
            ->id('admin')
            ->path('admin')
            ->plugin(
                FilamentKitPlugin::make()
                    ->defaults()
                    ->mfa(totp: true, passkeys: false)
                    ->hostIsolation()
                    ->navigationSearch()
                    ->environmentIndicator()
                    ->sidebarAccordion()
                    ->observabilityNavigation(),
            );

        $this->assertNull($panel->getGlobalSearchProvider());
        $this->assertContains(EnsureConsoleHostIsolation::class, $panel->getMiddleware());
    }

    public function test_closure_based_mfa_uses_dynamic_middleware_and_evaluates_live_flag(): void
    {
        $required = true;
        $plugin = FilamentKitPlugin::make()->mfa(
            totp: true,
            passkeys: false,
            required: static function () use (&$required): bool {
                return $required;
            },
        );

        $panel = Panel::make()
            ->id('admin')
            ->path('admin')
            ->plugin($plugin);

        $this->assertSame(
            EnsureDynamicMultiFactorAuthentication::class,
            $panel->getMultiFactorAuthenticationRequiredMiddleware(),
        );
        $this->assertTrue($plugin->shouldRequireMfa());

        $required = false;
        $this->assertFalse($plugin->shouldRequireMfa());
    }

    public function test_all_self_contained_views_render_cleanly_without_raw_translation_keys(): void
    {
        $this->app->setLocale('zh_CN');
        $indicator = (new EnvironmentIndicator)->resolve('production');

        $triggerHtml = view('filament-kit::components.navigation-command-palette-trigger')->render();
        $this->assertStringContainsString('<style', $triggerHtml);
        $this->assertStringContainsString('fk-nav-trigger-placeholder', $triggerHtml);
        $this->assertStringContainsString('min-width:', $triggerHtml);
        $this->assertStringContainsString('搜索菜单', $triggerHtml);
        $this->assertStringNotContainsString('filament-kit::kit.', $triggerHtml);

        $paletteHtml = view('filament-kit::components.navigation-command-palette', ['items' => []])->render();
        $this->assertStringContainsString('<style', $paletteHtml);
        $this->assertStringContainsString('fk-palette-dialog', $paletteHtml);
        $this->assertStringContainsString('color-mix(in srgb, var(--primary-500', $paletteHtml);
        $this->assertStringNotContainsString('rgba(var(--primary-', $paletteHtml);
        $this->assertStringNotContainsString('rgb(var(--primary-', $paletteHtml);
        $this->assertStringContainsString('ArrowDown', $paletteHtml);
        $this->assertStringContainsString('ArrowUp', $paletteHtml);
        $this->assertStringContainsString('isComposing', $paletteHtml);
        $this->assertStringContainsString('aria-selected', $paletteHtml);
        $this->assertStringContainsString('extractWords', $paletteHtml);
        $this->assertStringNotContainsString('isSubsequence(token, keywords)', $paletteHtml);

        $badgeHtml = view('filament-kit::components.environment-badge', ['indicator' => $indicator])->render();
        $this->assertStringContainsString('正式环境', $badgeHtml);

        $frameHtml = view('filament-kit::components.environment-frame', ['indicator' => $indicator])->render();
        $this->assertStringContainsString('fk-env-frame--production', $frameHtml);

        $titleHtml = view('filament-kit::components.environment-title', ['indicator' => $indicator])->render();
        $this->assertStringContainsString('[正式环境]', $titleHtml);

        $accordionHtml = view('filament-kit::components.sidebar-accordion', ['version' => 'all-collapsed-v1'])->render();
        $this->assertStringContainsString('all-collapsed-v1', $accordionHtml);
    }
}
