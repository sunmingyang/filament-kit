@if ($indicator['enabled'] === true)
    <script data-navigate-once>
        (() => {
            const titlePrefix = @js($indicator['title_prefix']);
            const knownPrefixes = @js($indicator['known_prefixes']);

            const applyPrefix = () => {
                let normalized = document.title;
                for (const prefix of knownPrefixes) {
                    if (normalized.startsWith(`${prefix} `)) normalized = normalized.slice(prefix.length + 1);
                    if (normalized === prefix) normalized = '';
                }
                normalized = normalized.trim();
                document.title = normalized.length === 0 ? titlePrefix : `${titlePrefix} ${normalized}`;
            };

            applyPrefix();
            document.addEventListener('livewire:navigated', applyPrefix);
        })();
    </script>
@endif
