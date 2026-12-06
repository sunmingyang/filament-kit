<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Navigation;

use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;

final class NavigationSearchIndex
{
    /** @var array<int, array<int, string>> */
    public const array DEFAULT_SYNONYM_GROUPS = [
        ['设置', '配置', '系统', '参数', 'settings', 'config', 'system'],
        ['用户', '账号', '成员', '管理员', 'users', 'account', 'admin', 'staff'],
        ['权限', '角色', '鉴权', 'roles', 'permissions', 'shield', 'rbac'],
        ['日志', '审计', '记录', 'logs', 'audit', 'activity', 'viewer'],
        ['队列', '任务', '异步', '调度', 'queue', 'jobs', 'horizon', 'schedule'],
        ['监控', '观测', '调试', '健康', 'monitor', 'health', 'telescope', 'observability'],
        ['安全', '双因素', '密钥', '白名单', 'security', 'mfa', 'totp', 'passkey', 'whitelist'],
        ['ai', '智能', '模型', '提示词', 'prompt', 'llm'],
    ];

    /**
     * @param  array<int, array<int, string>>  $extraSynonymGroups
     * @return array<int, array{group: string, label: string, url: string, openInNewTab: bool, keywords: string}>
     */
    public static function forCurrentPanel(array $extraSynonymGroups = []): array
    {
        $panel = Filament::getCurrentPanel();
        if ($panel === null || ! $panel->auth()->check()) {
            return [];
        }

        $excludedSegments = array_values(array_filter([
            strtolower(trim($panel->getPath(), '/')),
        ]));

        return self::fromGroups($panel->getNavigation(), $extraSynonymGroups, $excludedSegments);
    }

    /**
     * @param  array<int, NavigationGroup>  $groups
     * @param  array<int, array<int, string>>  $extraSynonymGroups
     * @param  array<int, string>  $excludedPathSegments
     * @return array<int, array{group: string, label: string, url: string, openInNewTab: bool, keywords: string}>
     */
    public static function fromGroups(
        array $groups,
        array $extraSynonymGroups = [],
        array $excludedPathSegments = ['admin'],
    ): array {
        $synonymGroups = [...self::DEFAULT_SYNONYM_GROUPS, ...$extraSynonymGroups];
        $entries = [];

        foreach ($groups as $group) {
            if (! $group instanceof NavigationGroup) {
                continue;
            }

            $groupLabel = (string) ($group->getLabel() ?? '');
            foreach ($group->getItems() as $item) {
                self::collectItem($item, $groupLabel, $entries, $synonymGroups, $excludedPathSegments);
            }
        }

        return $entries;
    }

    /**
     * @param  array<int, array{group: string, label: string, url: string, openInNewTab: bool, keywords: string}>  $entries
     * @param  array<int, array<int, string>>  $synonymGroups
     * @param  array<int, string>  $excludedPathSegments
     */
    private static function collectItem(
        NavigationItem $item,
        string $groupLabel,
        array &$entries,
        array $synonymGroups,
        array $excludedPathSegments,
    ): void {
        if (! $item->isVisible()) {
            return;
        }

        $url = $item->getUrl();
        $label = trim((string) $item->getLabel());

        if ($url !== null && $url !== '' && $label !== '') {
            $entries[] = [
                'group' => $groupLabel,
                'label' => $label,
                'url' => $url,
                'openInNewTab' => $item->shouldOpenUrlInNewTab(),
                'keywords' => self::buildKeywords($groupLabel, $label, $url, $synonymGroups, $excludedPathSegments),
            ];
        }

        foreach ($item->getChildItems() as $childItem) {
            self::collectItem($childItem, $groupLabel, $entries, $synonymGroups, $excludedPathSegments);
        }
    }

    /**
     * @param  array<int, array<int, string>>  $synonymGroups
     * @param  array<int, string>  $excludedPathSegments
     */
    private static function buildKeywords(
        string $groupLabel,
        string $label,
        string $url,
        array $synonymGroups,
        array $excludedPathSegments,
    ): string {
        $tokens = array_filter([$groupLabel, $label], static fn (string $t): bool => $t !== '');

        $excludedTokens = [];
        foreach ($excludedPathSegments as $excluded) {
            foreach (preg_split('/[\/\-_]+/', strtolower(trim($excluded, '/ '))) ?: [] as $part) {
                if ($part !== '') {
                    $excludedTokens[$part] = true;
                }
            }
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach (preg_split('/[\/\-_]+/', trim($path, '/')) ?: [] as $segment) {
            $normalized = strtolower(trim($segment));
            if ($normalized !== '' && ! isset($excludedTokens[$normalized])) {
                $tokens[] = $normalized;
            }
        }

        $haystack = strtolower(implode(' ', $tokens));

        foreach ($synonymGroups as $synonyms) {
            foreach ($synonyms as $term) {
                if ($term === '') {
                    continue;
                }
                $needle = strtolower($term);
                $matched = preg_match('/^[a-z0-9]+$/', $needle) === 1
                    ? preg_match('/(?<![a-z0-9])'.preg_quote($needle, '/').'(?![a-z0-9])/', $haystack) === 1
                    : str_contains($haystack, $needle);
                if ($matched) {
                    array_push($tokens, ...array_filter($synonyms, static fn (string $s): bool => $s !== ''));
                    break;
                }
            }
        }

        return implode(' ', array_values(array_unique($tokens)));
    }
}
