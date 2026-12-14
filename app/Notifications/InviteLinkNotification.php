<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Emails an invite / password-reset link (the same link the admin can also copy).
 * Sent over the DB-configured SMTP bridge; only used when mail is enabled.
 */
class InviteLinkNotification extends Notification
{
    public function __construct(private readonly string $url, private readonly ?Carbon $expiresAt, private readonly string $inviter = 'Ledgerline', private readonly bool $reset = false) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $context = ['host' => parse_url($this->url, PHP_URL_HOST), 'name' => $this->inviter];
        $subject = $this->reset ? 'auth_ui.reset_mail_subject' : 'auth_ui.invite_mail_subject';
        $mail = (new MailMessage)
            ->subject(__($subject, $context))
            ->greeting(__('auth_ui.invite_mail_greeting'))
            ->line(__($this->reset ? 'auth_ui.reset_mail_line' : 'auth_ui.invite_mail_line', $context))
            ->action(__('auth_ui.invite_mail_action'), $this->url);

        if ($this->expiresAt !== null) {
            $mail->line(__('auth_ui.invite_mail_expires', ['time' => $this->expiresAt->toDayDateTimeString()]));
        }

        return $mail;
    }
}
