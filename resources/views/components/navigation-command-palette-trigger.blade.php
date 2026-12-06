<style data-navigate-once>
    .fk-nav-trigger-wrap { display: none; align-items: center; margin-inline-end: 0.5rem; }
    @media (min-width: 640px) { .fk-nav-trigger-wrap { display: flex; } }
    .fk-nav-trigger-btn {
        display: flex; align-items: center; justify-content: space-between; gap: 0.5rem;
        min-width: 13.5rem; width: 15.5rem; height: 2.25rem;
        padding: 0 0.5rem 0 0.75rem; border-radius: 0.5rem;
        border: 1px solid #d1d5db; background: #ffffff;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
        font-size: 0.875rem; line-height: 1.25rem; color: #9ca3af;
        cursor: text; transition: border-color 0.15s ease, box-shadow 0.15s ease, color 0.15s ease;
    }
    @media (min-width: 1024px) { .fk-nav-trigger-btn { width: 16.5rem; } }
    .fk-nav-trigger-btn:hover,
    .fk-nav-trigger-btn:focus-visible {
        border-color: var(--primary-500, #f59e0b);
        box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary-500, #f59e0b) 18%, transparent);
        color: #6b7280;
        outline: none;
    }
    .dark .fk-nav-trigger-btn {
        border-color: rgba(255, 255, 255, 0.16);
        background: rgba(255, 255, 255, 0.05);
        color: #9ca3af;
    }
    .dark .fk-nav-trigger-btn:hover,
    .dark .fk-nav-trigger-btn:focus-visible {
        border-color: var(--primary-400, #fbbf24);
        box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary-400, #fbbf24) 22%, transparent);
        color: #d1d5db;
    }
    .fk-nav-trigger-placeholder {
        flex: 1; text-align: left; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    }
    .fk-nav-kbd {
        flex-shrink: 0; border-radius: 0.375rem; border: 1px solid #e5e7eb; background: #f9fafb;
        padding: 0.125rem 0.375rem; font-size: 0.6875rem; font-weight: 500; line-height: 1rem; color: #6b7280;
    }
    .dark .fk-nav-kbd { border-color: rgba(255, 255, 255, 0.14); background: rgba(17, 24, 39, 0.85); color: #9ca3af; }
</style>
<div
    class="fk-nav-trigger-wrap"
    x-data="{ shortcut: /Mac|iPhone|iPad|iPod/i.test(navigator.userAgentData?.platform || navigator.platform || navigator.userAgent || '') ? '⌘K' : 'Ctrl K' }"
>
    <button
        type="button"
        aria-label="{{ __('filament-kit::kit.nav_search.trigger') }}"
        x-on:click.stop.prevent="$el.blur(); window.dispatchEvent(new CustomEvent('fk-open-nav-palette'))"
        class="fk-nav-trigger-btn"
    >
        <svg style="width:1rem;height:1rem;flex-shrink:0;color:#9ca3af;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
        </svg>
        <span class="fk-nav-trigger-placeholder">{{ __('filament-kit::kit.nav_search.trigger') }}</span>
        <kbd x-text="shortcut" class="fk-nav-kbd">⌘K</kbd>
    </button>
</div>
