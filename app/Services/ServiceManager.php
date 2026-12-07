<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Models\ServiceRenewal;
use App\Notifications\ServiceRenewedNotification;
use App\Support\BillingCycle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida de un servicio contratado: renovar, suspender, cancelar y
 * reactivar.
 *
 * Hay una sola manera de que un vencimiento avance —`extend()`— y dos formas
 * de llegar a ella: el administrador renueva a mano, o se cobra una factura
 * que cubre el periodo siguiente. Antes eran dos caminos que no se conocían:
 * la factura del periodo se pagaba y el servicio seguía apareciendo vencido.
 */
class ServiceManager
{
    /**
     * Vencimiento que correspondería tras un periodo más.
     */
    public function suggestNextEnd(Service $service): Carbon
    {
        $base = $service->ends_at && $service->ends_at->isFuture()
            ? $service->ends_at->copy()
            : today();

        // Un pago único no tiene periodo siguiente: se propone un año, que es
        // lo habitual cuando igual se le quiere poner una fecha de revisión.
        return $service->isRecurring()
            ? BillingCycle::advance($base, $service->billing_cycle, $service->cycle_months)
            : $base->addYear();
    }

    /**
     * Renovación manual: mueve el vencimiento ya, y opcionalmente emite la
     * factura de ese periodo. Como el servicio queda extendido en el acto,
     * cobrar después esa factura no lo vuelve a extender.
     */
    public function renew(Service $service, Carbon $newEnd, float $amount, bool $generateInvoice = false): ServiceRenewal
    {
        return DB::transaction(function () use ($service, $newEnd, $amount, $generateInvoice) {
            $invoice = $generateInvoice && $amount > 0
                ? app(BillingRunner::class)->invoiceService($service, $amount, $newEnd)
                : null;

            return $this->extend($service, $newEnd, $amount, $invoice, 'manual');
        });
    }

    /**
     * Una factura quedó pagada: cada línea con periodo renueva lo que cobra.
     *
     * Es idempotente. Si el servicio ya llega hasta el final del periodo
     * (porque se renovó a mano o porque esto ya corrió) no se toca.
     */
    public function applyPaidInvoice(Invoice $invoice): void
    {
        $invoice->loadMissing(['items.service', 'items.domain']);

        foreach ($invoice->items as $item) {
            $periodEnd = $this->coveredUntil($invoice, $item);

            if (! $periodEnd) {
                continue;
            }

            $service = $item->service;

            if ($service && $service->status !== 'cancelado'
                && ! $service->renewals()->where('invoice_id', $invoice->id)->exists()
                && (! $service->ends_at || $service->ends_at->lt($periodEnd))) {
                $this->extend($service, $periodEnd, (float) $item->total, $invoice, 'pago');
            }

            $domain = $item->domain;

            if ($domain && (! $domain->expires_at || $domain->expires_at->lt($periodEnd))) {
                $domain->update(['expires_at' => $periodEnd, 'status' => 'activo']);
            }
        }
    }

    /**
     * Una factura dejó de estar pagada (se rechazó el comprobante, se borró
     * el pago o se anuló): lo que renovó vuelve a donde estaba.
     *
     * Solo se deshace si nadie movió el vencimiento después; si ya hubo otra
     * renovación encima, se respeta lo que hay.
     */
    public function revertPaidInvoice(Invoice $invoice): void
    {
        $renewals = ServiceRenewal::with('service')
            ->where('invoice_id', $invoice->id)
            ->where('source', 'pago')
            ->get();

        foreach ($renewals as $renewal) {
            $service = $renewal->service;

            if ($service && $service->ends_at?->equalTo($renewal->new_ends_at)) {
                $previous = $renewal->previous_ends_at;

                $service->update([
                    'ends_at' => $previous,
                    'next_renewal_at' => $previous,
                    'status' => $previous && $previous->isPast() && $service->status === 'activo'
                        ? 'vencido'
                        : $service->status,
                ]);
            }

            $renewal->delete();
        }

        $invoice->loadMissing('items.domain');

        foreach ($invoice->items as $item) {
            $domain = $item->domain;

            if ($domain && $item->period_start && $item->period_end
                && $domain->expires_at?->equalTo($item->period_end)) {
                $domain->update(['expires_at' => $item->period_start->copy()->subDay()]);
            }
        }
    }

    public function suspend(Service $service, ?string $reason = null): void
    {
        $service->update([
            'status' => 'suspendido',
            'notes' => $this->appendNote($service, 'Suspendido', $reason),
        ]);

        $service->hosting?->update(['status' => 'suspendido']);
    }

    public function cancel(Service $service, ?string $reason = null): void
    {
        $service->update([
            'status' => 'cancelado',
            'auto_renew' => false,
            'renewal_requested_at' => null,
            'notes' => $this->appendNote($service, 'Cancelado', $reason),
        ]);

        $service->hosting?->update(['status' => 'cancelado']);
    }

    /**
     * Vuelve a poner en marcha un servicio suspendido o cancelado. Si su
     * fecha ya pasó queda como vencido: reactivar no regala un periodo.
     */
    public function reactivate(Service $service): void
    {
        $expired = $service->ends_at && $service->ends_at->isPast();

        $service->update(['status' => $expired ? 'vencido' : 'activo']);

        $service->hosting?->update(['status' => $expired ? 'vencido' : 'activo']);
    }

    /**
     * El único sitio donde un vencimiento avanza.
     */
    protected function extend(Service $service, Carbon $newEnd, float $amount, ?Invoice $invoice, string $source): ServiceRenewal
    {
        $renewal = $service->renewals()->create([
            'invoice_id' => $invoice?->id,
            'user_id' => auth()->id(),
            'previous_ends_at' => $service->ends_at,
            'new_ends_at' => $newEnd,
            'amount' => $amount,
            'source' => $source,
        ]);

        $service->update([
            'ends_at' => $newEnd,
            'next_renewal_at' => $newEnd,
            'status' => 'activo',
            'renewal_requested_at' => null,
        ]);

        // La cuenta de alojamiento sigue al servicio: si no, el portal mostraba
        // el servicio activo y su hosting vencido.
        $service->hosting?->update(['expires_at' => $newEnd, 'status' => 'activo']);

        // Con su primer servicio en marcha, un prospecto ya es cliente.
        if ($service->client?->status === 'prospecto') {
            $service->client->update(['status' => 'activo']);
        }

        $service->client?->sendNotification(new ServiceRenewedNotification($service));

        return $renewal;
    }

    /**
     * Hasta qué fecha deja cubierto algo esta línea de factura.
     *
     * Las facturas emitidas antes de que cada línea guardara su periodo solo
     * lo tienen en la cabecera; para esas se deduce del ciclo del servicio,
     * siempre que el periodo de la factura empiece donde termina el vigente.
     */
    protected function coveredUntil(Invoice $invoice, InvoiceItem $item): ?Carbon
    {
        if ($item->period_end) {
            return $item->period_end->copy();
        }

        $service = $item->service;

        if (! $service || ! $invoice->period_start || ! $service->ends_at || ! $service->isRecurring()) {
            return null;
        }

        $expectedStart = $service->ends_at->copy()->addDay();

        if ($expectedStart->lt($invoice->period_start) || ($invoice->period_end && $expectedStart->gt($invoice->period_end))) {
            return null;
        }

        return $service->nextPeriodEnd();
    }

    protected function appendNote(Service $service, string $event, ?string $reason): ?string
    {
        if (blank($reason)) {
            return $service->notes;
        }

        return trim(($service->notes ? $service->notes."\n" : '').sprintf('[%s] %s: %s', today()->format('d/m/Y'), $event, $reason));
    }
}
