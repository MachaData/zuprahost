<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Notifications\InvoiceIssuedNotification;
use App\Support\BillingCycle;
use App\Support\BillingSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Facturación por periodos.
 *
 * Emite las facturas de renovación de lo que vence dentro de la ventana de
 * anticipación, agrupando por cliente: un cliente con hosting, dominio y
 * correo recibe una sola factura con tres líneas, no tres facturas.
 *
 * Cada línea guarda el periodo que cobra. Al pagarse la factura,
 * ServiceManager extiende el servicio o el dominio hasta ese fin de periodo.
 */
class BillingRunner
{
    /** Valores por defecto; los vigentes se leen de BillingSettings. */
    public const LEAD_DAYS = 15;

    public const DUE_DAYS = 7;

    /**
     * Servicios que toca facturar: vivos, recurrentes, con renovación
     * automática, con fecha de fin dentro de la ventana, con algo que cobrar
     * y sin una factura que ya cubra ese periodo.
     *
     * Los que no tienen renovación automática no se facturan solos: esperan
     * a que el administrador los renueve o a que el cliente lo pida.
     *
     * @return Collection<int, Service>
     */
    public function dueServices(?Carbon $upTo = null): Collection
    {
        $upTo ??= today()->addDays(BillingSettings::leadDays());

        return Service::query()
            ->with(['client', 'product'])
            ->recurring()
            ->where('auto_renew', true)
            ->whereIn('status', ['activo', 'vencido'])
            ->whereNotNull('ends_at')
            ->whereDate('ends_at', '<=', $upTo)
            ->get()
            // Un plan marcado como no renovable se vende una vez y ya.
            ->reject(fn (Service $service) => $service->product && ! $service->product->is_renewable)
            ->filter(fn (Service $service) => $service->effectivePrice($this->periodStart($service)) > 0)
            ->reject(fn (Service $service) => $this->alreadyInvoiced($service))
            ->values();
    }

    /**
     * Dominios cuya renovación corre por nuestra cuenta y hay que cobrar.
     *
     * Se excluyen los que ya se cobran a través de un servicio de categoría
     * "dominio" enlazado: cobrarlos por los dos lados sería duplicar.
     *
     * @return Collection<int, Domain>
     */
    public function dueDomains(?Carbon $upTo = null): Collection
    {
        if (! BillingSettings::invoiceDomains()) {
            return collect();
        }

        $upTo ??= today()->addDays(BillingSettings::leadDays());

        return Domain::query()
            ->with('client')
            ->where('renewal_managed', true)
            ->whereIn('status', ['activo', 'por_vencer', 'vencido'])
            ->where('renewal_price', '>', 0)
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<=', $upTo)
            ->whereDoesntHave('services', fn ($query) => $query
                ->whereIn('status', ['activo', 'pendiente', 'vencido', 'suspendido'])
                ->whereHas('product', fn ($product) => $product->where('category', 'dominio')))
            ->get()
            ->reject(fn (Domain $domain) => $this->domainAlreadyInvoiced($domain))
            ->values();
    }

    /**
     * ¿Ya existe una factura viva que cubra el siguiente periodo del servicio?
     * Evita duplicar el cobro si el comando se corre dos veces el mismo día.
     */
    public function alreadyInvoiced(Service $service): bool
    {
        $periodStart = $this->periodStart($service);

        return InvoiceItem::query()
            ->where('service_id', $service->id)
            ->whereHas('invoice', fn ($invoice) => $invoice->where('status', '!=', 'anulado'))
            ->where(fn ($query) => $query
                ->whereDate('period_start', $periodStart)
                // Facturas anteriores a que la línea guardara su periodo.
                ->orWhere(fn ($legacy) => $legacy
                    ->whereNull('period_start')
                    ->whereHas('invoice', fn ($invoice) => $invoice->whereDate('period_start', $periodStart))))
            ->exists();
    }

    public function domainAlreadyInvoiced(Domain $domain): bool
    {
        return InvoiceItem::query()
            ->where('domain_id', $domain->id)
            ->whereDate('period_start', $this->domainPeriodStart($domain))
            ->whereHas('invoice', fn ($invoice) => $invoice->where('status', '!=', 'anulado'))
            ->exists();
    }

    /**
     * Emite las facturas del periodo. Devuelve las creadas.
     *
     * @return Collection<int, Invoice>
     */
    public function run(?Carbon $upTo = null): Collection
    {
        $services = $this->dueServices($upTo)->groupBy('client_id');
        $domains = $this->dueDomains($upTo)->groupBy('client_id');

        return $services->keys()->merge($domains->keys())->unique()
            ->map(fn (int $clientId) => $this->invoiceFor(
                Client::find($clientId),
                $services->get($clientId, collect()),
                $domains->get($clientId, collect()),
            ))
            ->filter()
            ->values();
    }

    /**
     * Una factura por cliente con una línea por servicio o dominio.
     *
     * @param  Collection<int, Service>  $services
     * @param  Collection<int, Domain>|null  $domains
     */
    public function invoiceFor(?Client $client, Collection $services, ?Collection $domains = null): ?Invoice
    {
        $domains ??= collect();

        if (! $client || ($services->isEmpty() && $domains->isEmpty())) {
            return null;
        }

        return DB::transaction(function () use ($client, $services, $domains) {
            $lines = $services->map(fn (Service $service) => $this->serviceLine($service))
                ->concat($domains->map(fn (Domain $domain) => $this->domainLine($domain)));

            // El periodo de la cabecera abarca desde la primera línea que
            // renueva hasta la última, para que diga la verdad.
            $invoice = $this->openInvoice($client, $lines->min('period_start'), $lines->max('period_end'));

            $lines->each(fn (array $line) => $invoice->items()->create($line));

            $invoice->recalculateTotals();

            return $this->announce($invoice->refresh());
        });
    }

    /**
     * Factura de un solo servicio, a pedido: la renovación manual, el botón
     * «Facturar periodo» o la solicitud de renovación de un cliente.
     *
     * @param  float|null  $amount  Importe pactado para esta vez; por defecto, lo que toca según el servicio.
     * @param  Carbon|null  $periodEnd  Fin del periodo si no es el del ciclo.
     */
    public function invoiceService(Service $service, ?float $amount = null, ?Carbon $periodEnd = null): Invoice
    {
        return DB::transaction(function () use ($service, $amount, $periodEnd) {
            $line = $this->serviceLine($service, $amount, $periodEnd);

            $invoice = $this->openInvoice($service->client, $line['period_start'], $line['period_end']);
            $invoice->items()->create($line);
            $invoice->recalculateTotals();

            return $this->announce($invoice->refresh());
        });
    }

    /**
     * El nuevo periodo arranca cuando termina el vigente. Un servicio que
     * todavía no tiene vencimiento (recién contratado) arranca en su fecha
     * de inicio.
     */
    public function periodStart(Service $service): Carbon
    {
        return $service->ends_at
            ? $service->ends_at->copy()->addDay()->startOfDay()
            : ($service->starts_at ?? today())->copy()->startOfDay();
    }

    public function periodEnd(Service $service): Carbon
    {
        $start = $this->periodStart($service);

        // El pago único se factura con un año de vigencia de referencia.
        return $service->isRecurring()
            ? BillingCycle::advance($start, $service->billing_cycle, $service->cycle_months)->subDay()
            : $start->copy()->addYear()->subDay();
    }

    public function domainPeriodStart(Domain $domain): Carbon
    {
        return ($domain->expires_at ?? today())->copy()->addDay()->startOfDay();
    }

    public function domainPeriodEnd(Domain $domain): Carbon
    {
        return $this->domainPeriodStart($domain)->addYear()->subDay();
    }

    /**
     * @return array<string, mixed>
     */
    protected function serviceLine(Service $service, ?float $amount = null, ?Carbon $periodEnd = null): array
    {
        $start = $this->periodStart($service);
        $end = $periodEnd?->copy()->startOfDay() ?? $this->periodEnd($service);

        // El descuento se evalúa al inicio del periodo que se cobra: uno que
        // caduca antes ya no aplica a esa renovación.
        $discount = $amount === null ? $service->discountLabel($start) : null;

        return [
            'service_id' => $service->id,
            'description' => sprintf(
                '%s · %s a %s%s',
                $service->name,
                $start->format('d/m/Y'),
                $end->format('d/m/Y'),
                $discount ? " ({$discount})" : '',
            ),
            'quantity' => 1,
            'unit_price' => $amount ?? $service->effectivePrice($start),
            'period_start' => $start,
            'period_end' => $end,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function domainLine(Domain $domain): array
    {
        $start = $this->domainPeriodStart($domain);
        $end = $this->domainPeriodEnd($domain);

        return [
            'domain_id' => $domain->id,
            'description' => sprintf('Renovación de dominio %s · %s a %s', $domain->name, $start->format('d/m/Y'), $end->format('d/m/Y')),
            'quantity' => 1,
            'unit_price' => (float) $domain->renewal_price,
            'period_start' => $start,
            'period_end' => $end,
        ];
    }

    /**
     * Le avisa al cliente que tiene una factura nueva.
     */
    protected function announce(Invoice $invoice): Invoice
    {
        $invoice->client?->sendNotification(new InvoiceIssuedNotification($invoice));

        return $invoice;
    }

    protected function openInvoice(Client $client, mixed $periodStart, mixed $periodEnd): Invoice
    {
        return Invoice::create([
            'client_id' => $client->id,
            'code' => Invoice::generateCode(),
            'issued_at' => today(),
            'due_at' => today()->addDays(BillingSettings::dueDays()),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'status' => 'pendiente',
            'document_type' => $client->defaultDocumentType(),
        ]);
    }
}
