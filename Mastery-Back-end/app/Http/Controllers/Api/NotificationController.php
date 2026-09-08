<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    private const DEFAULT_PREFERENCES = [
        'email' => true,
        'deadlines' => true,
        'live' => true,
        'weekly' => true,
    ];

    public function index(Request $request): JsonResponse
    {
        $items = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (UserNotification $item) => [
                'id' => $item->id,
                'type' => $item->type,
                'title' => $item->title,
                'message' => $item->message,
                'data' => $item->data,
                'read_at' => $item->read_at?->toISOString(),
                'unread' => $item->read_at === null,
                'created_at' => $item->created_at?->toISOString(),
            ]);

        return $this->success(['items' => $items], 'Notifications retrieved successfully');
    }

    public function read(Request $request, UserNotification $notification): JsonResponse
    {
        abort_unless((int) $notification->user_id === (int) $request->user()->id, 404);
        $notification->update(['read_at' => $notification->read_at ?? now()]);

        return $this->success(['id' => $notification->id, 'read_at' => $notification->read_at?->toISOString()], 'Notification marked as read');
    }

    public function readAll(Request $request): JsonResponse
    {
        UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return $this->success([], 'All notifications marked as read');
    }

    public function clear(Request $request): JsonResponse
    {
        UserNotification::where('user_id', $request->user()->id)->delete();

        return $this->success([], 'Notifications cleared');
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->success(array_replace(self::DEFAULT_PREFERENCES, $request->user()->notification_preferences ?? []));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'boolean'],
            'deadlines' => ['required', 'boolean'],
            'live' => ['required', 'boolean'],
            'weekly' => ['required', 'boolean'],
        ]);
        $request->user()->update(['notification_preferences' => $validated]);

        return $this->success($validated, 'Notification preferences updated');
    }
}

