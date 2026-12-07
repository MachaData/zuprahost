<?php

namespace App\Console\Commands;

use App\Services\BillingRunner;
use App\Support\BillingSettings;
use Illuminate\Console\Command;

class GeneratePeriodInvoices extends Command
{
    protected $signature = 'app:generate-period-invoices
                            {--days= : Días de anticipación (por defecto, los de Configuración)}
                            {--dry-run : Muestra qué se facturaría sin crear nada}
                            {--force : Emite aunque la facturación automática esté apagada}';

    protected $description = 'Emite las facturas de renovación de los servicios que vencen pronto.';

    public function handle(BillingRunner $billing): int
    {
        // Apagada en Configuración, la tarea programada no emite nada: las
        // facturas se generan a mano desde Facturas o desde cada servicio.
        if (! BillingSettings::autoInvoice() && ! $this->option('force') && ! $this->option('dry-run')) {
            $this->info('La facturación automática está desactivada en Configuración. Usa --force para emitir igual.');

            return self::SUCCESS;
        }

        $days = (int) ($this->option('days') ?: BillingSettings::leadDays());
        $upTo = today()->addDays($days);

        $services = $billing->dueServices($upTo);
        $domains = $billing->dueDomains($upTo);

        if ($services->isEmpty() && $domains->isEmpty()) {
            $this->info("No hay servicios por facturar en los próximos {$days} días.");

            return self::SUCCESS;
        }

        $this->table(
            ['Cliente', 'Servicio', 'Periodo', 'Importe'],
            $services->map(fn ($service) => [
                $service->client?->name,
                $service->name,
                $billing->periodStart($service)->format('d/m/Y').' – '.$billing->periodEnd($service)->format('d/m/Y'),
                'S/ '.number_format($service->effectivePrice($billing->periodStart($service)), 2),
            ])->concat($domains->map(fn ($domain) => [
                $domain->client?->name,
                'Dominio '.$domain->name,
                $billing->domainPeriodStart($domain)->format('d/m/Y').' – '.$billing->domainPeriodEnd($domain)->format('d/m/Y'),
                'S/ '.number_format((float) $domain->renewal_price, 2),
            ])),
        );

        if ($this->option('dry-run')) {
            $this->comment('Simulación: no se creó ninguna factura.');

            return self::SUCCESS;
        }

        $invoices = $billing->run($upTo);

        $this->info(sprintf(
            '%d %s emitidas por S/ %s.',
            $invoices->count(),
            $invoices->count() === 1 ? 'factura' : 'facturas',
            number_format((float) $invoices->sum('total'), 2),
        ));

        return self::SUCCESS;
    }
}
