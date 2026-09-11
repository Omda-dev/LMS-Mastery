<?php

namespace App\Actions\Playlist;

use App\Models\CourseSession;
use App\Models\Playlist;
use App\Models\PlaylistItem;
use Illuminate\Support\Facades\DB;

class SyncPlaylist
{
    public function handle(array $data): Playlist
    {
        return DB::transaction(function () use ($data) {
            $playlist = Playlist::query()->updateOrCreate(
                [
                    'external_id' => $data['external_id'] ?? null,
                    'provider' => $data['provider'] ?? 'youtube',
                ],
                [
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'url' => $data['url'] ?? null,
                    'is_active' => $data['is_active'] ?? true,
                ]
            );

            if (isset($data['items']) && is_array($data['items'])) {
                foreach ($data['items'] as $index => $itemData) {
                    $courseSessionId = $itemData['course_session_id'] ?? null;
                    if (! $courseSessionId && isset($itemData['sequence'])) {
                        $session = CourseSession::query()->where('sequence', $itemData['sequence'])->first();
                        $courseSessionId = $session?->id;
                    }

                    PlaylistItem::query()->updateOrCreate(
                        [
                            'playlist_id' => $playlist->id,
                            'video_id' => $itemData['video_id'],
                        ],
                        [
                            'course_session_id' => $courseSessionId,
                            'title' => $itemData['title'] ?? ('Video '.($index + 1)),
                            'description' => $itemData['description'] ?? null,
                            'provider' => $itemData['provider'] ?? 'youtube',
                            'url' => $itemData['url'] ?? ('https://youtube.com/watch?v='.$itemData['video_id']),
                            'duration_seconds' => $itemData['duration_seconds'] ?? 0,
                            'sequence' => $itemData['sequence'] ?? ($index + 1),
                        ]
                    );
                }
            }

            return $playlist->fresh(['items']);
        });
    }
}
