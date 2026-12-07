<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\Product;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Nuevo plan'),
        ];
    }

    /**
     * La tarifa pública y los planes armados para un cliente se administran
     * por separado: así ajustar precios en lote nunca alcanza a un acuerdo
     * particular por descuido.
     */
    public function getTabs(): array
    {
        return [
            'comerciales' => Tab::make('Planes comerciales')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('client_id'))
                ->badge(fn () => Product::whereNull('client_id')->count()),
            'a_medida' => Tab::make('Planes a medida')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('client_id'))
                ->badge(fn () => Product::whereNotNull('client_id')->count() ?: null),
            'todos' => Tab::make('Todos'),
        ];
    }
}
