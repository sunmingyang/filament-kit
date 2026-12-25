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
use Sunmingyang\FilamentKit\Filament\Actions\ClearAdminPasskeysAction;
use Sunmingyang\FilamentKit\Filament\Actions\ResetAdminPasswordAction;
use Sunmingyang\FilamentKit\Filament\Actions\ResetAdminTotpAction;

class RescueHashedCastAdminsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(RescueHashedCastAdmin::query())
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('email'),
            ])
            ->recordActions([
                ResetAdminPasswordAction::make(),
                ResetAdminTotpAction::make(),
                ClearAdminPasskeysAction::make(),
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
