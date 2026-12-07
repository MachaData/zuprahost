<?php

namespace App\Notifications;

use App\Models\Service;

class ServiceRenewedNotification extends ClientNotification
{
    public function __construct(public Service $service) {}

    public function title(): string
    {
        return 'Servicio renovado';
    }

    public function message(): string
    {
        return 'Tu servicio «'.$this->service->name.'» quedó renovado hasta el '
            .$this->service->ends_at?->format('d/m/Y').'.';
    }

    public function actionPath(): ?string
    {
        return '/panel/servicios/'.$this->service->id;
    }

    public function tone(): string
    {
        return 'success';
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + ['service_id' => $this->service->id];
    }
}
