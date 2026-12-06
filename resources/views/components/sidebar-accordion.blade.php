<script data-filament-kit-sidebar-accordion data-navigate-once>
    document.addEventListener('DOMContentLoaded', () => {
        let attempts = 0;
        const wait = setInterval(() => {
            const sidebar = window.Alpine?.store?.('sidebar');
            if (!sidebar || typeof sidebar.toggleCollapsedGroup !== 'function') {
                if (++attempts > 60) clearInterval(wait);
                return;
            }
            clearInterval(wait);
            if (sidebar.__fkAccordionPatched === true) return;
            sidebar.__fkAccordionPatched = true;

            const originalToggle = sidebar.toggleCollapsedGroup.bind(sidebar);
            const getTopLevelLabels = () => Array.from(document.querySelectorAll('.fi-sidebar-group[data-group-label]'))
                .map((g) => g.getAttribute('data-group-label'))
                .filter((l) => l && !l.startsWith('sub_navigation_'));

            sidebar.toggleCollapsedGroup = (label) => {
                const wasCollapsed = sidebar.groupIsCollapsed(label);
                if (wasCollapsed && label && !label.startsWith('sub_navigation_')) {
                    getTopLevelLabels().forEach((other) => {
                        if (other !== label && !sidebar.groupIsCollapsed(other)) {
                            originalToggle(other);
                        }
                    });
                }
                originalToggle(label);
            };
            const version = @js($version);
            const versionKey = 'fkSidebarCollapsedGroupsVersion';
            let savedScroll = 0;

            const getNav = () => document.querySelector('.fi-main-sidebar .fi-sidebar-nav');

            const collapseAllOnce = () => {
                if (window.localStorage.getItem(versionKey) === version) return;
                const labels = Array.from(document.querySelectorAll('.fi-sidebar-group[data-group-label]'))
                    .map((g) => g.getAttribute('data-group-label'))
                    .filter((l) => l && !l.startsWith('sub_navigation_'));
                if (labels.length === 0) return;
                sidebar.collapsedGroups = labels;
                window.localStorage.setItem(versionKey, version);
            };

            const expandActive = () => {
                document.querySelectorAll('.fi-sidebar-group[data-group-label]').forEach((g) => {
                    const label = g.getAttribute('data-group-label');
                    if (label && g.querySelector('.fi-sidebar-item.fi-active') && sidebar.groupIsCollapsed(label)) {
                        originalToggle(label);
                    }
                });
            };

            const restoreScroll = () => { const nav = getNav(); if (nav) nav.scrollTop = savedScroll; };

            collapseAllOnce();
            expandActive();

            document.addEventListener('livewire:navigating', () => { const nav = getNav(); if (nav) savedScroll = nav.scrollTop; });
            document.addEventListener('livewire:navigated', () => {
                collapseAllOnce();
                expandActive();
                restoreScroll();
                requestAnimationFrame(restoreScroll);
                setTimeout(restoreScroll, 300);
            });
        }, 50);
    });
</script>
