<?php

namespace App\Notifications;

use App\Models\PlatformAdmin;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Link de uso único (24 h) para um usuário da equipe da gestão definir a senha: convite ou redefinição por um Owner.
 * Só a equipe recebe este e-mail. O assunto é genérico e não cita a gestão nem o caminho; o caminho aparece só no link.
 */
class PlatformAdminPasswordLink extends Notification
{
    public function __construct(#[\SensitiveParameter] public string $token, public bool $invitation = false) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(PlatformAdmin $notifiable): MailMessage
    {
        $url = route('platform.password.setup', ['token' => $this->token, 'email' => $notifiable->email]);
        $hours = intdiv((int) config('auth.passwords.platform_admins.expire', 1440), 60);
        $kind = $this->invitation ? 'invite' : 'reset';

        return (new MailMessage)
            ->subject(__('platform.team.mail.subject'))
            ->greeting(__('platform.team.mail.greeting', ['name' => $notifiable->shortName()]))
            ->line(__('platform.team.mail.'.$kind.'_intro', ['role' => $notifiable->role->label()]))
            ->action(__('platform.team.mail.action'), $url)
            ->line(trans_choice('platform.team.mail.expire', $hours, ['hours' => $hours]))
            ->line(__('platform.team.mail.ignore'));
    }
}
