<?php

namespace App\Notifications;

use App\Notifications\Channels\WhatsAppChannel;
use App\Support\BillingSettings;
use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base de todo lo que se le avisa a un cliente.
 *
 * Cada aviso dice tres cosas —título, mensaje y a dónde ir— y de ahí salen el
 * correo, la campana del portal y el WhatsApp. Antes cada aviso armaba los
 * tres por su cuenta y los canales estaban escritos en cada clase; ahora los
 * decide Configuración → Avisos.
 */
abstract class ClientNotification extends Notification
{
    use Queueable;

    abstract public function title(): string;

    abstract public function message(): string;

    /** Ruta del portal a la que lleva el aviso. */
    public function actionPath(): ?string
    {
        return null;
    }

    public function actionLabel(): string
    {
        return 'Ver en mi panel';
    }

    /** Tono del aviso en el portal: info, success, warning o danger. */
    public function tone(): string
    {
        return 'info';
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = [];

        foreach (BillingSettings::channels() as $channel) {
            // La campana del portal necesita una cuenta donde guardarse: a un
            // cliente sin acceso solo se le puede escribir.
            if ($channel === 'database' && $notifiable instanceof AnonymousNotifiable) {
                continue;
            }

            $channels[] = $channel === 'whatsapp' ? WhatsAppChannel::class : $channel;
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title().' · '.Branding::name())
            ->greeting('Hola,')
            ->line($this->message());

        if ($path = $this->actionPath()) {
            $mail->action($this->actionLabel(), url($path));
        }

        return $mail->salutation('— '.Branding::name());
    }

    public function toWhatsApp(object $notifiable): string
    {
        return $this->title().': '.$this->message()
            .($this->actionPath() ? ' '.url($this->actionPath()) : '');
    }

    /**
     * Lo que guarda la campana del portal.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'message' => $this->message(),
            'url' => $this->actionPath(),
            'tone' => $this->tone(),
        ];
    }
}
