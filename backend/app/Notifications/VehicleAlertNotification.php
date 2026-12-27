<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Vehicle alert delivered in-app (database) and by email (Resend in production).
 * Telegram delivery is handled by VehicleAlertService for linked users.
 */
class VehicleAlertNotification extends Notification
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly array $payload,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (trim((string) ($notifiable->email ?? '')) !== '') {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $title = (string) ($this->payload['title'] ?? 'Alerta vehicular');
        $message = (string) ($this->payload['message'] ?? '');
        $vehicle = (string) ($this->payload['vehicle_label'] ?? '');

        $mail = (new MailMessage)
            ->subject('[VeyraLife Auto] '.$title)
            ->line($title)
            ->line($message);

        if ($vehicle !== '') {
            $mail->line('Vehículo: '.$vehicle);
        }

        return $mail->action(
            'Abrir VeyraLife Auto',
            rtrim((string) config('app.url'), '/').'/vehicles',
        );
    }
}
