<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlaylistItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'playlist_id',
        'course_session_id',
        'title',
        'description',
        'video_id',
        'provider',
        'url',
        'duration_seconds',
        'sequence',
    ];

    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'sequence' => 'integer',
        ];
    }

    public function playlist(): BelongsTo
    {
        return $this->belongsTo(Playlist::class);
    }

    public function courseSession(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class, 'course_session_id');
    }
}
