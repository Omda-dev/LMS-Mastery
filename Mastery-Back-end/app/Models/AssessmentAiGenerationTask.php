<?php

namespace App\Models;

use App\Enums\AssessmentAiGenerationTaskStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentAiGenerationTask extends Model
{
    use HasUuids;

    protected $fillable = [
        'assessment_id',
        'user_id',
        'status',
        'initial_required',
        'generated_count',
        'consecutive_failures',
        'next_batch_at',
        'last_error',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => AssessmentAiGenerationTaskStatus::class,
            'initial_required' => 'integer',
            'generated_count' => 'integer',
            'consecutive_failures' => 'integer',
            'next_batch_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', AssessmentAiGenerationTaskStatus::activeValues());
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }
}
