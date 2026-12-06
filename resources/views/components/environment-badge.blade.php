@if ($indicator['enabled'] === true)
    <style data-navigate-once>
        .fk-env-badge {
            display: inline-flex; align-items: center; border-radius: 9999px;
            padding: 0.1875rem 0.625rem; font-size: 0.75rem; font-weight: 600;
            line-height: 1rem; margin-inline-start: 0.5rem; user-select: none;
        }
        .fk-env-badge--local { background: rgba(16, 185, 129, 0.14); color: #047857; border: 1px solid rgba(16, 185, 129, 0.35); }
        .fk-env-badge--staging { background: rgba(245, 158, 11, 0.16); color: #b45309; border: 1px solid rgba(245, 158, 11, 0.4); }
        .fk-env-badge--production { background: rgba(239, 68, 68, 0.16); color: #b91c1c; border: 1px solid rgba(239, 68, 68, 0.45); }
        .fk-env-badge--unknown { background: rgba(107, 114, 128, 0.14); color: #374151; border: 1px solid rgba(107, 114, 128, 0.35); }
        .dark .fk-env-badge--local { color: #6ee7b7; }
        .dark .fk-env-badge--staging { color: #fcd34d; }
        .dark .fk-env-badge--production { color: #fca5a5; }
        .dark .fk-env-badge--unknown { color: #d1d5db; }
    </style>
    <span class="fk-env-badge fk-env-badge--{{ $indicator['tone'] }}">{{ $indicator['label'] }}</span>
@endif
