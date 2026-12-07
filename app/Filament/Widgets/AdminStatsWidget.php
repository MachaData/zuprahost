<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AccountStatement;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ServiceResource;
use App\Support\Metrics;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Cómo va el negocio: lo que entra cada mes de forma recurrente, lo cobrado
 * y lo que falta cobrar. Solo lo ve quien trabaja con la facturación.
 */
class AdminStatsWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected ?string $heading = 'Indicadores comerciales';

    protected static ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('view report');
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $mrr = Metrics::mrr();
        $thisMonth = Metrics::collected();
        $lastMonth = Metrics::collected(now()->subMonthNoOverflow());
        $receivable = Metrics::receivable();
        $overdue = Metrics::overdue();

        $trend = match (true) {
            $lastMonth <= 0 && $thisMonth <= 0 => 'Sin cobros todavía',
            $lastMonth <= 0 => 'El mes pasado no hubo cobros',
            default => sprintf(
                '%s%d %% frente al mes pasado',
                $thisMonth >= $lastMonth ? '+' : '−',
                abs(round(($thisMonth - $lastMonth) / $lastMonth * 100)),
            ),
        };

        return [
            Stat::make('Ingreso recurrente mensual', self::money($mrr))
                ->description(sprintf(
                    '%d servicios activos · S/ %s al año',
                    Metrics::recurringServices(),
                    number_format(Metrics::arr(), 2),
                ))
                ->color('primary')
                ->icon('heroicon-o-arrow-path')
                ->url(ServiceResource::getUrl('index', ['activeTab' => 'activos'])),

            Stat::make('Cobrado este mes', self::money($thisMonth))
                ->description($trend)
                ->descriptionIcon($thisMonth >= $lastMonth ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->color($thisMonth >= $lastMonth ? 'success' : 'warning')
                ->icon('heroicon-o-banknotes')
                ->chart(Metrics::collectedByMonth(6)->values()->all()),

            Stat::make('Por cobrar', self::money($receivable['amount']))
                ->description($receivable['count'] === 1 ? '1 factura con saldo' : $receivable['count'].' facturas con saldo')
                ->color($receivable['amount'] > 0 ? 'warning' : 'success')
                ->icon('heroicon-o-document-text')
                ->url(AccountStatement::getUrl()),

            Stat::make('Deuda vencida', self::money($overdue['amount']))
                ->description($overdue['count'] === 1 ? '1 factura pasada de fecha' : $overdue['count'].' facturas pasadas de fecha')
                ->color($overdue['amount'] > 0 ? 'danger' : 'success')
                ->icon('heroicon-o-clock')
                ->url(InvoiceResource::getUrl('index', ['tableFilters' => ['vencidas' => ['isActive' => true]]])),
        ];
    }

    protected static function money(float $amount): string
    {
        return 'S/ '.number_format($amount, 2);
    }
}
