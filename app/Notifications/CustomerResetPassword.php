<?php

namespace App\Notifications;

use App\Models\Customer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail com o link de redefinição de senha do dono da rifa (/admin/reset-password/{token}).
 * Enviado pela gestão da plataforma, mas o e-mail nunca cita a gestão nem o caminho dela.
 */
class CustomerResetPassword extends Notification
{
    public function __construct(public string $token) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(Customer $notifiable): MailMessage
    {
        $locale = $notifiable->locale ?: app()->getLocale();
        $url = url('/admin/reset-password/'.$this->token).'?'.http_build_query(['email' => $notifiable->email]);
        $minutes = (int) config('auth.passwords.customers.expire', 60);

        return (new MailMessage)
            ->subject(__('admin.password_reset.mail.subject', [], $locale))
            ->greeting(__('admin.password_reset.mail.greeting', ['name' => $notifiable->shortName()], $locale))
            ->line(__('admin.password_reset.mail.intro', [], $locale))
            ->action(__('admin.password_reset.mail.action', [], $locale), $url)
            ->line(__('admin.password_reset.mail.expire', ['minutes' => $minutes], $locale))
            ->line(__('admin.password_reset.mail.ignore', [], $locale));
    }
}
