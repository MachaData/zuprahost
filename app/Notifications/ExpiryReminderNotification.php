<?php

namespace App\Notifications;

/**
 * Aviso de vencimiento de un servicio, un dominio o una factura.
 */
class ExpiryReminderNotification extends ClientNotification
{
    /**
     * @param  string  $kind  servicio|dominio|factura
     * @param  int  $daysOffset  Días que faltan; negativo si ya venció.
     */
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $date,
        public int $daysOffset,
        public ?string $path = null,
        public ?string $note = null,
    ) {}

    public function title(): string
    {
        return match (true) {
            $this->daysOffset < 0 => ucfirst($this->kind).($this->kind === 'factura' ? ' vencida' : ' vencido'),
            $this->daysOffset === 0 => ucfirst($this->kind).' vence hoy',
            default => 'Recordatorio de vencimiento',
        };
    }

    public function message(): string
    {
        $when = match (true) {
            $this->daysOffset > 1 => "vence en {$this->daysOffset} días",
            $this->daysOffset === 1 => 'vence mañana',
            $this->daysOffset === 0 => 'vence hoy',
            $this->daysOffset === -1 => 'venció ayer',
            default => 'venció hace '.abs($this->daysOffset).' días',
        };

        return trim(sprintf(
            'Tu %s «%s» %s%s. %s',
            $this->kind,
            $this->name,
            $when,
            $this->date ? " ({$this->date})" : '',
            $this->note ?? '',
        ));
    }

    public function actionPath(): ?string
    {
        return $this->path ?? '/panel/renovaciones';
    }

    public function actionLabel(): string
    {
        return $this->kind === 'factura' ? 'Pagar ahora' : 'Ver qué vence';
    }

    public function tone(): string
    {
        return $this->daysOffset <= 0 ? 'danger' : 'warning';
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + [
            'kind' => $this->kind,
            'days_offset' => $this->daysOffset,
        ];
    }
}
