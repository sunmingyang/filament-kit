<style data-navigate-once>
    .fk-palette-backdrop {
        position: fixed; inset: 0; z-index: 60; display: flex; align-items: flex-start; justify-content: center;
        background: rgba(3, 7, 18, 0.55); padding: 12vh 1rem 1rem; backdrop-filter: blur(2px);
    }
    .fk-palette-dialog {
        width: 100%; max-width: 36rem; overflow: hidden; border-radius: 0.75rem;
        border: 1px solid #e5e7eb; background: #ffffff; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.28);
    }
    .dark .fk-palette-dialog { border-color: rgba(255, 255, 255, 0.12); background: #111827; }
    .fk-palette-header { display: flex; align-items: center; gap: 0.75rem; border-bottom: 1px solid #e5e7eb; padding: 0.75rem 1rem; }
    .dark .fk-palette-header { border-bottom-color: rgba(255, 255, 255, 0.1); }
    .fk-palette-input { width: 100%; border: 0; background: transparent; font-size: 0.875rem; color: #111827; outline: none; box-shadow: none; }
    .dark .fk-palette-input { color: #f9fafb; }
    .fk-palette-esc { border-radius: 0.25rem; border: 1px solid #d1d5db; padding: 0.125rem 0.375rem; font-size: 0.75rem; color: #6b7280; background: transparent; cursor: pointer; }
    .dark .fk-palette-esc { border-color: rgba(255, 255, 255, 0.15); color: #9ca3af; }
    .fk-palette-list { max-height: 20rem; overflow-y: auto; padding: 0.5rem; }
    .fk-palette-item {
        display: flex; width: 100%; align-items: center; justify-content: space-between; border-radius: 0.5rem;
        border: 0; background: transparent; padding: 0.625rem 0.75rem; text-align: left; font-size: 0.875rem;
        color: #374151; cursor: pointer; transition: background-color 0.12s ease;
    }
    .fk-palette-item:hover { background: rgba(156, 163, 175, 0.1); }
    .dark .fk-palette-item { color: #e5e7eb; }
    .fk-palette-item--active {
        background: color-mix(in srgb, var(--primary-500, #f59e0b) 16%, transparent) !important;
        color: var(--primary-700, #b45309) !important;
        box-shadow: inset 3px 0 0 var(--primary-500, #f59e0b);
    }
    .dark .fk-palette-item--active {
        background: color-mix(in srgb, var(--primary-400, #fbbf24) 22%, transparent) !important;
        color: var(--primary-300, #fcd34d) !important;
        box-shadow: inset 3px 0 0 var(--primary-400, #fbbf24);
    }
    .fk-palette-group { margin-inline-start: 0.75rem; flex-shrink: 0; border-radius: 0.375rem; background: rgba(156, 163, 175, 0.14); padding: 0.125rem 0.5rem; font-size: 0.75rem; color: #6b7280; }
    .dark .fk-palette-group { color: #9ca3af; }
    .fk-palette-item--active .fk-palette-group {
        background: color-mix(in srgb, var(--primary-500, #f59e0b) 22%, transparent);
        color: var(--primary-700, #b45309);
    }
    .dark .fk-palette-item--active .fk-palette-group {
        background: color-mix(in srgb, var(--primary-400, #fbbf24) 26%, transparent);
        color: var(--primary-200, #fde68a);
    }
    .fk-palette-footer {
        display: flex; align-items: center; justify-content: space-between; border-top: 1px solid #e5e7eb;
        background: #f9fafb; padding: 0.5rem 1rem; font-size: 0.75rem; color: #6b7280;
    }
    .dark .fk-palette-footer { border-top-color: rgba(255, 255, 255, 0.1); background: rgba(255, 255, 255, 0.04); color: #9ca3af; }
</style>

<div
    x-data="{
        open: false,
        query: '',
        activeIndex: 0,
        items: @js($items),
        init() {
            document.addEventListener('livewire:navigated', () => this.closePalette());
        },
        focusInput() {
            const applyFocus = () => {
                if (!this.open) return;
                const input = this.$refs.searchInput;
                if (input) { input.focus({ preventScroll: true }); input.select(); }
            };
            this.$nextTick(() => { applyFocus(); requestAnimationFrame(applyFocus); setTimeout(applyFocus, 30); });
        },
        openPalette() { this.open = true; this.activeIndex = 0; this.focusInput(); },
        closePalette() { this.open = false; this.query = ''; this.activeIndex = 0; },
        togglePalette() { this.open ? this.closePalette() : this.openPalette(); },
        isSubsequence(needle, haystack) {
            if (!needle) return true;
            let nIdx = 0;
            for (let hIdx = 0; hIdx < haystack.length && nIdx < needle.length; hIdx++) {
                if (haystack[hIdx] === needle[nIdx]) nIdx++;
            }
            return nIdx === needle.length;
        },
        extractWords(text) {
            return (text || '').toLowerCase().match(/[a-z0-9]+/g) || [];
        },
        scoreItem(item, tokens) {
            const label = (item.label || '').toLowerCase();
            const group = (item.group || '').toLowerCase();
            const keywords = (item.keywords || '').toLowerCase();
            const labelWords = this.extractWords(label);
            const groupWords = this.extractWords(group);
            const keywordWords = this.extractWords(keywords);
            let total = 0;
            for (const token of tokens) {
                let best = 0;
                if (/^[a-z0-9]+$/.test(token)) {
                    if (labelWords.includes(token)) best = 120;
                    else if (labelWords.some((w) => w.startsWith(token))) best = 100;
                    else if (groupWords.includes(token) || keywordWords.includes(token)) best = 85;
                    else if (token.length >= 2 && (groupWords.some((w) => w.startsWith(token)) || keywordWords.some((w) => w.startsWith(token)))) best = 70;
                    else if (token.length >= 3 && (label.includes(token) || keywordWords.some((w) => w.includes(token)))) best = 45;
                } else {
                    if (label.startsWith(token)) best = 100;
                    else if (label.includes(token)) best = 80;
                    else if (group.includes(token) || keywords.includes(token)) best = 50;
                    else if (token.length >= 2 && this.isSubsequence(token, label)) best = 30;
                }
                if (best === 0) return 0;
                total += best;
            }
            return total;
        },
        get filteredItems() {
            const q = this.query.trim().toLowerCase();
            if (q === '') return this.items.slice(0, 30);
            const tokens = q.split(/\s+/).filter(Boolean);
            const scored = [];
            for (let i = 0; i < this.items.length; i++) {
                const score = this.scoreItem(this.items[i], tokens);
                if (score > 0) scored.push({ item: this.items[i], score, idx: i });
            }
            scored.sort((a, b) => (b.score - a.score) || (a.idx - b.idx));
            return scored.map((entry) => entry.item);
        },
        moveSelection(delta) {
            const list = this.filteredItems;
            if (list.length === 0) { this.activeIndex = 0; return; }
            this.activeIndex = (this.activeIndex + delta + list.length) % list.length;
            this.$nextTick(() => this.$refs.resultsList?.querySelector(`[data-fk-nav-idx='${this.activeIndex}']`)?.scrollIntoView({ block: 'nearest' }));
        },
        navigateTo(item) {
            if (!item || !item.url) return;
            const url = item.url;
            const openInNewTab = item.openInNewTab === true;
            this.closePalette();
            if (openInNewTab) { window.open(url, '_blank', 'noopener'); return; }
            if (window.Livewire && typeof window.Livewire.navigate === 'function') { window.Livewire.navigate(url); return; }
            window.location.href = url;
        },
        activateSelected() {
            const list = this.filteredItems;
            if (list.length > 0) this.navigateTo(list[this.activeIndex] || list[0]);
        }
    }"
    x-on:keydown.window="
        if (($event.metaKey || $event.ctrlKey) && $event.key.toLowerCase() === 'k') {
            $event.preventDefault(); $event.stopPropagation(); togglePalette();
            return;
        }
        if (!open) return;
        if ($event.key === 'Escape') {
            $event.preventDefault(); closePalette();
            return;
        }
        if ($event.isComposing || $event.keyCode === 229) return;
        if ($event.key === 'ArrowDown') {
            $event.preventDefault(); moveSelection(1);
        } else if ($event.key === 'ArrowUp') {
            $event.preventDefault(); moveSelection(-1);
        } else if ($event.key === 'Enter') {
            $event.preventDefault(); activateSelected();
        }
    "
    x-on:fk-open-nav-palette.window="openPalette()"
    x-on:click.self="closePalette()"
    x-show="open"
    x-cloak
    class="fk-palette-backdrop"
    role="dialog"
    aria-modal="true"
>
    <div class="fk-palette-dialog">
        <div class="fk-palette-header">
            <svg style="width:1.25rem;height:1.25rem;flex-shrink:0;color:#9ca3af;" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
            </svg>
            <input
                x-ref="searchInput"
                x-model="query"
                x-on:input="activeIndex = 0"
                type="text"
                autofocus
                placeholder="{{ __('filament-kit::kit.nav_search.placeholder') }}"
                class="fk-palette-input"
            />
            <button type="button" x-on:click="closePalette()" class="fk-palette-esc">ESC</button>
        </div>

        <div x-ref="resultsList" class="fk-palette-list" role="listbox">
            <template x-if="filteredItems.length === 0">
                <div style="padding:2.5rem 0;text-align:center;font-size:0.875rem;color:#6b7280;">
                    {{ __('filament-kit::kit.nav_search.empty') }}
                </div>
            </template>

            <template x-for="(item, idx) in filteredItems" :key="item.url + '-' + idx">
                <button
                    type="button"
                    role="option"
                    :aria-selected="idx === activeIndex ? 'true' : 'false'"
                    :data-fk-nav-idx="idx"
                    x-on:mouseenter="activeIndex = idx"
                    x-on:click="navigateTo(item)"
                    :class="idx === activeIndex ? 'fk-palette-item fk-palette-item--active' : 'fk-palette-item'"
                >
                    <div style="display:flex;min-width:0;align-items:center;gap:0.5rem;">
                        <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:500;" x-text="item.label"></span>
                        <template x-if="item.openInNewTab"><span style="font-size:0.625rem;opacity:0.65;">↗</span></template>
                    </div>
                    <span class="fk-palette-group" x-text="item.group"></span>
                </button>
            </template>
        </div>

        <div class="fk-palette-footer">
            <div style="display:flex;align-items:center;gap:0.75rem;">
                <span><strong>↑↓</strong> {{ __('filament-kit::kit.nav_search.hint_navigate') }}</span>
                <span><strong>↵</strong> {{ __('filament-kit::kit.nav_search.hint_open') }}</span>
                <span><strong>ESC</strong> {{ __('filament-kit::kit.nav_search.hint_close') }}</span>
            </div>
            <span x-text="filteredItems.length"></span>
        </div>
    </div>
</div>
