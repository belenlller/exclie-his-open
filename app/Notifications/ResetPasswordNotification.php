<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notificación de restablecimiento de contraseña en español.
 * Usa el token del password broker nativo de Laravel; el link expira según
 * config('auth.passwords.users.expire') (60 minutos por defecto).
 */
class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public string $token)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));

        $expire = config('auth.passwords.users.expire', 60);

        // Firma con la identidad de la instalación (Configuración → Datos de la empresa), nunca
        // con un nombre escrito aquí.
        $clinica = \App\Support\ClinicIdentity::current()->name ?: (string) config('brand.product');

        return (new MailMessage)
            ->subject('Restablece tu contraseña — '.$clinica)
            ->greeting('Hola, ' . $notifiable->name)
            ->line('Recibimos una solicitud para restablecer la contraseña de tu cuenta.')
            ->action('Restablecer contraseña', $url)
            ->line("Este enlace expira en {$expire} minutos.")
            ->line('Si tú no solicitaste el cambio, ignora este correo: tu contraseña seguirá siendo la misma.')
            ->salutation('— '.$clinica);
    }
}
