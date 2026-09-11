<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningCheckpoint extends Model
{
    use HasUuids;

    protected $fillable = [
        'course_id',
        'academic_node_id',
        'trigger_session_id',
        'unlocks_session_id',
        'assessment_id',
        'title',
        'is_required',
        'pass_percentage',
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'pass_percentage' => 'decimal:2',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function triggerSession(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class, 'trigger_session_id');
    }

    public function unlocksSession(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class, 'unlocks_session_id');
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }
}
