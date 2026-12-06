<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use DateTimeInterface;
use Sunmingyang\FilamentKit\Contracts\ObservabilitySettings;
use Sunmingyang\FilamentKit\Environment\EnvironmentIndicator;

class EnvironmentIndicatorTest extends TestCase
{
    public function test_resolves_environment_metadata_for_zh_and_en(): void
    {
        $indicator = new EnvironmentIndicator;

        $this->app->setLocale('zh_CN');
        $prod = $indicator->resolve('production');
        $this->assertTrue($prod['enabled']);
        $this->assertTrue($prod['show_frame']);
        $this->assertSame('正式环境', $prod['label']);
        $this->assertSame('danger', $prod['badge_color']);
        $this->assertSame('[正式环境]', $prod['title_prefix']);

        $local = $indicator->resolve('local');
        $this->assertFalse($local['show_frame']);
        $this->assertSame('success', $local['badge_color']);

        $this->app->setLocale('en');
        $staging = $indicator->resolve('staging');
        $this->assertSame('Staging', $staging['label']);
        $this->assertSame('warning', $staging['badge_color']);
        $this->assertSame('[Staging]', $staging['title_prefix']);
    }

    public function test_respects_observability_settings_toggle(): void
    {
        $settings = new class implements ObservabilitySettings
        {
            public function isEnvironmentIndicatorEnabled(): bool
            {
                return false;
            }

            public function telescopeEnabledUntil(): ?DateTimeInterface
            {
                return null;
            }
        };

        $indicator = new EnvironmentIndicator($settings);
        $resolved = $indicator->resolve('production');

        $this->assertFalse($resolved['enabled']);
        $this->assertFalse($resolved['show_frame']);
    }
}
