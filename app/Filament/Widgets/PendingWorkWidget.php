<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\ServiceResource;
use App\Filament\Resources\TicketResource;
use App\Support\Metrics;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Lo que está esperando a alguien del equipo. Cada tarjeta lleva a la lista
 * ya filtrada, y cada persona ve solo lo que su rol puede atender.
 */
class PendingWorkWidget extends BaseWidget
{
    protected static ?int $sort = 2;

    protected ?string $heading = 'Por atender';

    protected static ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $user = auth()->user();
        $work = Metrics::pendingWork();
        $stats = [];

        if ($user?->can('view payment')) {
            $stats[] = Stat::make('Pagos por validar', $work['payments'])
                ->description('Comprobantes que subieron los clientes')
                ->color($work['payments'] ? 'warning' : 'gray')
                ->icon('heroicon-o-banknotes')
                ->url(PaymentResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pendiente']]]));
        }

        if ($user?->can('view service')) {
            $stats[] = Stat::make('Renovaciones solicitadas', $work['renewals'])
                ->description($work['pending_services']
                    ? $work['pending_services'].' servicios pendientes de alta'
                    : 'Pedidas desde el portal')
                ->color($work['renewals'] || $work['pending_services'] ? 'warning' : 'gray')
                ->icon('heroicon-o-arrow-path')
                ->url(ServiceResource::getUrl('index', [
                    'activeTab' => $work['renewals'] || ! $work['pending_services'] ? 'solicitadas' : 'pendientes',
                ]));

            $expiring = Metrics::expiringCount(30);

            $stats[] = Stat::make('Vencen en 30 días', $expiring)
                ->description('Servicios y dominios')
                ->color($expiring ? 'info' : 'gray')
                ->icon('heroicon-o-calendar-days')
                ->url(ServiceResource::getUrl('index', ['activeTab' => 'por_vencer']));
        }

        if ($user?->can('view ticket')) {
            $stats[] = Stat::make('Tickets abiertos', $work['tickets'])
                ->description('Esperan respuesta del equipo')
                ->color($work['tickets'] ? 'info' : 'gray')
                ->icon('heroicon-o-lifebuoy')
                ->url(TicketResource::getUrl('index'));
        }

        if ($user?->can('update invoice') && $work['invoice_requests']) {
            $stats[] = Stat::make('Facturas por emitir', $work['invoice_requests'])
                ->description('Comprobantes que pidieron los clientes')
                ->color('warning')
                ->icon('heroicon-o-document-check')
                ->url(InvoiceResource::getUrl('index', ['tableFilters' => ['factura_solicitada' => ['isActive' => true]]]));
        }

        return $stats;
    }
}
