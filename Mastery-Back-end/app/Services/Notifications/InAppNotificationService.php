<?php

namespace App\Services\Notifications;

use App\Models\User;
use App\Services\PlatformSettings;
use App\Models\UserNotification;
use Illuminate\Support\Collection;

/** Creates actionable in-app notifications without coupling domain code to the UI. */
class InAppNotificationService
{
    public function __construct(private readonly PlatformSettings $settings) {}

    public function send(User|int $recipient, string $type, string $title, string $message, ?string $page = null, array $params = []): void
    {
        if (! $this->settings->enabled('notifications_enabled')) {
            return;
        }

        $userId = $recipient instanceof User ? $recipient->id : $recipient;

        UserNotification::query()->create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => array_filter([
                'page' => $page,
                'params' => $params ?: null,
            ], fn ($value) => $value !== null),
        ]);
    }

    public function sendToRoles(array $roles, string $type, string $title, string $message, ?string $page = null, array $params = [], ?int $exceptUserId = null): void
    {
        User::query()->role($roles)->when($exceptUserId, fn ($query) => $query->whereKeyNot($exceptUserId))
            ->get()->each(fn (User $user) => $this->send($user, $type, $title, $message, $page, $params));
    }

    public function sendToUsers(iterable $users, string $type, string $title, string $message, ?string $page = null, array $params = []): void
    {
        collect($users)->filter()->unique(fn ($user) => $user instanceof User ? $user->id : $user)
            ->each(fn ($user) => $this->send($user, $type, $title, $message, $page, $params));
    }
}
