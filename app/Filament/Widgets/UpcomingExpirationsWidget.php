<?php

namespace App\Filament\Widgets;

use App\Support\Metrics;
use Filament\Widgets\Widget;

/**
 * Servicios y dominios que vencen pronto, o que ya vencieron y siguen sin
 * renovarse, en una sola lista ordenada por fecha.
 */
class UpcomingExpirationsWidget extends Widget
{
    protected static ?int $sort = 4;

    protected static string $view = 'filament.widgets.upcoming-expirations';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('view service');
    }

    protected function getViewData(): array
    {
        return [
            'rows' => Metrics::upcomingExpirations(30, 10),
            'showAmounts' => (bool) auth()->user()?->can('view invoice'),
        ];
    }
}
