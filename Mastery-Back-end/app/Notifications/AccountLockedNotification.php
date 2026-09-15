<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountLockedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $email,
        public readonly CarbonInterface $lockedAt,
        public readonly CarbonInterface $lockedUntil,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Security Alert: Your Mastery Account has been temporarily locked')
            ->greeting('Hello,')
            ->line('Your account ('.$this->email.') has been temporarily locked due to multiple consecutive failed login attempts.')
            ->line('Lockout timestamp: '.$this->lockedAt->toIso8601String())
            ->line('Lockout expiration: '.$this->lockedUntil->toIso8601String())
            ->line('If this was you, you can try logging in again after the lockout duration has expired.')
            ->line('If you did not perform these login attempts, please contact your administrator immediately.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'email' => $this->email,
            'locked_at' => $this->lockedAt->toIso8601String(),
            'locked_until' => $this->lockedUntil->toIso8601String(),
        ];
    }
}
