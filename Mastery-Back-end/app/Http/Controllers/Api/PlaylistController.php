<?php

namespace App\Http\Controllers\Api;

use App\Actions\Playlist\SyncPlaylist;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlaylistController extends Controller
{
    public function sync(Request $request, SyncPlaylist $action): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'external_id' => 'nullable|string',
            'provider' => 'nullable|string',
            'url' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'items' => 'nullable|array',
            'items.*.video_id' => 'required|string',
            'items.*.title' => 'nullable|string',
            'items.*.description' => 'nullable|string',
            'items.*.url' => 'nullable|string',
            'items.*.duration_seconds' => 'nullable|integer',
            'items.*.sequence' => 'nullable|integer',
            'items.*.course_session_id' => 'nullable|uuid',
        ]);

        $playlist = $action->handle($validated);

        return $this->success($playlist->load('items'), 'Playlist synchronized successfully', 201);
    }
}
