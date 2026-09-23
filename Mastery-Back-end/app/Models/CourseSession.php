<?php

namespace App\Models;

use App\Enums\ContentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CourseSession extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'course_id',
        'academic_node_id',
        'crm_external_id',
        'chatbot_session_id',
        'sequence',
        'official_start_at',
        'official_end_at',
        'content_status',
        'published_at',
        'published_by',
        'is_active',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'content_status' => ContentStatus::class,
            'official_start_at' => 'datetime',
            'official_end_at' => 'datetime',
            'published_at' => 'datetime',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function sessionTopics(): HasMany
    {
        return $this->hasMany(SessionTopic::class, 'course_session_id');
    }

    public function topics(): BelongsToMany
    {
        return $this->belongsToMany(Topic::class, 'session_topics', 'course_session_id', 'topic_id')
            ->withPivot('weight')
            ->withTimestamps();
    }

    public function instructorScopes(): HasMany
    {
        return $this->hasMany(InstructorScope::class, 'course_id', 'course_id');
    }

    public function getIsCrmOwnedAttribute(): bool
    {
        return filled($this->crm_external_id);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class, 'course_session_id');
    }

    public function groupSessions(): HasMany
    {
        return $this->hasMany(GroupSession::class, 'course_session_id');
    }

    public function playlistItems(): HasMany
    {
        return $this->hasMany(PlaylistItem::class, 'course_session_id');
    }

    public function triggerCheckpoints(): HasMany
    {
        return $this->hasMany(LearningCheckpoint::class, 'trigger_session_id');
    }

    public function academicNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'academic_node_id');
    }
}
