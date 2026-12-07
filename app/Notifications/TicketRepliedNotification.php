<?php

namespace App\Notifications;

use App\Models\Ticket;

/**
 * El equipo respondió un ticket del cliente.
 */
class TicketRepliedNotification extends ClientNotification
{
    public function __construct(public Ticket $ticket) {}

    public function title(): string
    {
        return 'Respondimos tu ticket';
    }

    public function message(): string
    {
        return 'Hay una respuesta nueva en «'.$this->ticket->subject.'» ('.$this->ticket->code.').';
    }

    public function actionPath(): ?string
    {
        return '/panel/soporte/'.$this->ticket->id;
    }

    public function actionLabel(): string
    {
        return 'Leer la respuesta';
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + ['ticket_id' => $this->ticket->id];
    }
}
