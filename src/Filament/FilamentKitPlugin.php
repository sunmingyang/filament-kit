<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament;

use AdriaanZon\FilamentPasskeys\PasskeyAuthentication;
use Closure;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Laravel\Passkeys\Passkeys;
use Laravel\Telescope\Telescope;
use Opcodes\LogViewer\LogViewerServiceProvider;
use Sunmingyang\FilamentKit\Environment\EnvironmentIndicator;
use Sunmingyang\FilamentKit\Filament\Resources\LanguageLines\LanguageLineResource;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureConsoleHostIsolation;
use Sunmingyang\FilamentKit\Http\Middleware\EnsureDynamicMultiFactorAuthentication;
use Sunmingyang\FilamentKit\Http\Middleware\SyncPanelPasskeyGuard;
use Sunmingyang\FilamentKit\Navigation\NavigationSearchIndex;

class FilamentKitPlugin implements Plugin
{
    public const string ID = 'sunmingyang-filament-kit';

    /** @var array{spa: bool, breadcrumbs: bool, collapsibleGroups: bool, databaseNotifications: bool, polling: string}|null */
    private ?array $defaultsConfig = null;

    /** @var array{totp: bool, passkeys: string|bool, required: bool|Closure}|null */
    private ?array $mfaConfig = null;

    private bool $hostIsolationEnabled = false;

    /** @var array{synonymGroups: array<int, array<int, string>>, disableGlobalSearch: bool}|null */
    private ?array $navSearchConfig = null;

    /** @var array{enabled: bool|Closure|null, showFrameIn: array<int, string>}|null */
    private ?array $envConfig = null;

    private ?string $sidebarAccordionVersion = null;

    /** @var array{group: ?string, horizonUrl: ?string, telescopeUrl: ?string, logViewerUrl: ?string, canAccess: ?Closure}|null */
    private ?array $observabilityNavConfig = null;

    private bool $translationsEnabled = false;

    public static function make(): static
    {
        return new static;
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function shouldRequireMfa(): bool
    {
        if ($this->mfaConfig === null) {
            return false;
        }

        $required = $this->mfaConfig['required'];

        return $required instanceof Closure ? (bool) $required() : $required;
    }

    public function defaults(
        bool $spa = true,
        bool $breadcrumbs = false,
        bool $collapsibleGroups = true,
        bool $databaseNotifications = true,
        string $polling = '30s',
    ): static {
        $this->defaultsConfig = compact('spa', 'breadcrumbs', 'collapsibleGroups', 'databaseNotifications', 'polling');

        return $this;
    }

    public function mfa(bool $totp = true, string|bool $passkeys = 'auto', bool|Closure $required = true): static
    {
        $this->mfaConfig = compact('totp', 'passkeys', 'required');

        return $this;
    }

    public function hostIsolation(bool $enabled = true): static
    {
        $this->hostIsolationEnabled = $enabled;

        return $this;
    }

    /** @param array<int, array<int, string>> $synonymGroups */
    public function navigationSearch(bool $enabled = true, array $synonymGroups = [], bool $disableGlobalSearch = true): static
    {
        $this->navSearchConfig = $enabled ? compact('synonymGroups', 'disableGlobalSearch') : null;

        return $this;
    }

    /** @param array<int, string> $showFrameIn */
    public function environmentIndicator(bool|Closure|null $enabled = null, array $showFrameIn = ['production', 'staging']): static
    {
        $this->envConfig = compact('enabled', 'showFrameIn');

        return $this;
    }

    public function sidebarAccordion(bool $enabled = true, string $collapseAllVersion = 'all-collapsed-v1'): static
    {
        $this->sidebarAccordionVersion = $enabled ? $collapseAllVersion : null;

        return $this;
    }

    public function observabilityNavigation(
        bool $enabled = true,
        ?string $group = null,
        ?string $horizonUrl = null,
        ?string $telescopeUrl = null,
        ?string $logViewerUrl = null,
        ?Closure $canAccess = null,
    ): static {
        $this->observabilityNavConfig = $enabled
            ? compact('group', 'horizonUrl', 'telescopeUrl', 'logViewerUrl', 'canAccess')
            : null;

        return $this;
    }

    public function translations(bool $enabled = true): static
    {
        $this->translationsEnabled = $enabled;

        return $this;
    }

    public function register(Panel $panel): void
    {
        if ($this->defaultsConfig !== null) {
            $panel
                ->breadcrumbs($this->defaultsConfig['breadcrumbs'])
                ->collapsibleNavigationGroups($this->defaultsConfig['collapsibleGroups']);

            if ($this->defaultsConfig['databaseNotifications']) {
                $panel->databaseNotifications()->databaseNotificationsPolling($this->defaultsConfig['polling']);
            }
            if ($this->defaultsConfig['spa']) {
                $panel->spa(hasPrefetching: true);
            }
        }

        if ($this->mfaConfig !== null) {
            $providers = [];
            if ($this->mfaConfig['totp']) {
                $providers[] = AppAuthentication::make()->recoverable()->regenerableRecoveryCodes(false);
            }
            if (
                in_array($this->mfaConfig['passkeys'], ['auto', 'adriaanzon', true], true)
                && class_exists(PasskeyAuthentication::class)
            ) {
                $providers[] = PasskeyAuthentication::make();
            }
            if ($providers !== []) {
                if ($this->mfaConfig['required'] instanceof Closure) {
                    $panel
                        ->multiFactorAuthentication(providers: $providers, isRequired: true)
                        ->multiFactorAuthenticationRequiredMiddlewareName(EnsureDynamicMultiFactorAuthentication::class);
                } else {
                    $panel->multiFactorAuthentication(providers: $providers, isRequired: $this->mfaConfig['required']);
                }
            }
        }

        if ($this->hostIsolationEnabled) {
            $panel->middleware([EnsureConsoleHostIsolation::class]);
        }

        if (class_exists(Passkeys::class) && (bool) config('filament-kit.passkeys.enforce_multi_guard_isolation', true)) {
            $panel->middleware([SyncPanelPasskeyGuard::class]);
        }

        if ($this->navSearchConfig !== null) {
            if ($this->navSearchConfig['disableGlobalSearch']) {
                $panel->globalSearch(false);
            }
            $synonyms = $this->navSearchConfig['synonymGroups'];
            $panel
                ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, static fn (): string => Filament::auth()->check()
                    ? view('filament-kit::components.navigation-command-palette-trigger')->render()
                    : '')
                ->renderHook(PanelsRenderHook::BODY_END, static fn (): string => Filament::auth()->check()
                    ? view('filament-kit::components.navigation-command-palette', ['items' => NavigationSearchIndex::forCurrentPanel($synonyms)])->render()
                    : '');
        }

        if ($this->envConfig !== null) {
            $condition = $this->envConfig['enabled'];
            $frameTones = $this->envConfig['showFrameIn'];
            $resolve = static fn (): array => app(EnvironmentIndicator::class)->current($condition, $frameTones);

            $panel
                ->renderHook(PanelsRenderHook::TOPBAR_END, static fn (): string => view('filament-kit::components.environment-badge', ['indicator' => $resolve()])->render())
                ->renderHook(PanelsRenderHook::BODY_START, static fn (): string => view('filament-kit::components.environment-frame', ['indicator' => $resolve()])->render())
                ->renderHook(PanelsRenderHook::BODY_END, static fn (): string => view('filament-kit::components.environment-title', ['indicator' => $resolve()])->render());
        }

        if ($this->sidebarAccordionVersion !== null) {
            $version = $this->sidebarAccordionVersion;
            $panel->renderHook(PanelsRenderHook::BODY_END, static fn (): string => view('filament-kit::components.sidebar-accordion', ['version' => $version])->render());
        }

        if ($this->translationsEnabled) {
            $panel->resources([LanguageLineResource::class]);
        }
    }

    public function boot(Panel $panel): void
    {
        if ($this->observabilityNavConfig !== null) {
            $items = $this->buildObservabilityItems($this->observabilityNavConfig);
            if ($items !== []) {
                $panel->navigationItems($items);
            }
        }
    }

    /**
     * @param  array{group: ?string, horizonUrl: ?string, telescopeUrl: ?string, logViewerUrl: ?string, canAccess: ?Closure}  $cfg
     * @return array<int, NavigationItem>
     */
    private function buildObservabilityItems(array $cfg): array
    {
        $group = $cfg['group'] ?? static fn (): string => __('filament-kit::kit.observability.group');
        $canAccess = $cfg['canAccess'] ?? static fn (): bool => Filament::auth()->check();
        $items = [];

        $candidates = [
            ['key' => 'horizon', 'icon' => 'heroicon-o-queue-list', 'url' => $cfg['horizonUrl'] ?? (string) config('filament-kit.observability.horizon_path', '/horizon'), 'available' => class_exists(Horizon::class) && Route::has('horizon.index'), 'sort' => 910],
            ['key' => 'telescope', 'icon' => 'heroicon-o-magnifying-glass-circle', 'url' => $cfg['telescopeUrl'] ?? (string) config('filament-kit.observability.telescope_path', '/telescope'), 'available' => class_exists(Telescope::class) && Route::has('telescope'), 'sort' => 920],
            ['key' => 'log_viewer', 'icon' => 'heroicon-o-document-text', 'url' => $cfg['logViewerUrl'] ?? (string) config('filament-kit.observability.log_viewer_path', '/log-viewer'), 'available' => class_exists(LogViewerServiceProvider::class) && Route::has('log-viewer.index'), 'sort' => 930],
        ];

        foreach ($candidates as $c) {
            if (! $c['available']) {
                continue;
            }
            $labelKey = 'filament-kit::kit.observability.'.$c['key'];
            $items[] = NavigationItem::make($c['key'])
                ->label(static fn (): string => __($labelKey))
                ->group($group)
                ->icon($c['icon'])
                ->url($c['url'], shouldOpenInNewTab: true)
                ->sort($c['sort'])
                ->visible($canAccess);
        }

        return $items;
    }
}
