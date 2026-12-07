<?php

namespace App\Notifications;

use App\Models\Payment;

class PaymentRejectedNotification extends ClientNotification
{
    public function __construct(public Payment $payment) {}

    public function title(): string
    {
        return 'No pudimos validar tu pago';
    }

    public function message(): string
    {
        return 'El comprobante por S/ '.number_format((float) $this->payment->amount, 2).' fue rechazado.'
            .($this->payment->admin_note ? ' Motivo: '.$this->payment->admin_note.'.' : '')
            .' Revísalo y vuelve a enviarlo.';
    }

    public function actionPath(): ?string
    {
        return $this->payment->invoice_id ? '/panel/pagos/'.$this->payment->invoice_id : '/panel/pagos';
    }

    public function actionLabel(): string
    {
        return 'Enviar otro comprobante';
    }

    public function tone(): string
    {
        return 'danger';
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + ['payment_id' => $this->payment->id];
    }
}
