<?php

namespace App\Notifications;

use App\Models\Payment;

class PaymentApprovedNotification extends ClientNotification
{
    public function __construct(public Payment $payment) {}

    public function title(): string
    {
        return 'Pago aprobado';
    }

    public function message(): string
    {
        return 'Validamos tu pago por S/ '.number_format((float) $this->payment->amount, 2)
            .($this->payment->invoice ? ' de la factura '.$this->payment->invoice->code : '').'. ¡Gracias!';
    }

    public function actionPath(): ?string
    {
        return $this->payment->invoice_id ? '/panel/pagos/'.$this->payment->invoice_id : '/panel/pagos';
    }

    public function actionLabel(): string
    {
        return 'Ver mi comprobante';
    }

    public function tone(): string
    {
        return 'success';
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + ['payment_id' => $this->payment->id];
    }
}
