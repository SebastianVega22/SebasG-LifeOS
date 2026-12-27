<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

class ResetPasswordNotification extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $frontend = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $url = $frontend.'/reset-password?token='.urlencode($this->token).'&email='.urlencode((string) $notifiable->email);
        $expire = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        return (new MailMessage)
            ->subject('Restablece tu contraseña | VeyraLife')
            ->greeting('Hola '.$notifiable->name)
            ->line('Recibimos una solicitud para restablecer la contraseña de tu cuenta de VeyraLife.')
            ->action('Restablecer contraseña', $url)
            ->line("El enlace vence en {$expire} minutos.")
            ->line('Si no solicitaste este cambio, puedes ignorar este correo.');
    }
}
