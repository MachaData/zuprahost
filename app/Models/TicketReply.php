<?php

namespace App\Models;

use App\Notifications\TicketRepliedNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketReply extends Model
{
    protected $fillable = [
        'ticket_id', 'user_id', 'message', 'attachments', 'is_staff',
    ];

    protected $casts = [
        'attachments' => 'array',
        'is_staff' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::created(function (TicketReply $reply) {
            $ticket = $reply->ticket;

            if (! $ticket) {
                return;
            }

            // La lista del cliente y la del equipo se ordenan por última
            // actividad: una respuesta sube el ticket.
            $ticket->touch();

            if (! $reply->is_staff) {
                return;
            }

            // Respondió el equipo: la pelota pasa al cliente y se le avisa.
            // Un ticket ya resuelto o cerrado conserva su estado.
            if (! in_array($ticket->status, ['resuelto', 'cerrado'], true)) {
                $ticket->update(['status' => 'esperando_cliente']);
            }

            $ticket->client?->sendNotification(new TicketRepliedNotification($ticket));
        });
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
