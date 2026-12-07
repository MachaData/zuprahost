<?php

namespace App\Notifications;

use App\Models\Invoice;

/**
 * Se emitió una factura nueva. Sin esto el cliente se enteraba recién con el
 * primer recordatorio de vencimiento.
 */
class InvoiceIssuedNotification extends ClientNotification
{
    public function __construct(public Invoice $invoice) {}

    public function title(): string
    {
        return 'Tienes una factura nueva';
    }

    public function message(): string
    {
        return sprintf(
            'Emitimos la factura %s por S/ %s%s. Vence el %s.',
            $this->invoice->code,
            number_format((float) $this->invoice->total, 2),
            $this->invoice->periodLabel() ? ' ('.$this->invoice->periodLabel().')' : '',
            $this->invoice->due_at?->format('d/m/Y') ?? '—',
        );
    }

    public function actionPath(): ?string
    {
        return '/panel/pagos/'.$this->invoice->id;
    }

    public function actionLabel(): string
    {
        return 'Ver y pagar';
    }

    public function tone(): string
    {
        return 'warning';
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + ['invoice_id' => $this->invoice->id];
    }
}
