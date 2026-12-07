<?php

namespace App\Filament\Widgets;

use App\Support\Metrics;
use Filament\Widgets\ChartWidget;

/**
 * Cobrado mes a mes durante el último año (pagos validados).
 */
class IncomeChartWidget extends ChartWidget
{
    protected static ?int $sort = 3;

    protected static ?string $heading = 'Ingresos cobrados';

    protected static ?string $description = 'Pagos validados en los últimos 12 meses';

    protected static ?string $maxHeight = '260px';

    protected static ?string $pollingInterval = null;

    protected static string $color = 'primary';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('view report');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $months = Metrics::collectedByMonth(12);

        return [
            'datasets' => [[
                'label' => 'Cobrado (S/)',
                'data' => $months->values()->all(),
                'borderRadius' => 6,
                'maxBarThickness' => 34,
            ]],
            'labels' => $months->keys()->all(),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
                'x' => ['grid' => ['display' => false]],
            ],
        ];
    }
}
