<style data-navigate-once>
    .fk-nav-trigger-wrap { display: none; align-items: center; margin-inline-end: 0.5rem; }
    @media (min-width: 640px) { .fk-nav-trigger-wrap { display: flex; } }
    .fk-nav-trigger-btn {
        display: inline-flex; align-items: center; gap: 0.5rem; border-radius: 0.5rem;
        border: 1px solid rgba(156, 163, 175, 0.35); background: rgba(156, 163, 175, 0.08);
        padding: 0.375rem 0.75rem; font-size: 0.875rem; line-height: 1.25rem; color: #6b7280;
        cursor: pointer; transition: all 0.15s ease;
    }
    .fk-nav-trigger-btn:hover { border-color: rgba(156, 163, 175, 0.6); background: rgba(255, 255, 255, 0.9); color: #111827; }
    .dark .fk-nav-trigger-btn { color: #9ca3af; border-color: rgba(255, 255, 255, 0.12); background: rgba(255, 255, 255, 0.05); }
    .dark .fk-nav-trigger-btn:hover { border-color: rgba(255, 255, 255, 0.24); background: rgba(255, 255, 255, 0.1); color: #f3f4f6; }
    .fk-nav-kbd {
        border-radius: 0.25rem; border: 1px solid rgba(156, 163, 175, 0.35); background: rgba(255, 255, 255, 0.85);
        padding: 0.125rem 0.375rem; font-size: 0.6875rem; font-weight: 500; color: #6b7280;
    }
    .dark .fk-nav-kbd { border-color: rgba(255, 255, 255, 0.16); background: rgba(17, 24, 39, 0.85); color: #9ca3af; }
</style>
<div
    class="fk-nav-trigger-wrap"
    x-data="{ shortcut: /Mac|iPhone|iPad|iPod/i.test(navigator.userAgentData?.platform || navigator.platform || navigator.userAgent || '') ? '⌘K' : 'Ctrl K' }"
>
    <button
        type="button"
        x-on:click.stop.prevent="$el.blur(); window.dispatchEvent(new CustomEvent('fk-open-nav-palette'))"
        class="fk-nav-trigger-btn"
    >
        <svg style="width:1rem;height:1rem;flex-shrink:0;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
        </svg>
        <span>{{ __('filament-kit::kit.nav_search.trigger') }}</span>
        <kbd x-text="shortcut" class="fk-nav-kbd">⌘K</kbd>
    </button>
</div>
