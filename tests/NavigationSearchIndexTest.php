<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Sunmingyang\FilamentKit\Navigation\NavigationSearchIndex;

class NavigationSearchIndexTest extends TestCase
{
    public function test_from_groups_filters_hidden_items_and_strips_stealth_entry_path(): void
    {
        $groups = [
            NavigationGroup::make('系统管理')->items([
                NavigationItem::make('操作员列表')
                    ->url('https://ops.example.com/secret-ops/users')
                    ->visible(true),
                NavigationItem::make('机密财务')
                    ->url('https://ops.example.com/secret-ops/finance')
                    ->visible(false),
                NavigationItem::make('父级菜单')
                    ->url('https://ops.example.com/secret-ops/parent')
                    ->childItems([
                        NavigationItem::make('子级队列监控')
                            ->url('https://ops.example.com/secret-ops/horizon')
                            ->openUrlInNewTab(),
                    ]),
            ]),
        ];

        $entries = NavigationSearchIndex::fromGroups(
            groups: $groups,
            extraSynonymGroups: [['结算', '出账', 'settlement']],
            excludedPathSegments: ['secret-ops'],
        );

        $this->assertCount(3, $entries);
        $labels = array_column($entries, 'label');
        $this->assertContains('操作员列表', $labels);
        $this->assertContains('子级队列监控', $labels);
        $this->assertNotContains('机密财务', $labels);

        $usersEntry = $entries[0];
        $this->assertStringContainsString('users', $usersEntry['keywords']);
        $this->assertStringNotContainsString('secret-ops', $usersEntry['keywords']);
        $this->assertNotContains('secret', explode(' ', $usersEntry['keywords']));
        $this->assertNotContains('ops', explode(' ', $usersEntry['keywords']));
        $this->assertStringContainsString('账号', $usersEntry['keywords']);

        $childEntry = $entries[2];
        $this->assertTrue($childEntry['openInNewTab']);
        $this->assertStringContainsString('horizon', $childEntry['keywords']);
    }

    public function test_for_current_panel_returns_empty_when_unauthenticated(): void
    {
        $this->assertSame([], NavigationSearchIndex::forCurrentPanel());
    }
}
