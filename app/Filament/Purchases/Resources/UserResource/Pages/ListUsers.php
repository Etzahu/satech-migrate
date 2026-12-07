<?php

namespace App\Filament\Purchases\Resources\UserResource\Pages;

use App\Filament\Purchases\Resources\UserResource;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'activos' => Tab::make('Activos')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('active', true))
                ->badge(fn (): int => User::query()->where('active', true)->count()),
            'inactivos' => Tab::make('Inactivos')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('active', false))
                ->badge(fn (): int => User::query()->where('active', false)->count())
                ->badgeColor('gray'),
            'todos' => Tab::make('Todos'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'activos';
    }
}
