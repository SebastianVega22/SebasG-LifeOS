<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * In-app vehicle alert. Only the database channel is wired today; Telegram and
 * Resend/email channels will be added on top of the same payload later.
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
        return ['database'];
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
}
