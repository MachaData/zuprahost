<?php

namespace App\Filament\Resources\ServiceResource\Pages;

use App\Filament\Resources\ServiceResource;
use App\Models\Service;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListServices extends ListRecords
{
    protected static string $resource = ServiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Contratar servicio'),
        ];
    }

    /**
     * Las vistas que se consultan a diario: lo que hay que renovar esta
     * semana no debería exigir armar un filtro cada vez.
     */
    public function getTabs(): array
    {
        $soon = fn (Builder $query) => $query
            ->whereIn('status', ['activo', 'suspendido'])
            ->whereDate('ends_at', '>=', today())
            ->whereDate('ends_at', '<=', today()->addDays(30));

        return [
            'todos' => Tab::make('Todos'),
            'activos' => Tab::make('Activos')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'activo')),
            'por_vencer' => Tab::make('Vencen en 30 días')
                ->modifyQueryUsing($soon)
                ->badge(fn () => $soon(Service::query())->count() ?: null)
                ->badgeColor('warning'),
            'vencidos' => Tab::make('Vencidos')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'vencido'))
                ->badge(fn () => Service::where('status', 'vencido')->count() ?: null)
                ->badgeColor('danger'),
            'solicitadas' => Tab::make('Renovación solicitada')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('renewal_requested_at'))
                ->badge(fn () => Service::whereNotNull('renewal_requested_at')->count() ?: null)
                ->badgeColor('warning'),
            'pendientes' => Tab::make('Pendientes de alta')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'pendiente')),
            'bajas' => Tab::make('Suspendidos y cancelados')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['suspendido', 'cancelado'])),
        ];
    }
}
