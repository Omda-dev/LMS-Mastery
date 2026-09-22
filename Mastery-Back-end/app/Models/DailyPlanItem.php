<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyPlanItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'plan_id',
        'session_id',
        'topic_id',
        'module_id',
        'scheduled_date',
        'activity_type',
        'title',
        'notes',
        'priority',
        'estimated_minutes',
        'status',
        'skip_reason',
        'shifted_to_date',
        'is_pinned',
        'pinned_by',
        'pinned_at',
        'completed_at',
        'practice_assessment_id',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_date' => 'date',
            'shifted_to_date' => 'date',
            'completed_at' => 'datetime',
            'pinned_at' => 'datetime',
            'module_id' => 'integer',
            'estimated_minutes' => 'integer',
            'priority' => 'integer',
            'is_pinned' => 'boolean',
            'status' => \App\Enums\DailyPlanItemStatus::class,
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DailyPlan::class, 'plan_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class, 'session_id');
    }

    public function pinnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pinned_by');
    }

    public function getDurationMinutesAttribute(): ?int
    {
        return $this->estimated_minutes;
    }

    public function setDurationMinutesAttribute(?int $value): void
    {
        $this->attributes['estimated_minutes'] = $value;
    }
}
