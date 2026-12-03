<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordResetCode extends Notification
{
    public function __construct(
        public readonly string $code,
        public readonly string $resetUrl,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your password reset code')
            ->greeting('Password reset requested')
            ->line("Your six-digit reset code is: {$this->code}")
            ->line('You can also use the button below to reset your password directly.')
            ->action('Reset password', $this->resetUrl)
            ->line('The code and link expire in 15 minutes and can only be used once.')
            ->line('If you did not request this change, you can ignore this email.');
    }
}
