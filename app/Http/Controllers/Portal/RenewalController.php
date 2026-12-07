<?php

namespace App\Http\Controllers\Portal;

use App\Models\Invoice;
use App\Services\BillingRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * El cliente pide renovar desde su portal.
 *
 * Si el servicio tiene un precio que cobrar, la factura del periodo
 * siguiente se emite en el acto y se le lleva a pagarla: es la misma que
 * habría recibido unos días después. Si no hay nada que facturar (un pago
 * único, un servicio sin precio), queda como solicitud para el equipo.
 */
class RenewalController extends PortalController
{
    public function service(Request $request, int $service, BillingRunner $billing): RedirectResponse
    {
        $client = $this->client($request);
        $service = $client->services()->findOrFail($service);

        abort_unless(in_array($service->status, ['activo', 'vencido', 'suspendido'], true), 403, 'Este servicio no se puede renovar.');

        // Ya hay una factura viva de ese periodo: se le lleva a pagarla en
        // lugar de emitir otra.
        if ($existing = $this->openInvoiceFor($billing, $service)) {
            return redirect()
                ->route('panel.payment', $existing)
                ->with('status', 'Esta renovación ya tiene su factura. Págala aquí para extender tu servicio.');
        }

        $start = $billing->periodStart($service);

        if ($service->isRecurring() && $service->effectivePrice($start) > 0 && ! $billing->alreadyInvoiced($service)) {
            $invoice = $billing->invoiceService($service);

            return redirect()
                ->route('panel.payment', $invoice)
                ->with('status', 'Listo: esta es la factura de tu renovación. Al registrar tu pago, el servicio se extiende hasta el '
                    .$billing->periodEnd($service)->format('d/m/Y').'.');
        }

        $service->update(['renewal_requested_at' => now()]);

        return redirect()
            ->route('panel.service', $service)
            ->with('status', 'Recibimos tu solicitud de renovación. Te contactaremos para coordinarla.');
    }

    public function domain(Request $request, int $domain, BillingRunner $billing): RedirectResponse
    {
        $client = $this->client($request);
        $domain = $client->domains()->findOrFail($domain);

        abort_unless($domain->renewal_managed && $domain->expires_at && (float) $domain->renewal_price > 0, 403, 'Este dominio no se renueva desde aquí.');

        $existing = Invoice::query()
            ->where('client_id', $client->id)
            ->outstanding()
            ->whereHas('items', fn ($q) => $q
                ->where('domain_id', $domain->id)
                ->whereDate('period_start', $billing->domainPeriodStart($domain)))
            ->first();

        if ($existing) {
            return redirect()
                ->route('panel.payment', $existing)
                ->with('status', 'Esta renovación ya tiene su factura. Págala aquí para extender tu dominio.');
        }

        abort_if($billing->domainAlreadyInvoiced($domain), 403, 'La renovación de este dominio ya fue facturada.');

        $invoice = $billing->invoiceFor($client, collect(), collect([$domain]));

        return redirect()
            ->route('panel.payment', $invoice)
            ->with('status', 'Listo: esta es la factura de renovación de '.$domain->name.'.');
    }

    protected function openInvoiceFor(BillingRunner $billing, $service): ?Invoice
    {
        return Invoice::query()
            ->where('client_id', $service->client_id)
            ->outstanding()
            ->whereHas('items', fn ($q) => $q
                ->where('service_id', $service->id)
                ->whereDate('period_start', $billing->periodStart($service)))
            ->first();
    }
}
