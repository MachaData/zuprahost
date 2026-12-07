<?php

namespace App\Observers;

use App\Models\Invoice;
use App\Services\ServiceManager;

/**
 * Enlaza el cobro con la renovación.
 *
 * Una factura pasa a "pagado" por muchos caminos —el cliente sube un
 * comprobante y se aprueba, el administrador registra un cobro, alguien
 * corrige un pago—, y todos terminan cambiando su estado. Escuchar ese cambio
 * aquí garantiza que cualquiera de ellos renueve lo que la factura cobra.
 */
class InvoiceObserver
{
    public function __construct(protected ServiceManager $services) {}

    public function created(Invoice $invoice): void
    {
        if ($invoice->status === 'pagado') {
            $this->services->applyPaidInvoice($invoice);
        }
    }

    public function updated(Invoice $invoice): void
    {
        if (! $invoice->wasChanged('status')) {
            return;
        }

        if ($invoice->status === 'pagado') {
            $this->services->applyPaidInvoice($invoice);
        } elseif ($invoice->getOriginal('status') === 'pagado') {
            $this->services->revertPaidInvoice($invoice);
        }
    }
}
