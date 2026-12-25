<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests\Fixtures\AdminRescue;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Sunmingyang\FilamentKit\Filament\Actions\AdminRescueActionGroup;

class RescueAdminsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(RescueAppAuthAdmin::query())
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('email'),
            ])
            ->recordActions([
                AdminRescueActionGroup::make(),
            ]);
    }

    public function render(): View|string
    {
        return <<<'BLADE'
        <div>
            {{ $this->table }}
            <x-filament-actions::modals />
        </div>
        BLADE;
    }
}
