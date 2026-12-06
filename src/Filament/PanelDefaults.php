<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Filament;

use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

final class PanelDefaults
{
    public static function configure(bool $defaultSortDesc = true, bool $disableNativeSelect = true): void
    {
        if ($defaultSortDesc) {
            Table::configureUsing(static fn (Table $table): Table => $table->defaultSort('id', 'desc'));
        }

        if ($disableNativeSelect) {
            Select::configureUsing(static fn (Select $select): Select => $select->native(false));
            SelectFilter::configureUsing(static fn (SelectFilter $filter): SelectFilter => $filter->native(false));
        }
    }
}
