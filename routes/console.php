<?php

use App\Support\BillingSettings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automatizaciones diarias. Las horas se ajustan en Configuración → Cobranza
// y avisos; REMINDERS_TIME y BILLING_TIME siguen valiendo como respaldo.

// Facturación por periodos: emite las renovaciones que vencen pronto. Corre
// antes de los recordatorios para que el aviso salga con la factura ya emitida.
Schedule::command('app:generate-period-invoices')
    ->dailyAt(BillingSettings::billingTime())
    ->withoutOverlapping();

// Vencimientos y recordatorios.
Schedule::command('app:process-billing-reminders')
    ->dailyAt(BillingSettings::remindersTime())
    ->withoutOverlapping();
