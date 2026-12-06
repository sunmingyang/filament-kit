@if ($indicator['show_frame'] === true)
    <style data-navigate-once>
        .fk-env-frame {
            position: fixed; top: 0; left: 0; right: 0; height: 3px; z-index: 70; pointer-events: none;
        }
        .fk-env-frame--production { background: #ef4444; box-shadow: 0 0 8px rgba(239, 68, 68, 0.55); }
        .fk-env-frame--staging { background: #f59e0b; }
        .fk-env-frame--local { background: #10b981; }
    </style>
    <div aria-hidden="true" class="fk-env-frame fk-env-frame--{{ $indicator['tone'] }}"></div>
@endif
